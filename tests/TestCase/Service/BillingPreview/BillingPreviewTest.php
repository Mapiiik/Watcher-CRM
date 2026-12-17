<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\BillingPreview;

use App\Model\Entity\Billing;
use App\Model\Entity\Contract;
use App\Model\Entity\ContractState;
use App\Model\Entity\Customer;
use App\Model\Entity\ServiceType;
use App\Service\BillingPreview\BillingPreview;
use App\Service\BillingPreview\PreviewPeriod;
use App\Service\CustomerPrint\MonthlyInvoices;
use Cake\I18n\Date;
use Cake\TestSuite\TestCase;
use PhpCollective\DecimalObject\Decimal;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * The preview has to say what invoicing will ask for, month by month, and show a column only where
 * something changes.
 */
#[UsesClass(BillingPreview::class)]
#[UsesClass(PreviewPeriod::class)]
#[UsesClass(MonthlyInvoices::class)]
class BillingPreviewTest extends TestCase
{
    /**
     * The first month the preview is worked out for.
     */
    private Date $firstMonth;

    /**
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->firstMonth = new Date('2026-12-01');
    }

    /**
     * A billing starting in the middle of a month comes to a part of that month, and to the whole
     * of the months after it, so the change takes two columns.
     *
     * @return void
     */
    public function testAStartInTheMiddleOfAMonthIsAPartAndThenWholeMonths(): void
    {
        $internet = $this->billing('internet', '500');
        $tv = $this->billing('tv', '310', from: '2026-12-17');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$internet, $tv]),
        ]), $this->firstMonth);

        $this->assertSame([['2026-12-01', '2026-12-31'], ['2027-01-01', null]], $this->spans($periods));

        $this->assertSame('150', $periods[0]->amountOf($tv)?->trim()->toString());
        $this->assertSame('650', $periods[0]->total->trim()->toString());
        $this->assertSame(['2026-12-17', '2026-12-31'], $this->days($periods[0]->billedDays($tv)));
        $this->assertNull($periods[0]->billedDays($internet));

        $this->assertSame('310', $periods[1]->amountOf($tv)?->trim()->toString());
        $this->assertSame('810', $periods[1]->total->trim()->toString());
        $this->assertNull($periods[1]->billedDays($tv));
    }

    /**
     * Months in which nothing changes are one period, and a billing ending on the last day of a month
     * is gone from the next one on. The last period runs on.
     *
     * @return void
     */
    public function testMonthsInWhichNothingChangesAreOnePeriod(): void
    {
        $internet = $this->billing('internet', '500');
        $ending = $this->billing('ending', '100', until: '2027-02-28');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$internet, $ending]),
        ]), $this->firstMonth);

        $this->assertSame([['2026-12-01', '2027-02-28'], ['2027-03-01', null]], $this->spans($periods));
        $this->assertSame('600', $periods[0]->total->trim()->toString());
        $this->assertNull($periods[1]->amountOf($ending));
        $this->assertSame('500', $periods[1]->total->trim()->toString());
    }

    /**
     * A free service starting in the middle of a month changes nothing that is paid, so the month
     * and the ones after it are one period, and the service is said to start inside it.
     *
     * @return void
     */
    public function testWhatChangesNothingPaidIsNoNewPeriod(): void
    {
        $internet = $this->billing('internet', '500');
        $free = $this->billing('free', '0', from: '2026-12-17');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$internet, $free]),
        ]), $this->firstMonth);

        $this->assertSame([['2026-12-01', null]], $this->spans($periods));
        $this->assertSame('0', $periods[0]->amountOf($free)?->trim()->toString());
        $this->assertSame(['2026-12-17', null], $this->days($periods[0]->billedDays($free)));
    }

    /**
     * A billing ending in the middle of a month comes to a part of it, and to nothing after.
     *
     * @return void
     */
    public function testAnEndInTheMiddleOfAMonthIsAPartAndThenNothing(): void
    {
        $ending = $this->billing('ending', '310', until: '2027-01-15');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$ending]),
        ]), $this->firstMonth);

        $this->assertSame(
            [['2026-12-01', '2026-12-31'], ['2027-01-01', '2027-01-31'], ['2027-02-01', null]],
            $this->spans($periods),
        );
        $this->assertSame('150', $periods[1]->amountOf($ending)?->trim()->toString());
        $this->assertSame(['2027-01-01', '2027-01-15'], $this->days($periods[1]->billedDays($ending)));
        $this->assertSame([], $periods[2]->amounts);
        $this->assertSame([], $periods[2]->invoices);
    }

    /**
     * The invoices are split the way invoicing splits them, out of what each billing comes to in the
     * month rather than its whole monthly price.
     *
     * @return void
     */
    public function testTheInvoicesAreSplitAsInvoicingSplitsThem(): void
    {
        $alone = $this->billing('alone', '100', separate: true, from: '2026-12-17');
        $rest = $this->billing('rest', '350');
        $tv = $this->billing('tv', '259');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$alone, $rest]),
            $this->contract('TV', [$tv], separateType: true),
        ]), $this->firstMonth);

        $invoices = $periods[0]->invoices;
        $this->assertCount(3, $invoices);
        $this->assertSame($alone, $invoices[0]->billing);
        $this->assertSame('48.39', $invoices[0]->total->toString());
        $this->assertSame('TV', $invoices[1]->contract?->number);
        $this->assertNull($invoices[2]->contract);
        $this->assertSame('350', $invoices[2]->total->trim()->toString());
        $this->assertSame('657.39', $periods[0]->total->toString());
    }

    /**
     * A contract whose state is not billed is worked out and adds its own columns, but it is on no
     * invoice and adds up on its own.
     *
     * @return void
     */
    public function testAContractNotBilledIsShownButNotInvoiced(): void
    {
        $internet = $this->billing('internet', '500');
        $waiting = $this->billing('waiting', '400', from: '2027-01-01');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$internet]),
            $this->contract('Waiting', [$waiting], billed: false),
        ]), $this->firstMonth);

        $this->assertSame([['2026-12-01', '2026-12-31'], ['2027-01-01', null]], $this->spans($periods));
        $this->assertNull($periods[0]->amountOf($waiting));
        $this->assertSame('400', $periods[1]->amountOf($waiting)?->trim()->toString());
        $this->assertSame('500', $periods[1]->total->trim()->toString());
        $this->assertSame('400', $periods[1]->unbilledTotal->trim()->toString());
        $this->assertCount(1, $periods[1]->invoices);
        $this->assertSame([$internet], $periods[1]->invoices[0]->items);
    }

    /**
     * The state of a contract is the one of now, so it has no bearing on a month already invoiced:
     * a contract ended since is on its invoices. From the first month not invoiced yet it is left
     * out, and that is a column of its own though no billing changes.
     *
     * @return void
     */
    public function testAContractNotBilledNowCountsInAMonthAlreadyInvoiced(): void
    {
        $internet = $this->billing('internet', '500');
        $ended = $this->billing('ended', '400');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$internet]),
            $this->contract('Ended', [$ended], billed: false),
        ]), $this->firstMonth, new Date('2026-12-31'));

        $this->assertSame([['2026-12-01', '2026-12-31'], ['2027-01-01', null]], $this->spans($periods));

        $this->assertTrue($periods[0]->settled);
        $this->assertSame('900', $periods[0]->total->trim()->toString());
        $this->assertSame([$internet, $ended], $periods[0]->invoices[0]->items);

        $this->assertFalse($periods[1]->settled);
        $this->assertSame('500', $periods[1]->total->trim()->toString());
        $this->assertSame('400', $periods[1]->unbilledTotal->trim()->toString());
    }

    /**
     * Where every contract is billed, a month already invoiced and the ones after it come to the same
     * and are one period.
     *
     * @return void
     */
    public function testAMonthAlreadyInvoicedIsNoColumnOfItsOwn(): void
    {
        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$this->billing('internet', '500')]),
        ]), $this->firstMonth, new Date('2026-12-31'));

        $this->assertSame([['2026-12-01', null]], $this->spans($periods));
    }

    /**
     * What ended before the first month is not in the preview, and its end adds no column.
     *
     * @return void
     */
    public function testWhatEndedBeforeIsNotThere(): void
    {
        $internet = $this->billing('internet', '500');
        $ended = $this->billing('ended', '70', until: '2026-11-30');

        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$internet, $ended]),
        ]), $this->firstMonth);

        $this->assertSame([['2026-12-01', null]], $this->spans($periods));
        $this->assertNull($periods[0]->amountOf($ended));
        $this->assertSame('500', $periods[0]->total->trim()->toString());
    }

    /**
     * Any day of the first month will do, the preview starts on its first.
     *
     * @return void
     */
    public function testThePreviewStartsOnTheFirstOfTheMonth(): void
    {
        $periods = (new BillingPreview())->of($this->customer([
            $this->contract('A', [$this->billing('internet', '500')]),
        ]), new Date('2026-12-19'));

        $this->assertSame([['2026-12-01', null]], $this->spans($periods));
    }

    /**
     * @param list<\App\Service\BillingPreview\PreviewPeriod> $periods The periods.
     * @return list<array{0: string, 1: string|null}> The first and the last day of each.
     */
    private function spans(array $periods): array
    {
        return array_map(
            fn(PreviewPeriod $period): array => [$period->from->toDateString(), $period->until?->toDateString()],
            $periods,
        );
    }

    /**
     * @param array{0: \Cake\I18n\Date, 1: \Cake\I18n\Date|null}|null $days The first and the last day.
     * @return list<string|null>|null
     */
    private function days(?array $days): ?array
    {
        return $days === null ? null : [$days[0]->toDateString(), $days[1]?->toDateString()];
    }

    /**
     * @param list<\App\Model\Entity\Contract> $contracts Their contracts.
     * @return \App\Model\Entity\Customer
     */
    private function customer(array $contracts): Customer
    {
        return new Customer(['contracts' => $contracts]);
    }

    /**
     * @param string $number Its number.
     * @param list<\App\Model\Entity\Billing> $billings What it bills.
     * @param bool $separateType Whether its service type is invoiced separately.
     * @param bool $billed Whether its state is billed.
     * @return \App\Model\Entity\Contract
     */
    private function contract(
        string $number,
        array $billings,
        bool $separateType = false,
        bool $billed = true,
    ): Contract {
        return new Contract([
            'number' => $number,
            'billings' => $billings,
            'service_type' => new ServiceType(['separate_invoice' => $separateType]),
            'contract_state' => new ContractState(['billed' => $billed, 'active_services' => true]),
        ]);
    }

    /**
     * @param string $id Its id.
     * @param string $price Its monthly price.
     * @param bool $separate Whether it is invoiced on its own.
     * @param string $from Its first day.
     * @param string|null $until Its last day.
     * @return \App\Model\Entity\Billing
     */
    private function billing(
        string $id,
        string $price,
        bool $separate = false,
        string $from = '2025-01-01',
        ?string $until = null,
    ): Billing {
        return new Billing([
            'id' => $id,
            'price' => Decimal::create($price),
            'quantity' => 1,
            'separate_invoice' => $separate,
            'billing_from' => new Date($from),
            'billing_until' => $until === null ? null : new Date($until),
        ]);
    }
}
