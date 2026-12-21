<?php
declare(strict_types=1);

namespace App\Test\TestCase\Migrations;

use Cake\Database\Connection;
use Cake\Datasource\ConnectionManager;
use Cake\TestSuite\TestCase;
use Migrations\Migrations;
use Override;
use PDOException;

/**
 * The numbering of the proposals already there, run for real on the test database.
 */
class CustomerProposalsAreNumberedTest extends TestCase
{
    /**
     * The version of the migration.
     */
    private const VERSION = 20261221120000;

    /**
     * The customer of the fixture proposal.
     */
    private const CUSTOMER_ID = '403bab0e-52cd-4a8e-83f8-43c2457d0481';

    /**
     * Another customer.
     */
    private const OTHER_CUSTOMER_ID = 'ae128a49-82fd-4b80-921f-f11af75fd113';

    /**
     * The proposal the fixture carries, made on 2026-03-04.
     */
    private const ROUND_ID = 'a7c1d5e2-3f48-4b90-9c61-2d0e7a5b8f34';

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

    private Migrations $migrations;

    private Connection $connection;

    /**
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        /** @var \Cake\Database\Connection $connection */
        $connection = ConnectionManager::get('test');
        $this->connection = $connection;
        $this->migrations = new Migrations(['connection' => 'test']);
    }

    /**
     * Whatever happened, the database goes back to what the rest of the suite expects.
     *
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->migrations->migrate();

        parent::tearDown();
    }

    /**
     * The proposals already there are numbered in the order they were made, each customer apart.
     *
     * @return void
     */
    public function testTheProposalsThereAreNumberedInTheOrderTheyWereMade(): void
    {
        $this->rollBack();
        $earlier = $this->aProposal(self::CUSTOMER_ID, '2026-01-01 08:00:00');
        $later = $this->aProposal(self::CUSTOMER_ID, '2026-12-14 12:23:09');
        $elsewhere = $this->aProposal(self::OTHER_CUSTOMER_ID, '2026-12-14 08:54:15');

        $this->assertTrue($this->migrations->migrate());

        $this->assertSame(1, $this->numberOf($earlier));
        $this->assertSame(2, $this->numberOf(self::ROUND_ID));
        $this->assertSame(3, $this->numberOf($later));
        $this->assertSame(1, $this->numberOf($elsewhere));
    }

    /**
     * A customer cannot have one number twice.
     *
     * @return void
     */
    public function testANumberIsTheCustomersOnce(): void
    {
        $this->expectException(PDOException::class);

        $this->connection->execute(
            "INSERT INTO customer_proposals (id, customer_id, number, effective_from, created, modified)
            VALUES (gen_random_uuid(), ?, 1, '2027-01-01', now(), now())",
            [self::CUSTOMER_ID],
        );
    }

    /**
     * Back to what stood before the migration and whatever came after it.
     *
     * @return void
     */
    private function rollBack(): void
    {
        $versions = array_map(fn(array $row): int => (int)$row['id'], $this->migrations->status());
        sort($versions);
        $position = array_search(self::VERSION, $versions, true);
        $this->assertIsInt($position);

        $this->migrations->rollback(['target' => $versions[$position - 1]]);
    }

    /**
     * A proposal made at the given moment, written the way the database had it before.
     *
     * @param string $customer_id Whose.
     * @param string $created When it was made.
     * @return string Its id.
     */
    private function aProposal(string $customer_id, string $created): string
    {
        $row = $this->connection->execute(
            "INSERT INTO customer_proposals (id, customer_id, effective_from, created, modified)
            VALUES (gen_random_uuid(), ?, '2027-01-01', ?, ?) RETURNING id",
            [$customer_id, $created, $created],
        )->fetch('assoc');
        $this->assertIsArray($row);

        return (string)$row['id'];
    }

    /**
     * The number the proposal was given.
     *
     * @param string $id Which proposal.
     * @return int
     */
    private function numberOf(string $id): int
    {
        $row = $this->connection
            ->execute('SELECT number FROM customer_proposals WHERE id = ?', [$id])
            ->fetch('assoc');
        $this->assertIsArray($row);

        return (int)$row['number'];
    }
}
