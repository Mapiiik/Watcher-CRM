<?php
declare(strict_types=1);

namespace Bookkeeping\Service;

use Bookkeeping\Model\Table\InvoicesTable;
use Cake\Core\Configure;
use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Class InvoiceMapper
 *
 * Maps InvoiceDraft objects into CRM invoice entities.
 * Handles customer lookup, VS mapping and persistence.
 */
class InvoiceMapperService
{
    use LocatorAwareTrait;

    /**
     * Map invoice drafts into CRM entities and save them.
     *
     * @param list<\Bookkeeping\Model\ValueObject\InvoiceDraft> $drafts Parsed invoice drafts.
     * @param \Bookkeeping\Service\InvoiceImportProgress|null $progress Where to say how far it has got.
     * @return array{imported:int, created:int, modified:int, skipped:int, skipped_numbers:list<string>}
     *   Import results.
     */
    public function mapAndSave(array $drafts, ?InvoiceImportProgress $progress = null): array
    {
        $invoicesTable = $this->fetchTable(InvoicesTable::class);

        // Load customer IDs indexed by VS offset
        /** @var array<int, string> $customerIds */
        $customerIds = $invoicesTable->Customers
            ->find('list', keyField: 'nid', valueField: 'id')
            ->toArray();

        $imported = 0;
        $created = 0;
        $modified = 0;
        $skippedNumbers = [];

        foreach ($drafts as $draft) {
            $progress?->processed($imported, count($drafts));
            $imported++;

            // Structural validation (handled by draft itself)
            if (!$draft->isValid()) {
                // Skip invalid rows
                $skippedNumbers[] = (string)$draft->number;
                continue;
            }

            // Validate customer number range
            $customerNumber = (int)$draft->customerNumber;
            $series = (int)Configure::read('Customers.series');

            if (!($series < $customerNumber && $customerNumber < $series + 50000)) {
                // Skip invoices outside customer variable symbol range
                $skippedNumbers[] = $draft->number;
                continue;
            }

            // Find or create invoice
            /** @var \Bookkeeping\Model\Entity\Invoice $invoice */
            $invoice =
                $invoicesTable->find()
                    ->where([
                        'number' => $draft->number,
                        'creation_year' => $draft->creationDate->year,
                    ])
                    ->first()
                ?? $invoicesTable->newEntity(['number' => $draft->number]);

            // Map fields
            $invoice->customer_id = $customerIds[$customerNumber - $series] ?? null;
            $invoice->variable_symbol = $draft->variableSymbol;
            $invoice->creation_date = $draft->creationDate;
            $invoice->due_date = $draft->dueDate;
            $invoice->text = $draft->text;
            $invoice->total = $draft->total;
            $invoice->debt = $draft->debt;
            $invoice->payment_date = $draft->paymentDate;
            $invoice->accounting_identifier = $draft->accountingIdentifier;

            // Count stats
            if ($invoice->isNew()) {
                $created++;
            } else {
                $modified++;
            }

            // Save
            if ($draft->accountingIdentifier !== null && $invoice->isDirty('accounting_identifier')) {
                $this->releaseIdentifier($invoicesTable, $draft->accountingIdentifier);
            }
            $invoicesTable->saveOrFail($invoice);
        }

        $progress?->processed($imported, count($drafts));

        return [
            'imported' => $imported,
            'created' => $created,
            'modified' => $modified,
            'skipped' => $imported - $created - $modified,
            'skipped_numbers' => $skippedNumbers,
        ];
    }

    /**
     * Take the identifier from the invoice holding it so far, as only one may have it.
     *
     * An invoice renumbered in the accounting system comes under the identifier it had before. The
     * CRM keeps it under the old number too, and that one would otherwise stop every run.
     *
     * @param \Bookkeeping\Model\Table\InvoicesTable $invoicesTable Invoices table.
     * @param string $identifier Identifier in the accounting system.
     * @return void
     */
    private function releaseIdentifier(InvoicesTable $invoicesTable, string $identifier): void
    {
        /** @var \Bookkeeping\Model\Entity\Invoice|null $holder */
        $holder = $invoicesTable->find()
            ->where(['accounting_identifier' => $identifier])
            ->first();

        if ($holder !== null) {
            $holder->accounting_identifier = null;
            $invoicesTable->saveOrFail($holder);
        }
    }

    /**
     * The numbers of the unpaid invoices in the CRM that are not among the given ones.
     *
     * Only the unpaid ones, as the accounting system may not carry a paid one into its next year.
     *
     * @param list<\Bookkeeping\Model\ValueObject\InvoiceDraft> $drafts All invoices of the accounting system.
     * @return list<string>
     */
    public function unpaidNumbersNotAmong(array $drafts): array
    {
        $known = [];
        foreach ($drafts as $draft) {
            $known[$draft->number . '/' . $draft->creationDate?->year] = true;
        }

        $unpaid = $this->fetchTable(InvoicesTable::class)
            ->unhydratedFind()
            ->select(['number', 'creation_year'])
            ->where(['debt !=' => 0])
            ->orderBy(['creation_date' => 'ASC', 'number' => 'ASC']);

        $missing = [];
        foreach ($unpaid as $invoice) {
            if (!isset($known[$invoice['number'] . '/' . $invoice['creation_year']])) {
                $missing[] = (string)$invoice['number'];
            }
        }

        return $missing;
    }
}
