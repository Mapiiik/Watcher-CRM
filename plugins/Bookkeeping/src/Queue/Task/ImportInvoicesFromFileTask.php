<?php
declare(strict_types=1);

namespace Bookkeeping\Queue\Task;

use Bookkeeping\Model\Enum\InvoiceImportFormat;
use Bookkeeping\Service\BookkeepingService;
use Bookkeeping\Service\InvoiceImportProgress;
use Bookkeeping\Service\InvoiceImportQueue;
use Override;
use Queue\Queue\Task;
use Throwable;

/**
 * Imports the invoices from an uploaded file, which is gone once the import is through.
 *
 * @see \Bookkeeping\Service\InvoiceImportQueue::addFile()
 */
class ImportInvoicesFromFileTask extends Task
{
    /**
     * @param array<string, mixed> $data `file` as it is stored, `name` it was uploaded under and `format`.
     * @param int $jobId Job id.
     * @return void
     * @throws \Throwable When the file cannot be imported.
     */
    #[Override]
    public function run(array $data, int $jobId): void
    {
        $file = InvoiceImportQueue::directory() . DS . basename((string)$data['file']);

        $this->io->out(__d('bookkeeping', 'Importing invoices from file: {0}', [(string)$data['name']]));

        try {
            $result = (new BookkeepingService())->importInvoices(
                $file,
                InvoiceImportFormat::from((string)$data['format']),
                new InvoiceImportProgress($jobId),
            );
        } catch (Throwable $e) {
            // the page shows the output, not the failure message
            $this->io->error(__d(
                'bookkeeping',
                'An error occurred while importing the file: {0}',
                [$e->getMessage()],
            ));

            throw $e;
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }

        $this->io->out(__d(
            'bookkeeping',
            'Successfully imported {0} invoices. Created {1}, modified {2}, skipped {3}.',
            [
                $result['imported'],
                $result['created'],
                $result['modified'],
                $result['skipped'],
            ],
        ));
    }
}
