<?php
declare(strict_types=1);

namespace App\Service\BillingPreview;

use App\Model\Entity\Billing;
use Cake\I18n\Date;
use PhpCollective\DecimalObject\Decimal;

/**
 * Whole months in a row in which every billing comes to the same each month.
 */
final class PreviewPeriod
{
    /**
     * @param \Cake\I18n\Date $from The first day of its first month.
     * @param \Cake\I18n\Date|null $until The last day of its last month, or null where it runs on.
     * @param array<string, \PhpCollective\DecimalObject\Decimal> $amounts What each billing reaching into
     *   the month comes to, by the billing's id, billed or not.
     * @param list<\App\Service\CustomerPrint\MonthlyInvoice> $invoices The invoices sent for each month.
     * @param \PhpCollective\DecimalObject\Decimal $total What the invoices come to.
     * @param \PhpCollective\DecimalObject\Decimal $unbilledTotal What the billings of contracts whose
     *   state is not billed now come to.
     * @param bool $settled Whether it has been invoiced already, so that the contracts not billed now
     *   are among the invoices.
     */
    public function __construct(
        public readonly Date $from,
        public readonly ?Date $until,
        public readonly array $amounts,
        public readonly array $invoices,
        public readonly Decimal $total,
        public readonly Decimal $unbilledTotal,
        public readonly bool $settled = false,
    ) {
    }

    /**
     * What a billing comes to each month, or null where it does not reach into the period.
     *
     * @param \App\Model\Entity\Billing $billing The billing.
     * @return \PhpCollective\DecimalObject\Decimal|null
     */
    public function amountOf(Billing $billing): ?Decimal
    {
        return $this->amounts[(string)$billing->id] ?? null;
    }

    /**
     * The days of the period a billing is billed for, where it is not all of them.
     *
     * @param \App\Model\Entity\Billing $billing The billing.
     * @return array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date|null}|null The first and the last day, or null
     *   where the billing covers the whole period or does not reach into it.
     */
    public function billedDays(Billing $billing): ?array
    {
        if ($this->amountOf($billing) === null) {
            return null;
        }

        $startsLater = $billing->billing_from > $this->from;
        $endsEarlier = $billing->billing_until !== null
            && ($this->until === null || $billing->billing_until < $this->until);

        if (!$startsLater && !$endsEarlier) {
            return null;
        }

        return [
            $startsLater ? $billing->billing_from : $this->from,
            $endsEarlier ? $billing->billing_until : $this->until,
        ];
    }

    /**
     * The same period ending on another day.
     *
     * @param \Cake\I18n\Date|null $until The last day, or null where it runs on.
     * @return self
     */
    public function until(?Date $until): self
    {
        return new self(
            $this->from,
            $until,
            $this->amounts,
            $this->invoices,
            $this->total,
            $this->unbilledTotal,
            $this->settled,
        );
    }

    /**
     * Whether every billing comes to the same in both periods, and so do the invoices.
     *
     * @param self $other The other period.
     * @return bool
     */
    public function billsTheSameAs(self $other): bool
    {
        if (array_keys($this->amounts) !== array_keys($other->amounts)) {
            return false;
        }

        // the same billings are invoiced or not by whether the month has been invoiced already
        if (!$this->total->equals($other->total)) {
            return false;
        }

        foreach ($this->amounts as $id => $amount) {
            if (!$amount->equals($other->amounts[$id])) {
                return false;
            }
        }

        return true;
    }
}
