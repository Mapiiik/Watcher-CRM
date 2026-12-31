<?php
declare(strict_types=1);

namespace Bookkeeping\Service;

use Cake\ORM\Locator\LocatorAwareTrait;

/**
 * Class InvoiceImportProgress
 *
 * How far an import of invoices has got, written to its job in the queue for the page to show.
 */
class InvoiceImportProgress
{
    use LocatorAwareTrait;

    /**
     * How often it is written, in seconds. The page asks less often than that.
     */
    private const WRITTEN_EVERY = 5;

    /**
     * When it was last written, by the monotonic clock in seconds.
     */
    private ?float $writtenAt = null;

    /**
     * @param int $jobId The job doing the import.
     */
    public function __construct(private readonly int $jobId)
    {
    }

    /**
     * Invoices are being loaded and nobody knows how many there will be.
     *
     * @param int $invoices Invoices loaded so far.
     * @return void
     */
    public function loaded(int $invoices): void
    {
        $this->write($invoices, null, __d('bookkeeping', 'Loaded {0} invoices.', [$invoices]));
    }

    /**
     * Invoices are being loaded customer by customer.
     *
     * @param int $customers Customers done so far.
     * @param int $total Customers there are.
     * @return void
     */
    public function loadedCustomers(int $customers, int $total): void
    {
        $this->write($customers, $total, __d(
            'bookkeeping',
            'Loaded the invoices of {0} customers out of {1}.',
            [$customers, $total],
        ));
    }

    /**
     * The loaded invoices are being saved.
     *
     * @param int $invoices Invoices done so far, the skipped ones included.
     * @param int $total Invoices there are.
     * @return void
     */
    public function processed(int $invoices, int $total): void
    {
        $this->write($invoices, $total, __d(
            'bookkeeping',
            'Processed {0} invoices out of {1}.',
            [$invoices, $total],
        ));
    }

    /**
     * Write it to the job, the beginning and the end always.
     *
     * @param int $done How much is done.
     * @param int|null $total Out of how much, null when not known.
     * @param string $text The same in words.
     * @return void
     */
    private function write(int $done, ?int $total, string $text): void
    {
        $now = hrtime(true) / 1e9;

        if (
            $done !== 0
            && $done !== $total
            && $this->writtenAt !== null
            && $now - $this->writtenAt < self::WRITTEN_EVERY
        ) {
            return;
        }

        /** @var \Queue\Model\Table\QueuedJobsTable $jobs */
        $jobs = $this->fetchTable('Queue.QueuedJobs');
        $jobs->updateProgress($this->jobId, $total ? $done / $total : 0, $text);
        $this->writtenAt = $now;
    }
}
