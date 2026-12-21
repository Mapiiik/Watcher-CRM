<?php
declare(strict_types=1);

use Migrations\BaseMigration;

/**
 * Every proposal put to a customer gets a number, its place among the customer's proposals.
 *
 * Two proposals for the same day read the same everywhere, and the operator could not tell which
 * one was the newer. The ones already there are numbered in the order they were made.
 */
class CustomerProposalsAreNumbered extends BaseMigration
{
    /**
     * Up Method.
     *
     * @return void
     */
    public function up(): void
    {
        $this->table('customer_proposals')
            ->addColumn('number', 'integer', ['null' => true, 'default' => null])
            ->update();

        $this->execute(
            'UPDATE customer_proposals SET number = numbered.number
            FROM (
                SELECT id, row_number() OVER (PARTITION BY customer_id ORDER BY created, id) AS number
                FROM customer_proposals
            ) AS numbered
            WHERE numbered.id = customer_proposals.id',
        );

        $this->table('customer_proposals')
            ->changeColumn('number', 'integer', ['null' => false])
            ->addIndex(['customer_id', 'number'], [
                'name' => 'customer_proposals_customer_id_number_key',
                'unique' => true,
            ])
            ->update();
    }

    /**
     * Down Method.
     *
     * @return void
     */
    public function down(): void
    {
        $this->table('customer_proposals')
            ->removeIndexByName('customer_proposals_customer_id_number_key')
            ->removeColumn('number')
            ->update();
    }
}
