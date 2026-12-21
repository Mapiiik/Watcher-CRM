<?php
declare(strict_types=1);

namespace App\Test\TestCase\Model\Table;

use App\Model\Audit\AuditTrail;
use App\Model\Entity\CustomerProposal;
use App\Model\Enum\CustomerProposalPurpose;
use App\Model\Table\CustomerProposalsTable;
use Cake\TestSuite\TestCase;
use Cake\Utility\Text;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;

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
     * The proposal the fixture carries, with nothing of the customer's own.
     */
    private const ROUND_ID = 'a7c1d5e2-3f48-4b90-9c61-2d0e7a5b8f34';

    /**
     * The papers of a contract in it, the only ones.
     */
    private const PAPERS_ID = 'c9a1f2b3-4d5e-4f60-8a71-9b2c3d4e5f60';

    /**
     * Another contract of the customer's, for papers beside them.
     */
    private const OTHER_CONTRACT_ID = '9c0d5e5c-2a6b-4f8e-9a3d-1b7c4e2f6a90';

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
     * The last papers in a proposal with nothing of its own take the proposal with them, at one
     * moment, so that restoring the proposal brings them back.
     *
     * @return void
     */
    public function testTheLastPapersTakeTheirProposalWithThem(): void
    {
        $papers = $this->getTableLocator()->get('ContractProposals');
        $those = $papers->get(self::PAPERS_ID);

        $this->assertTrue($this->Proposals->goesWithThePapers($those));
        $this->assertTrue($this->Proposals->giveUpOnThePapers($those, null));

        $proposal = $this->Proposals->get(self::ROUND_ID);
        $given = $papers->get(self::PAPERS_ID);
        $this->assertTrue($proposal->hasBeenRevoked());
        $this->assertNotNull($given->revoked);
        $this->assertTrue($proposal->revoked?->equals($given->revoked));

        $this->assertTrue($this->Proposals->restoreTheProposal($proposal));
        $this->assertFalse($papers->get(self::PAPERS_ID)->hasBeenRevoked());
    }

    /**
     * Papers with others beside them go on their own, and so do papers whose proposal asks
     * something of the customer themselves, and papers beside ones already applied.
     *
     * @param string $beside What else the proposal holds or asks for.
     * @return void
     */
    #[DataProvider('somethingElseInTheProposal')]
    public function testPapersGoAloneWhereSomethingElseIsInTheProposal(string $beside): void
    {
        $connection = $this->Proposals->getConnection();
        match ($beside) {
            'consent' => $connection->execute(
                'UPDATE customer_proposals SET purpose = ? WHERE id = ?',
                [CustomerProposalPurpose::GdprConsent->value, self::ROUND_ID],
            ),
            'papers' => $this->otherPapers(null),
            'applied papers' => $this->otherPapers('2026-12-01 10:00:00'),
            default => $this->fail('Nothing is known about ' . $beside),
        };

        $papers = $this->getTableLocator()->get('ContractProposals');
        $those = $papers->get(self::PAPERS_ID);

        $this->assertFalse($this->Proposals->goesWithThePapers($those));
        $this->assertTrue($this->Proposals->giveUpOnThePapers($those, null));

        $this->assertTrue($papers->get(self::PAPERS_ID)->hasBeenRevoked());
        $this->assertFalse($this->Proposals->get(self::ROUND_ID)->hasBeenRevoked());
    }

    /**
     * Given up on inside a transaction of the caller's, the papers are logged under its trail,
     * since nothing written inside a transaction reaches the audit log on its own.
     *
     * @return void
     */
    public function testPapersGivenUpOnInsideATransactionAreLogged(): void
    {
        $this->otherPapers(null);
        $connection = $this->Proposals->getConnection();
        $connection->execute('DELETE FROM audit_logs');

        $papers = $this->getTableLocator()->get('ContractProposals');
        $those = $papers->get(self::PAPERS_ID);
        $trail = new AuditTrail();

        $connection->transactional(fn(): bool => $this->Proposals->giveUpOnThePapers($those, null, $trail));
        $trail->flush($papers, $those);

        $logged = $connection->execute(
            "SELECT primary_key #>> '{}' AS id FROM audit_logs
            WHERE type = 'update' AND jsonb_exists(changed::jsonb, 'revoked')",
        )->fetchAll('assoc');
        $this->assertSame([self::PAPERS_ID], array_column($logged, 'id'));
    }

    /**
     * What else may be in the proposal.
     *
     * @return array<string, array{string}>
     */
    public static function somethingElseInTheProposal(): array
    {
        return [
            'a consent asked of the customer' => ['consent'],
            'papers of another contract' => ['papers'],
            'papers of another contract, applied' => ['applied papers'],
        ];
    }

    /**
     * Papers of the customer's other contract in the fixture proposal, beside its own.
     *
     * @param string|null $applied When they were applied, if they were.
     * @return void
     */
    private function otherPapers(?string $applied): void
    {
        $connection = $this->Proposals->getConnection();
        $row = $connection->execute('SELECT * FROM contract_proposals WHERE id = ?', [self::PAPERS_ID])
            ->fetch('assoc');
        $this->assertIsArray($row);

        // Copied in the database, which keeps every column's type as it is.
        $given = ['id' => Text::uuid(), 'contract_id' => self::OTHER_CONTRACT_ID, 'applied' => $applied];
        $columns = array_keys($row);
        $values = array_map(
            fn(string $column): string => array_key_exists($column, $given)
                ? ':' . $column . '::' . ($column === 'applied' ? 'timestamptz' : 'uuid')
                : $column,
            $columns,
        );
        $connection->execute(
            sprintf(
                'INSERT INTO contract_proposals (%s) SELECT %s FROM contract_proposals WHERE id = :from',
                implode(', ', $columns),
                implode(', ', $values),
            ),
            $given + ['from' => self::PAPERS_ID],
        );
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
