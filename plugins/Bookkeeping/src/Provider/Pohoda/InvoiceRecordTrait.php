<?php
declare(strict_types=1);

namespace Bookkeeping\Provider\Pohoda;

use Bookkeeping\Model\ValueObject\InvoiceDraft;
use Cake\I18n\Date;
use PhpCollective\DecimalObject\Decimal;

/**
 * Trait InvoiceRecordTrait
 *
 * Reads a record of Pohoda's table of invoices into an InvoiceDraft. The columns are the same
 * whether the table comes as a DBF file or as a table export.
 */
trait InvoiceRecordTrait
{
    /**
     * Turn a record of the table of invoices into a draft.
     *
     * @param array<string, mixed> $record Values by the name of the column, in capitals.
     * @return \Bookkeeping\Model\ValueObject\InvoiceDraft
     */
    private function draftFromRecord(array $record): InvoiceDraft
    {
        $draft = new InvoiceDraft();

        // Invoice number
        $draft->number = $record['CISLO'] ?? null;

        // Variable symbol
        $draft->variableSymbol = $record['VARSYM'] ?? null;

        // Customer number
        $draft->customerNumber = $record['VARSYM'] ?? null;

        // Dates
        $draft->creationDate = $this->parseDate($record['DATUM'] ?? null);
        $draft->dueDate = $this->parseDate($record['DATSPLAT'] ?? null);
        $draft->paymentDate = $this->parseDate($record['DATLIKV'] ?? null);

        // Text
        $draft->text = $record['STEXT'] ?? null;

        // Amounts
        $draft->total = Decimal::create(
            (string)($record['KCCELKEM'] ?? 0),
            2,
        );

        $draft->debt = Decimal::create(
            (string)($record['KCLIKV'] ?? 0),
            2,
        );

        return $draft;
    }

    /**
     * Parse date string into Cake Date object.
     *
     * @return \Cake\I18n\Date|null
     */
    private function parseDate(?string $value): ?Date
    {
        if ($value === null || $value === '') {
            return null;
        }

        return new Date($value);
    }
}
