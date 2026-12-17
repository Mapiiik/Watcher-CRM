<?php
declare(strict_types=1);

namespace App\Service\ActiveServices;

use App\Model\Entity\AccountingProfile;
use PhpCollective\DecimalObject\Decimal;

/**
 * What the billings of one accounting profile come to in a month, from the full monthly prices down
 * to what is on the invoices.
 *
 * In a month already invoiced the contracts not billed now are said only for information, as they are
 * among what was invoiced. In any other month they are left out of it.
 */
final readonly class AccountingProfileSum
{
    /**
     * @param \App\Model\Entity\AccountingProfile $accountingProfile The accounting profile.
     * @param \PhpCollective\DecimalObject\Decimal $full The full monthly prices.
     * @param \PhpCollective\DecimalObject\Decimal $notBilledNow The full monthly prices of the contracts
     *   whose state is not billed now.
     * @param \PhpCollective\DecimalObject\Decimal $partOfMonth What billings running for a part of the
     *   month take away, and what rounding adds.
     * @param \PhpCollective\DecimalObject\Decimal $reverseChargeVat The VAT left to the customer.
     * @param \PhpCollective\DecimalObject\Decimal $invoiced What is on the invoices.
     */
    public function __construct(
        public AccountingProfile $accountingProfile,
        public Decimal $full,
        public Decimal $notBilledNow,
        public Decimal $partOfMonth,
        public Decimal $reverseChargeVat,
        public Decimal $invoiced,
    ) {
    }
}
