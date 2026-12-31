<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Service;

use App\Test\Traits\ConfigureTestTrait;
use Bookkeeping\Model\Table\InvoicesTable;
use Bookkeeping\Model\ValueObject\InvoiceDraft;
use Bookkeeping\Service\InvoiceMapperService;
use Cake\I18n\Date;
use Cake\TestSuite\TestCase;
use Override;
use PhpCollective\DecimalObject\Decimal;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Bookkeeping\Service\InvoiceMapperService Test Case
 */
#[CoversClass(InvoiceMapperService::class)]
class InvoiceMapperServiceTest extends TestCase
{
    use ConfigureTestTrait;

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.AccountingProfiles',
        'app.Customers',
        'plugin.Bookkeeping.Invoices',
    ];

    /**
     * setUp method
     *
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->withConfigure(['Customers.series' => 117000]);
        $this->fetchTable(InvoicesTable::class)->deleteAll([]);
    }

    /**
     * tearDown method
     *
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->restoreConfigure();

        parent::tearDown();
    }

    /**
     * An invoice of 2026 as the accounting system has it.
     *
     * @param string $number Invoice number.
     * @param string $debt What is left to pay.
     * @param string $customerNumber Customer number.
     * @return \Bookkeeping\Model\ValueObject\InvoiceDraft
     */
    private function draft(string $number, string $debt = '0', string $customerNumber = '117001'): InvoiceDraft
    {
        $draft = new InvoiceDraft();
        $draft->number = $number;
        $draft->variableSymbol = $customerNumber;
        $draft->customerNumber = $customerNumber;
        $draft->creationDate = new Date('2026-09-30');
        $draft->dueDate = new Date('2026-10-14');
        $draft->text = 'Internet access 9/2026';
        $draft->total = Decimal::create('121', 2);
        $draft->debt = Decimal::create($debt, 2);
        $draft->accountingIdentifier = 'ID-' . $number;

        return $draft;
    }

    /**
     * The invoices left out are named: those not of a customer, and those with something missing.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceMapperService::mapAndSave()
     */
    public function testTheSkippedInvoicesAreNamed(): void
    {
        $incomplete = $this->draft('2026003');
        $incomplete->text = null;

        $result = (new InvoiceMapperService())->mapAndSave([
            $this->draft('2026001'),
            $this->draft('2026002', customerNumber: '42'),
            $incomplete,
        ]);

        $this->assertSame([
            'imported' => 3,
            'created' => 1,
            'modified' => 0,
            'skipped' => 2,
            'skipped_numbers' => ['2026002', '2026003'],
        ], $result);
    }

    /**
     * An identifier that comes with another invoice than before moves to it, also when two invoices
     * have swapped theirs.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceMapperService::mapAndSave()
     */
    public function testAnIdentifierMovesToTheInvoiceItComesWith(): void
    {
        $mapper = new InvoiceMapperService();
        $mapper->mapAndSave([$this->draft('2026001'), $this->draft('2026002'), $this->draft('2026003')]);

        $renumbered = $this->draft('2026009');
        $renumbered->accountingIdentifier = 'ID-2026001';
        $second = $this->draft('2026002');
        $second->accountingIdentifier = 'ID-2026003';
        $third = $this->draft('2026003');
        $third->accountingIdentifier = 'ID-2026002';

        $result = $mapper->mapAndSave([$renumbered, $second, $third]);

        $this->assertSame(1, $result['created']);
        $this->assertSame(2, $result['modified']);
        $this->assertSame(
            ['2026001' => null, '2026002' => 'ID-2026003', '2026003' => 'ID-2026002', '2026009' => 'ID-2026001'],
            $this->fetchTable(InvoicesTable::class)
                ->find('list', keyField: 'number', valueField: 'accounting_identifier')
                ->orderBy(['number' => 'ASC'])
                ->toArray(),
        );
    }

    /**
     * Of the invoices the accounting system does not have, the unpaid ones are named. The same
     * number in another year is another invoice.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceMapperService::unpaidNumbersNotAmong()
     */
    public function testTheUnpaidInvoicesNotAmongTheGivenOnesAreNamed(): void
    {
        $mapper = new InvoiceMapperService();
        $mapper->mapAndSave([
            $this->draft('2026001', '121'),
            $this->draft('2026002', '121'),
            $this->draft('2026003', '0'),
            $this->draft('2026004', '121'),
        ]);

        $ofAnotherYear = $this->draft('2026004', '121');
        $ofAnotherYear->creationDate = new Date('2025-09-30');

        $this->assertSame(
            ['2026002', '2026004'],
            $mapper->unpaidNumbersNotAmong([$this->draft('2026001', '121'), $ofAnotherYear]),
        );
    }
}
