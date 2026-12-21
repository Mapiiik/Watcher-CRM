<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Model\Entity\CustomerProposal;
use App\Model\Table\CustomerProposalsTable;
use Cake\TestSuite\TestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * App\Model\Table\CustomerProposalsTable Test Case
 */
#[CoversClass(CustomerProposalsTable::class)]
class CustomerProposalsTableTest extends TestCase
{
    /**
     * The customer of the fixture proposal, which is their number 1.
     */
    private const CUSTOMER_ID = '403bab0e-52cd-4a8e-83f8-43c2457d0481';

    /**
     * A customer with no proposal of their own yet.
     */
    private const OTHER_CUSTOMER_ID = 'ae128a49-82fd-4b80-921f-f11af75fd113';

    /**
     * The proposal the fixture carries.
     */
    private const ROUND_ID = 'a7c1d5e2-3f48-4b90-9c61-2d0e7a5b8f34';

    /**
     * Test subject
     *
     * @var \App\Model\Table\CustomerProposalsTable
     */
    protected CustomerProposalsTable $Proposals;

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
        'app.ContractVersions',
        'app.CustomerProposals',
        'app.ContractProposals',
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

        /** @var \App\Model\Table\CustomerProposalsTable $proposals */
        $proposals = $this->getTableLocator()->get('CustomerProposals');
        $this->Proposals = $proposals;
    }

    /**
     * A new proposal takes the number after the customer's last one.
     *
     * @return void
     */
    public function testANewProposalTakesTheNextNumber(): void
    {
        $this->assertSame(2, $this->aProposalFor(self::CUSTOMER_ID)->number);
        $this->assertSame(3, $this->aProposalFor(self::CUSTOMER_ID)->number);
    }

    /**
     * Every customer counts their own proposals.
     *
     * @return void
     */
    public function testEachCustomerCountsOnTheirOwn(): void
    {
        $this->assertSame(1, $this->aProposalFor(self::OTHER_CUSTOMER_ID)->number);
        $this->assertSame(2, $this->aProposalFor(self::CUSTOMER_ID)->number);
    }

    /**
     * The number is not something a form says.
     *
     * @return void
     */
    public function testTheNumberIsNotTakenFromOutside(): void
    {
        $proposal = $this->Proposals->newEntity([
            'customer_id' => self::CUSTOMER_ID,
            'effective_from' => '2027-01-01',
            'number' => 99,
        ]);
        $this->Proposals->saveOrFail($proposal);

        $this->assertSame(2, $proposal->number);
    }

    /**
     * Once given, the number stays, whatever happens to the proposal afterwards.
     *
     * @return void
     */
    public function testTheNumberStaysThroughRevokingAndRestoring(): void
    {
        $proposal = $this->aProposalFor(self::CUSTOMER_ID);

        $this->assertTrue($this->Proposals->giveUpOnTheProposal($proposal, null));
        $this->assertTrue($this->Proposals->restoreTheProposal($proposal));

        $this->assertSame(2, $this->Proposals->get($proposal->id)->number);
    }

    /**
     * The name leads with the number, which is what tells two proposals for the same day apart.
     *
     * @return void
     */
    public function testTheNameLeadsWithTheNumber(): void
    {
        $proposal = $this->Proposals->get(self::ROUND_ID, contain: ['ContractProposals']);

        $this->assertSame('# 1', $proposal->getNumberLabel());
        $this->assertStringStartsWith('# 1: Contract proposals from ', $proposal->getName());
    }

    /**
     * A proposal for the customer, saved the way the application saves one.
     *
     * @param string $customer_id Whose.
     * @return \App\Model\Entity\CustomerProposal
     */
    private function aProposalFor(string $customer_id): CustomerProposal
    {
        $proposal = $this->Proposals->newEntity([
            'customer_id' => $customer_id,
            'effective_from' => '2027-01-01',
        ]);

        return $this->Proposals->saveOrFail($proposal);
    }
}
