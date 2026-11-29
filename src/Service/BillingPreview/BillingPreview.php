<?php
declare(strict_types=1);

namespace App\Service\BillingPreview;

use App\Model\Entity\Billing;
use App\Model\Entity\Contract;
use App\Model\Entity\Customer;
use App\Service\CustomerPrint\MonthlyInvoices;
use Cake\I18n\Date;
use PhpCollective\DecimalObject\Decimal;

/**
 * What a customer will be invoiced month by month, from the first month not invoiced yet.
 *
 * Each month is worked out the way invoicing works it out: a billing comes to its share of the
 * month ({@see \App\Model\Entity\Billing::periodTotal()}) and the invoices are split by the same
 * rule ({@see \App\Service\CustomerPrint\MonthlyInvoices::split()}). Months in a row in which
 * nothing changes are one period.
 *
 * A contract whose state is not billed is worked out as well, so the operator sees what it will
 * come to, but it is left out of the invoices: when it starts being billed is not known ahead.
 */
final class BillingPreview
{
    /**
     * @param \App\Service\CustomerPrint\MonthlyInvoices $invoices How the invoices are split.
     */
    public function __construct(
        private readonly MonthlyInvoices $invoices = new MonthlyInvoices(),
    ) {
    }

    /**
     * @param \App\Model\Entity\Customer $customer The customer, with their contracts, the contracts'
     *   states, service types and billings loaded.
     * @param \Cake\I18n\Date $firstMonth A day of the first month to be shown.
     * @return list<\App\Service\BillingPreview\PreviewPeriod> In order, the last one running on.
     */
    public function of(Customer $customer, Date $firstMonth): array
    {
        $periods = [];
        $current = null;

        foreach ($this->monthsThatMayChange($customer, $firstMonth->firstOfMonth()) as $month) {
            $period = $this->month($customer, $month);

            if ($current !== null && $current->billsTheSameAs($period)) {
                continue;
            }

            if ($current !== null) {
                $periods[] = $current->until($month->subDays(1));
            }
            $current = $period;
        }

        // there is always the first month, and the last period runs on
        if ($current !== null) {
            $periods[] = $current;
        }

        return $periods;
    }

    /**
     * One month, worked out on its own.
     *
     * @param \App\Model\Entity\Customer $customer The customer.
     * @param \Cake\I18n\Date $month The first day of the month.
     * @return \App\Service\BillingPreview\PreviewPeriod Running on, until the next one says otherwise.
     */
    private function month(Customer $customer, Date $month): PreviewPeriod
    {
        $first = $month;
        $last = $month->lastOfMonth();

        $amounts = [];
        $unbilled = Decimal::create(0, 2);
        foreach ($customer->contracts ?? [] as $contract) {
            foreach ($this->reachingInto($contract, $first, $last) as $billing) {
                $amount = $billing->periodTotal($first, $last);
                $amounts[(string)$billing->id] = $amount;

                if (!$contract->billed) {
                    $unbilled = $unbilled->add($amount);
                }
            }
        }

        $invoices = $this->invoices->split(
            array_filter($customer->contracts ?? [], fn(Contract $contract): bool => $contract->billed),
            fn(Contract $contract): array => $this->reachingInto($contract, $first, $last),
            fn(Billing $billing): Decimal => $amounts[(string)$billing->id],
        );

        $total = Decimal::create(0, 2);
        foreach ($invoices as $invoice) {
            $total = $total->add($invoice->total);
        }

        return new PreviewPeriod($month, null, $amounts, $invoices, $total, $unbilled);
    }

    /**
     * The first days of the months in which what is billed may change: the first month itself, the
     * month a billing starts or ends in, and the month after where that was not on its first day,
     * because a part of a month comes to less than a whole one.
     *
     * @param \App\Model\Entity\Customer $customer The customer.
     * @param \Cake\I18n\Date $firstMonth The first day of the first month.
     * @return list<\Cake\I18n\Date> In order, each once.
     */
    private function monthsThatMayChange(Customer $customer, Date $firstMonth): array
    {
        $months = [$firstMonth->toDateString() => $firstMonth];

        foreach ($customer->contracts ?? [] as $contract) {
            foreach ($contract->billings ?? [] as $billing) {
                $days = [$billing->billing_from];
                if ($billing->billing_until !== null) {
                    $days[] = $billing->billing_until->addDays(1);
                }

                foreach ($days as $day) {
                    $candidates = [$day->firstOfMonth()];
                    if ($day->day !== 1) {
                        $candidates[] = $day->firstOfMonth()->addMonths(1);
                    }

                    foreach ($candidates as $month) {
                        if ($month > $firstMonth) {
                            $months[$month->toDateString()] = $month;
                        }
                    }
                }
            }
        }
        ksort($months);

        return array_values($months);
    }

    /**
     * The billings of a contract reaching into a month.
     *
     * @param \App\Model\Entity\Contract $contract The contract.
     * @param \Cake\I18n\Date $first The first day of the month.
     * @param \Cake\I18n\Date $last The last day of the month.
     * @return list<\App\Model\Entity\Billing>
     */
    private function reachingInto(Contract $contract, Date $first, Date $last): array
    {
        return array_values(array_filter(
            $contract->billings ?? [],
            static fn(Billing $billing): bool => $billing->billing_from <= $last
                && ($billing->billing_until === null || $billing->billing_until >= $first),
        ));
    }
}
