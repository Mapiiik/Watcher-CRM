<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Model\Table\CustomersTable;
use App\Test\Traits\TableTestTrait;
use Cake\I18n\Date;
use Cake\TestSuite\TestCase;
use Override;

/**
 * App\Model\Table\CustomersTable Test Case
 */
class CustomersTableTest extends TestCase
{
    use TableTestTrait;

    /**
     * Test subject
     *
     * @var \App\Model\Table\CustomersTable
     */
    protected $Customers;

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
        'app.Emails',
        'app.Labels',
        'app.CustomerLabels',
        'app.Logins',
        'app.Phones',
        'app.SoldEquipments',
        'app.IpAddresses',
        'app.RemovedIpAddresses',
        'app.IpNetworks',
        'app.RemovedIpNetworks',
        'app.TaskStates',
        'app.TaskTypes',
        'app.Tasks',
        'app.TaskCollaborators',
        'app.DealerCommissions',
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
        $config = $this->getTableLocator()->exists('Customers') ? [] : ['className' => CustomersTable::class];
        $this->Customers = $this->getTableLocator()->get('Customers', $config);
    }

    /**
     * tearDown method
     *
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        unset($this->Customers);

        parent::tearDown();
    }

    /**
     * A new record with nothing filled in is refused - see the trait for why that is the question
     * worth asking here.
     *
     * @return void
     * @link \App\Model\Table\CustomersTable::validationDefault()
     */
    public function testValidationDefault(): void
    {
        $this->assertEmptyRecordIsRefused($this->Customers);
    }

    /**
     * The rules refuse a record whose references point nowhere - see the trait for why that is
     * the question worth asking here.
     *
     * @return void
     * @link \App\Model\Table\CustomersTable::buildRules()
     */
    public function testBuildRules(): void
    {
        $this->assertDanglingReferencesAreRefused($this->Customers);
    }

    /**
     * The preview is worked out from the contracts of every state, the billings that have not
     * ended before it starts, and only the one contract where it is asked for one.
     *
     * @return void
     * @link \App\Model\Table\CustomersTable::findForBillingPreview()
     */
    public function testFindForBillingPreview(): void
    {
        $customerId = '403bab0e-52cd-4a8e-83f8-43c2457d0481';
        $this->fetchTable('ContractStates')->updateAll(['billed' => false], []);

        /** @var \App\Model\Entity\Customer $customer */
        $customer = $this->Customers->find('forBillingPreview', from: new Date('2022-01-01'))
            ->where(['Customers.id' => $customerId])
            ->firstOrFail();

        $billings = [];
        foreach ($customer->contracts as $contract) {
            $this->assertFalse($contract->billed);
            foreach ($contract->billings as $billing) {
                $billings[] = $billing->id;
            }
        }
        sort($billings);
        $this->assertSame(
            ['b2000000-0000-4000-8000-000000000002', 'b3000000-0000-4000-8000-000000000003'],
            $billings,
        );
        $this->assertNotNull($customer->accounting_profile);

        /** @var \App\Model\Entity\Customer $one */
        $one = $this->Customers->find(
            'forBillingPreview',
            from: new Date('2022-01-01'),
            contractId: '9c0d5e5c-2a6b-4f8e-9a3d-1b7c4e2f6a90',
        )
            ->where(['Customers.id' => $customerId])
            ->firstOrFail();

        $this->assertCount(1, $one->contracts);
        $this->assertSame('The other contract', $one->contracts[0]->number);
    }
}
