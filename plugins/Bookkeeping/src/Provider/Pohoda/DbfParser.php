<?php
declare(strict_types=1);

namespace Bookkeeping\Provider\Pohoda;

use RuntimeException;

/**
 * Class DbfParser
 *
 * Responsible for parsing DBF invoice files exported from Pohoda.
 * Converts DBF records into InvoiceDraft objects.
 *
 * This parser performs no validation or persistence logic.
 * It only reads, normalizes and maps DBF data into a domain-neutral structure.
 */
final class DbfParser
{
    use InvoiceRecordTrait;

    /**
     * Parse invoices from DBF file.
     *
     * @param string $filePath Path to uploaded DBF file.
     * @return list<\Bookkeeping\Model\ValueObject\InvoiceDraft>
     */
    public function parseFile(string $filePath): array
    {
        $drafts = [];

        $dbase = dbase_open($filePath, 0);
        if ($dbase === false) {
            throw new RuntimeException(__d('bookkeeping', 'Unable to open DBF file.'));
        }

        $recordCount = dbase_numrecords($dbase);

        // The file is let go of however the reading ends.
        try {
            for ($recordNumber = 1; $recordNumber <= $recordCount; $recordNumber++) {
                $record = dbase_get_record_with_names($dbase, $recordNumber);
                if ($record === false) {
                    throw new RuntimeException(
                        __d('bookkeeping', 'Unable to read record {0} of the DBF file.', $recordNumber),
                    );
                }

                $record = $this->normalizeRecord($record);

                $draft = $this->draftFromRecord($record);

                // Optional metadata
                $draft->metadata['source'] = 'pohoda-dbf';
                $draft->metadata['record'] = $recordNumber;

                $drafts[] = $draft;
            }
        } finally {
            /** @psalm-suppress UnusedFunctionCall */
            dbase_close($dbase);
        }

        return $drafts;
    }

    /**
     * Normalize DBF record values.
     *
     * Converts encoding to UTF-8 and trims string values.
     *
     * @param array<string, mixed> $record
     * @return array<string, mixed>
     */
    private function normalizeRecord(array $record): array
    {
        foreach ($record as $key => $value) {
            if (is_string($value)) {
                $utf8Value = iconv('CP852', 'UTF-8', $value);

                $record[$key] = trim(
                    $utf8Value !== false ? $utf8Value : $value,
                );
            }
        }

        return $record;
    }
}
