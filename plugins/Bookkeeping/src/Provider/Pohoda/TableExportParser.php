<?php
declare(strict_types=1);

namespace Bookkeeping\Provider\Pohoda;

use SimpleXMLElement;

/**
 * Class TableExportParser
 *
 * Responsible for parsing table exports of invoices returned by Pohoda mServer.
 * Converts the records into InvoiceDraft objects.
 *
 * This parser performs no validation or persistence logic.
 */
class TableExportParser
{
    use InvoiceRecordTrait;

    /**
     * The columns of the table of invoices a draft is made from.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'ID',
        'Cislo',
        'VarSym',
        'Datum',
        'DatSplat',
        'DatLikv',
        'SText',
        'KcCelkem',
        'KcLikv',
    ];

    /**
     * Parse invoices from a table export.
     *
     * Each record comes as a `tableExport` element of its own, with the columns right in it.
     *
     * @param \SimpleXMLElement $xml XML response from Pohoda.
     * @return list<\Bookkeeping\Model\ValueObject\InvoiceDraft>
     */
    public function parse(SimpleXMLElement $xml): array
    {
        $drafts = [];

        foreach ($xml->xpath('//*[local-name() = "tableExport"]') ?: [] as $export) {
            $record = [];
            foreach ($export->xpath('./*') ?: [] as $column) {
                $value = trim((string)$column);
                // An empty column is one not filled in
                if ($value !== '') {
                    $record[strtoupper($column->getName())] = $value;
                }
            }

            $draft = $this->draftFromRecord($record);
            $draft->accountingIdentifier = $record['ID'] ?? null;
            $draft->metadata['source'] = 'pohoda-table-export';

            $drafts[] = $draft;
        }

        return $drafts;
    }
}
