<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Rule;

use App\Model\Rule\EndDateRequiredByContractStateRule;
use App\Model\Table\BillingsTable;
use Cake\Datasource\EntityInterface;
use Cake\TestSuite\TestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;

/**
 * App\Model\Rule\EndDateRequiredByContractStateRule Test Case
 *
 * Asked through a save of each of the three kinds of record it guards, as that is where the rule is
 * put to work. The fixtures' contract has ended on both of its dates already.
 */
#[UsesClass(EndDateRequiredByContractStateRule::class)]
class EndDateRequiredByContractStateRuleTest extends TestCase
{
    /**
     * The contract the records are hung on, terminated and uninstalled on the same day.
     *
     * @var string
     */
    private const CONTRACT_ID = '7f76dc3f-a11b-4109-958b-4b0382545a66';

    /**
     * The contract's customer.
     *
     * @var string
     */
    private const CUSTOMER_ID = '403bab0e-52cd-4a8e-83f8-43c2457d0481';

    /**
     * An equipment type the fixtures carry.
     *
     * @var string
     */
    private const EQUIPMENT_TYPE_ID = '582ff5cb-62c6-42bd-a1bb-7f3d167124a4';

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
        'app.EquipmentTypes',
        'app.BorrowedEquipments',
        'app.ContractVersions',
    ];

    /**
     * The three kinds of record, each with the state flag asking it to end with the contract, the
     * field holding its end, and a field an unrelated edit changes.
     *
     * @return array<string, array{string, string, string, string}>
     */
    public static function records(): array
    {
        return [
            'billing' => ['Billings', 'requires_billings_matching_termination', 'billing_until', 'note'],
            'contract version' => [
                'ContractVersions',
                'requires_versions_matching_termination',
                'valid_until',
                'note',
            ],
            'borrowed equipment' => [
                'BorrowedEquipments',
                'requires_equipments_matching_uninstallation',
                'borrowed_until',
                'serial_number',
            ],
        ];
    }

    /**
     * Left to the edit of the contract, a record running on with no end would be found only when
     * somebody next corrects the contract's date.
     *
     * @return void
     */
    #[DataProvider('records')]
    public function testAnOpenRecordOnAnEndedContractIsRefused(
        string $table,
        string $flag,
        string $end,
        string $unrelated,
    ): void {
        $this->theStateAsksFor([$flag => true]);
        $record = $this->newRecord($table);

        $this->assertFalse($this->getTableLocator()->get($table)->save($record));
        $this->assertNotEmpty($record->getError($end));
    }

    /**
     * @return void
     */
    #[DataProvider('records')]
    public function testARecordWithAnEndIsTaken(
        string $table,
        string $flag,
        string $end,
        string $unrelated,
    ): void {
        $this->theStateAsksFor([$flag => true]);
        $record = $this->newRecord($table);
        $record->set($end, $record->get($this->startField($table))->addMonths(1));

        $this->assertNotFalse($this->getTableLocator()->get($table)->save($record));
    }

    /**
     * A state that does not ask the records to end with the contract lets them run on.
     *
     * @return void
     */
    #[DataProvider('records')]
    public function testAnOpenRecordIsTakenWhereTheStateDoesNotAsk(
        string $table,
        string $flag,
        string $end,
        string $unrelated,
    ): void {
        $this->theStateAsksFor([$flag => false]);

        $this->assertNotFalse($this->getTableLocator()->get($table)->save($this->newRecord($table)));
    }

    /**
     * A contract that has not ended yet has no day for its records to end on.
     *
     * @return void
     */
    #[DataProvider('records')]
    public function testAnOpenRecordIsTakenWhileTheContractRuns(
        string $table,
        string $flag,
        string $end,
        string $unrelated,
    ): void {
        $this->theStateAsksFor([$flag => true]);
        $this->getTableLocator()->get('Contracts')->updateAll(
            ['termination_date' => null, 'uninstallation_date' => null],
            ['id' => self::CONTRACT_ID],
        );

        $this->assertNotFalse($this->getTableLocator()->get($table)->save($this->newRecord($table)));
    }

    /**
     * A record kept from before does not stand in the way of an edit that leaves its end alone.
     *
     * @return void
     */
    #[DataProvider('records')]
    public function testAnOpenRecordKeptFromBeforeTakesAnUnrelatedEdit(
        string $table,
        string $flag,
        string $end,
        string $unrelated,
    ): void {
        $records = $this->getTableLocator()->get($table);
        $this->theStateAsksFor([$flag => false]);
        $kept = $records->saveOrFail($this->newRecord($table));
        $this->theStateAsksFor([$flag => true]);

        $kept = $records->get($kept->get('id'));
        $kept->set($unrelated, 'Changed later');

        $this->assertNotFalse($records->save($kept));
    }

    /**
     * Raise or lower flags on every state, the contract's among them.
     *
     * @param array<string, bool> $flags Flags to set.
     * @return void
     */
    private function theStateAsksFor(array $flags): void
    {
        $this->getTableLocator()->get('ContractStates')->updateAll($flags, ['1 = 1']);
    }

    /**
     * The field holding the day the record starts.
     *
     * @param string $table Table of the record.
     * @return string
     */
    private function startField(string $table): string
    {
        return match ($table) {
            'Billings' => 'billing_from',
            'ContractVersions' => 'valid_from',
            'BorrowedEquipments' => 'borrowed_from',
            default => throw new InvalidArgumentException('No record kept in ' . $table),
        };
    }

    /**
     * A record of the given kind on the fixtures' contract, with no end.
     *
     * The billing starts where nothing has been invoiced yet, which depends on the day the test is
     * run on, so it is made here rather than in a fixture.
     *
     * @param string $table Table of the record.
     * @return \Cake\Datasource\EntityInterface
     */
    private function newRecord(string $table): EntityInterface
    {
        $fields = match ($table) {
            'Billings' => [
                'customer_id' => self::CUSTOMER_ID,
                'text' => 'Something extra',
                'quantity' => 1,
                'separate_invoice' => false,
                'billing_from' => $this->billings()->firstOpenPeriodStart()->toDateString(),
            ],
            'ContractVersions' => [
                'valid_from' => '2026-01-01',
                'number_of_amendments' => 0,
                'obligations_settled' => true,
            ],
            'BorrowedEquipments' => [
                'customer_id' => self::CUSTOMER_ID,
                'equipment_type_id' => self::EQUIPMENT_TYPE_ID,
                'borrowed_from' => '2026-01-01',
            ],
            default => throw new InvalidArgumentException('No record kept in ' . $table),
        };

        return $this->getTableLocator()->get($table)->newEntity($fields + ['contract_id' => self::CONTRACT_ID]);
    }

    /**
     * @return \App\Model\Table\BillingsTable
     */
    private function billings(): BillingsTable
    {
        /** @var \App\Model\Table\BillingsTable $billings */
        $billings = $this->getTableLocator()->get('Billings');

        return $billings;
    }
}
