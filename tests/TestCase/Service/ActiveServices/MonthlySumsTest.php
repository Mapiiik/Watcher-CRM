<?php
declare(strict_types=1);

namespace App\Test\TestCase\Service\ActiveServices;

use App\Model\Entity\Billing;
use App\Model\Table\AccountingProfilesTable;
use App\Model\Table\BillingsTable;
use App\Model\Table\ContractsTable;
use App\Model\Table\ContractStatesTable;
use App\Model\Table\CustomersTable;
use App\Service\ActiveServices\AccountingProfileSum;
use App\Service\ActiveServices\MonthlySums;
use App\Test\Traits\ConfigureTestTrait;
use Bookkeeping\Service\InvoiceGenerationService;
use Cake\I18n\Date;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\TestSuite\TestCase;
use Override;
use PhpCollective\DecimalObject\Decimal;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * App\Service\ActiveServices\MonthlySums Test Case
 *
 * June 2026 throughout, rounded up to whole crowns, which is where a sum of full prices and a sum of
 * invoices part the most.
 */
#[CoversClass(MonthlySums::class)]
#[CoversClass(AccountingProfileSum::class)]
class MonthlySumsTest extends TestCase
{
    use ConfigureTestTrait;
    use LocatorAwareTrait;

    private const CUSTOMER_ID = '403bab0e-52cd-4a8e-83f8-43c2457d0481';

    private const OTHER_CUSTOMER_ID = 'ae128a49-82fd-4b80-921f-f11af75fd113';

    private const CONTRACT_ID = '7f76dc3f-a11b-4109-958b-4b0382545a66';

    private const OTHER_CONTRACT_ID = '9c0d5e5c-2a6b-4f8e-9a3d-1b7c4e2f6a90';

    private const PROFILE_ID = 'ab05963c-1531-4677-a9ee-80cecde25124';

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.AccountingProfiles',
        'app.Customers',
        'app.Countries',
        'app.Addresses',
        'app.Commissions',
        'app.ContractStates',
        'app.ServiceTypes',
        'app.Contracts',
        'app.ConnectionProfiles',
        'app.Services',
        'app.Billings',
        'app.Emails',
        'app.Phones',
        'plugin.Settings.Settings',
    ];

    /**
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->withConfigure(['Billings.roundingPlaces' => 0, 'Billings.roundingType' => 'CEIL']);

        $this->fetchTable(BillingsTable::class)->deleteAll(['1 = 1']);
        $this->reverseCharge(false);
    }

    /**
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->restoreConfigure();

        parent::tearDown();
    }

    /**
     * What the overview says is invoiced is what invoicing issues: parts of a month, discounts,
     * rounding, a contract that is not billed and billings without a service included.
     *
     * @param bool $reverseCharge Whether the VAT is left to the customer.
     * @return void
     * @link \App\Service\ActiveServices\MonthlySums::byAccountingProfile()
     */
    #[TestWith([false])]
    #[TestWith([true])]
    public function testWhatIsInvoicedIsWhatInvoicingIssues(bool $reverseCharge): void
    {
        $this->reverseCharge($reverseCharge);
        $this->otherContractIsNotBilledNow();

        $this->billing('300', '2020-01-01');
        $this->billing('100', '2026-06-17');
        $this->billing('250', '2020-01-01', '2026-06-10', ['percentage_discount' => 15]);
        $this->billing('99.90', '2020-01-01', null, ['fixed_discount' => '10']);
        $this->billing('500', '2020-01-01', null, ['contract_id' => self::OTHER_CONTRACT_ID]);

        $profile = $this->fetchTable(AccountingProfilesTable::class)->get(self::PROFILE_ID);
        $issued = Decimal::create(0, 2);
        $drafts = (new InvoiceGenerationService($this->fetchTable(CustomersTable::class)))
            ->generate(new Date('2026-06-01'), $profile);
        foreach ($drafts as $draft) {
            $total = $draft->total ?? Decimal::create(0, 2);
            $issued = $issued->add(
                $reverseCharge ? Billing::calcVatBaseFromTotal($total, $profile->vat_rate) : $total,
            );
        }

        $this->assertTrue($issued->isPositive());
        $this->assertAmount((string)$issued, $this->june(settled: false)->invoiced);
    }

    /**
     * The way from the full prices to the invoices, step by step, with nothing lost on it.
     *
     * @return void
     * @link \App\Service\ActiveServices\MonthlySums::byAccountingProfile()
     */
    public function testEachStepSaysWhatItTakesAway(): void
    {
        $this->reverseCharge(true);
        $this->otherContractIsNotBilledNow();

        $this->billing('300', '2020-01-01');
        $this->billing('100', '2026-06-16');
        $this->billing('500', '2020-01-01', null, ['contract_id' => self::OTHER_CONTRACT_ID]);

        $sum = $this->june(settled: false);

        $this->assertAmount('900', $sum->full);
        $this->assertAmount('500', $sum->notBilledNow);
        $this->assertAmount('-50', $sum->partOfMonth);
        // the fixture's rate of VAT is a whole one
        $this->assertAmount('-175', $sum->reverseChargeVat);
        $this->assertAmount('175', $sum->invoiced);
    }

    /**
     * Each accounting profile is summed on its own, as each is invoiced on its own, and only the one
     * with reverse charge leaves the VAT out.
     *
     * @return void
     * @link \App\Service\ActiveServices\MonthlySums::byAccountingProfile()
     */
    public function testEachAccountingProfileIsSummedOnItsOwn(): void
    {
        $profiles = $this->fetchTable(AccountingProfilesTable::class);
        $other = $profiles->saveOrFail($profiles->newEntity(
            ['name' => 'Abroad', 'vat_rate' => 1, 'reverse_charge' => true, 'invoice_with_items' => false],
            ['validate' => false, 'accessibleFields' => ['*' => true]],
        ));
        $this->fetchTable(CustomersTable::class)->updateAll(
            ['accounting_profile_id' => $other->id],
            ['id' => self::OTHER_CUSTOMER_ID],
        );

        $this->billing('300', '2020-01-01');
        $this->billing('100', '2020-01-01', null, ['customer_id' => self::OTHER_CUSTOMER_ID]);

        $sums = $this->sums(settled: false)->byAccountingProfile($this->billings());

        $this->assertSame(
            [['Abroad', 100.0, 50.0], ['Lorem ipsum dolor sit amet', 300.0, 300.0]],
            array_map(fn(AccountingProfileSum $sum): array => [
                $sum->accountingProfile->name,
                $sum->full->toFloat(),
                $sum->invoiced->toFloat(),
            ], $sums),
        );
    }

    /**
     * The state of a contract is the one of now. A month already invoiced does not go by it and only
     * says what such contracts come to, while any other month leaves them out, as invoicing would.
     *
     * @return void
     * @link \App\Service\ActiveServices\MonthlySums::byAccountingProfile()
     */
    public function testTheStateOfNowHasNoSayInAMonthAlreadyInvoiced(): void
    {
        $this->otherContractIsNotBilledNow();
        $this->billing('300', '2020-01-01');
        $this->billing('500', '2020-01-01', '2026-06-15', ['contract_id' => self::OTHER_CONTRACT_ID]);

        $invoiced = $this->june(settled: true);
        $this->assertAmount('800', $invoiced->full);
        $this->assertAmount('500', $invoiced->notBilledNow);
        $this->assertAmount('-250', $invoiced->partOfMonth);
        $this->assertAmount('550', $invoiced->invoiced);

        $toBeInvoiced = $this->june(settled: false);
        $this->assertAmount('800', $toBeInvoiced->full);
        $this->assertAmount('500', $toBeInvoiced->notBilledNow);
        $this->assertAmount('0', $toBeInvoiced->partOfMonth);
        $this->assertAmount('300', $toBeInvoiced->invoiced);
    }

    /**
     * A service is known by its full prices, as it has been, and by what was invoiced for it.
     *
     * @return void
     * @link \App\Service\ActiveServices\MonthlySums::ofService()
     */
    public function testTheSumsOfAService(): void
    {
        $this->billing('300', '2020-01-01', null, ['quantity' => 2, 'percentage_discount' => 10]);
        $this->billing('100', '2026-06-16', null, ['fixed_discount' => '20']);

        $sums = $this->sums(settled: false)->ofService($this->billings());

        $this->assertSame(3, $sums['number_of_uses']);
        $this->assertSame(700.0, $sums['sum']);
        $this->assertSame(20.0, $sums['fixed_discount_sum']);
        $this->assertSame(60.0, $sums['percentage_discount_sum']);
        $this->assertSame(620.0, $sums['total_sum']);
        $this->assertSame(580.0, $sums['invoiced_sum']);
    }

    /**
     * The sums of June.
     *
     * @param bool $settled Whether June has been invoiced already.
     * @return \App\Service\ActiveServices\MonthlySums
     */
    private function sums(bool $settled): MonthlySums
    {
        return new MonthlySums(new Date('2026-06-15'), $settled);
    }

    /**
     * June of the only accounting profile there is.
     *
     * @param bool $settled Whether June has been invoiced already.
     * @return \App\Service\ActiveServices\AccountingProfileSum
     */
    private function june(bool $settled): AccountingProfileSum
    {
        $sums = $this->sums($settled)->byAccountingProfile($this->billings());
        $this->assertCount(1, $sums);
        $this->assertSame(self::PROFILE_ID, $sums[0]->accountingProfile->id);

        return $sums[0];
    }

    /**
     * Every billing, loaded as the overview loads them.
     *
     * @return list<\App\Model\Entity\Billing>
     */
    private function billings(): array
    {
        /** @var list<\App\Model\Entity\Billing> $billings */
        $billings = $this->fetchTable(BillingsTable::class)
            ->find()
            ->contain(['Services', 'Customers.AccountingProfiles', 'Contracts.ContractStates'])
            ->all()
            ->toList();

        return $billings;
    }

    /**
     * A billing without a service.
     *
     * @param string $price The price.
     * @param string $from First day billed.
     * @param string|null $until Last day billed.
     * @param array<string, mixed> $more What else it carries.
     * @return void
     */
    private function billing(string $price, string $from, ?string $until = null, array $more = []): void
    {
        $billings = $this->fetchTable(BillingsTable::class);
        $billings->saveOrFail($billings->newEntity($more + [
            'customer_id' => self::CUSTOMER_ID,
            'contract_id' => self::CONTRACT_ID,
            'text' => 'A line',
            'price' => $price,
            'quantity' => 1,
            'billing_from' => $from,
            'billing_until' => $until,
            'separate_invoice' => false,
        ], ['validate' => false, 'accessibleFields' => ['*' => true]]), ['checkRules' => false]);
    }

    /**
     * Put the other contract in a state that is not billed.
     *
     * @return void
     */
    private function otherContractIsNotBilledNow(): void
    {
        $states = $this->fetchTable(ContractStatesTable::class);
        $state = $states->saveOrFail($states->newEntity([
            'name' => 'Not billed',
            'color' => '#ffffff',
            'active_services' => false,
            'billed' => false,
            'blocked' => false,
        ], ['validate' => false, 'accessibleFields' => ['*' => true]]), ['checkRules' => false]);

        $this->fetchTable(ContractsTable::class)->updateAll(
            ['contract_state_id' => $state->id],
            ['id' => self::OTHER_CONTRACT_ID],
        );
    }

    /**
     * @param bool $reverseCharge Whether the accounting profile leaves the VAT to the customer.
     * @return void
     */
    private function reverseCharge(bool $reverseCharge): void
    {
        $this->fetchTable(AccountingProfilesTable::class)->updateAll(['reverse_charge' => $reverseCharge], ['1 = 1']);
    }

    /**
     * @param string $expected The amount.
     * @param \PhpCollective\DecimalObject\Decimal $actual What came out.
     * @param string $message What it means when it differs.
     * @return void
     */
    private function assertAmount(string $expected, Decimal $actual, string $message = ''): void
    {
        $this->assertTrue($actual->equals(Decimal::create($expected)), trim("$message $expected is not $actual"));
    }
}
