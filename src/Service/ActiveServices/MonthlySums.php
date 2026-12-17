<?php
declare(strict_types=1);

namespace App\Service\ActiveServices;

use App\Model\Entity\Billing;
use Cake\Collection\Collection;
use Cake\I18n\Date;
use PhpCollective\DecimalObject\Decimal;

/**
 * What billings come to in a month: at their full monthly prices, and on the invoices.
 *
 * The invoiced part is worked out the way invoicing works it out: a billing comes to its share of
 * the month ({@see \App\Model\Entity\Billing::periodTotal()}).
 *
 * Invoicing leaves out the contracts whose state is not billed. The state is the one of now, so it
 * says nothing about a month already invoiced, and there every billing counts.
 */
final class MonthlySums
{
    /**
     * The first day of the month.
     */
    private readonly Date $from;

    /**
     * The last day of the month.
     */
    private readonly Date $until;

    /**
     * @param \Cake\I18n\Date $month A day of the month.
     * @param bool $settled Whether the month has been invoiced already.
     */
    public function __construct(Date $month, private readonly bool $settled)
    {
        $this->from = $month->firstOfMonth();
        $this->until = $month->lastOfMonth();
    }

    /**
     * The sums of the billings of one service.
     *
     * @param array<\App\Model\Entity\Billing> $billings The billings reaching into the month, with
     *   their services, contracts, contract states, customers and accounting profiles loaded.
     * @return array<string, float|int> By the name the overview knows them under.
     */
    public function ofService(array $billings): array
    {
        $all = new Collection($billings);
        $nonbusiness = $all->reject(fn(Billing $billing): bool => $billing->customer->isBusiness());

        $total = fn(Billing $billing): float => $billing->total_price->toFloat();

        return [
            'number_of_uses' => $all->sumOf('quantity'),
            'number_of_uses_nonbusiness' => $nonbusiness->sumOf('quantity'),
            'sum' => $all->sumOf(fn(Billing $billing): float => $billing->sum->toFloat()),
            'fixed_discount_sum' => $all->sumOf(
                fn(Billing $billing): float => $billing->fixed_discount_sum->toFloat(),
            ),
            'percentage_discount_sum' => $all->sumOf(
                fn(Billing $billing): float => $billing->percentage_discount_sum->toFloat(),
            ),
            'total_sum' => $all->sumOf($total),
            'total_sum_nonbusiness' => $nonbusiness->sumOf($total),
            'invoiced_sum' => (new Collection($this->byAccountingProfile($billings)))
                ->sumOf(fn(AccountingProfileSum $sum): float => $sum->invoiced->toFloat()),
        ];
    }

    /**
     * The sums of the billings, one for each accounting profile among their customers.
     *
     * @param array<\App\Model\Entity\Billing> $billings The billings, loaded as for {@see ofService()}.
     * @return list<\App\Service\ActiveServices\AccountingProfileSum> By the name of the profile.
     */
    public function byAccountingProfile(array $billings): array
    {
        $groups = [];
        foreach ($billings as $billing) {
            $groups[$billing->customer->accounting_profile->id][] = $billing;
        }

        $sums = array_map($this->sumOf(...), array_values($groups));
        $name = fn(AccountingProfileSum $sum): string => $sum->accountingProfile->name;
        usort(
            $sums,
            fn(AccountingProfileSum $one, AccountingProfileSum $other): int => $name($one) <=> $name($other),
        );

        return $sums;
    }

    /**
     * The sum of billings sharing an accounting profile.
     *
     * @param non-empty-list<\App\Model\Entity\Billing> $billings The billings.
     * @return \App\Service\ActiveServices\AccountingProfileSum
     */
    private function sumOf(array $billings): AccountingProfileSum
    {
        $profile = $billings[0]->customer->accounting_profile;

        $full = Decimal::create(0, 2);
        $notBilledNow = Decimal::create(0, 2);
        $counted = Decimal::create(0, 2);
        $period = Decimal::create(0, 2);

        foreach ($billings as $billing) {
            $full = $full->add($billing->total_price);

            if (!$billing->contract->billed) {
                $notBilledNow = $notBilledNow->add($billing->total_price);
            }

            if ($this->settled || $billing->contract->billed) {
                $counted = $counted->add($billing->total_price);
                $period = $period->add($billing->periodTotal($this->from, $this->until));
            }
        }

        $invoiced = $profile->reverse_charge
            ? Billing::calcVatBaseFromTotal($period, $profile->vat_rate)
            : $period;

        return new AccountingProfileSum(
            accountingProfile: $profile,
            full: $full,
            notBilledNow: $notBilledNow,
            partOfMonth: $period->subtract($counted),
            reverseChargeVat: $invoiced->subtract($period),
            invoiced: $invoiced,
        );
    }
}
