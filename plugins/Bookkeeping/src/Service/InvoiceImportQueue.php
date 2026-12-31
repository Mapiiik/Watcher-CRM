<?php
declare(strict_types=1);

namespace Bookkeeping\Service;

use Bookkeeping\Command\LoadInvoicesCommand;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Cake\ORM\Locator\LocatorAwareTrait;
use Queue\Model\Entity\QueuedJob;
use Queue\Model\Table\QueuedJobsTable;

/**
 * Class InvoiceImportQueue
 *
 * The imports of invoices from the accounting system in the queue. One asked for on a page goes
 * there too: it may take longer than a page can wait, and the queue keeps it from running at once
 * with a scheduled one.
 */
class InvoiceImportQueue
{
    use LocatorAwareTrait;

    /**
     * The task the schedule runs its commands by.
     */
    private const TASK = 'QueueScheduler.CommandExecute';

    /**
     * What the jobs asked for on a page are known by.
     */
    private const REFERENCE = 'load_invoices';

    /**
     * Somebody is waiting for it, so it goes before the scheduled jobs.
     */
    private const PRIORITY = 1;

    /**
     * Put an import in the queue.
     *
     * @param \Bookkeeping\Model\Enum\InvoiceSyncMode $mode Synchronization mode
     * @return void
     */
    public function add(InvoiceSyncMode $mode): void
    {
        $this->queuedJobs()->createJob(
            self::TASK,
            ['class' => LoadInvoicesCommand::class, 'args' => ['--mode', $mode->value]],
            ['reference' => self::REFERENCE, 'unique' => true, 'priority' => self::PRIORITY],
        );
    }

    /**
     * The newest import in the queue, whether somebody asked for it or the schedule did.
     *
     * @return \Queue\Model\Entity\QueuedJob|null
     */
    public function latest(): ?QueuedJob
    {
        /** @var \Queue\Model\Entity\QueuedJob|null */
        return $this->queuedJobs()
            ->find()
            ->where(['job_task' => self::TASK])
            ->where(['data LIKE' => '%LoadInvoicesCommand%'], ['data' => 'string'])
            ->orderBy(['id' => 'DESC'])
            ->first();
    }

    /**
     * Whether the import still waits or runs.
     *
     * @param \Queue\Model\Entity\QueuedJob $job Job.
     * @return bool
     */
    public static function isPending(QueuedJob $job): bool
    {
        return $job->completed === null && $job->status !== QueuedJobsTable::STATUS_ABORTED;
    }

    /**
     * @return \Queue\Model\Table\QueuedJobsTable
     */
    private function queuedJobs(): QueuedJobsTable
    {
        /** @var \Queue\Model\Table\QueuedJobsTable */
        return $this->fetchTable('Queue.QueuedJobs');
    }
}
