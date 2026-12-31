<?php
declare(strict_types=1);

namespace Bookkeeping\Service;

use Bookkeeping\Command\LoadInvoicesCommand;
use Bookkeeping\Model\Enum\InvoiceImportFormat;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Cake\Core\Configure;
use Cake\ORM\Locator\LocatorAwareTrait;
use Cake\ORM\Query\SelectQuery;
use Cake\Utility\Text;
use Psr\Http\Message\UploadedFileInterface;
use Queue\Model\Entity\QueuedJob;
use Queue\Model\Table\QueuedJobsTable;
use RuntimeException;

/**
 * Class InvoiceImportQueue
 *
 * The imports of invoices in the queue, from the accounting system or from a file. One asked for on
 * a page goes there too: it may take longer than a page can wait, and the queue keeps it from
 * running at once with a scheduled one.
 */
class InvoiceImportQueue
{
    use LocatorAwareTrait;

    /**
     * The task the schedule runs its commands by.
     */
    private const TASK = 'QueueScheduler.CommandExecute';

    /**
     * The task that imports an uploaded file.
     *
     * @see \Bookkeeping\Queue\Task\ImportInvoicesFromFileTask
     */
    private const FILE_TASK = 'Bookkeeping.ImportInvoicesFromFile';

    /**
     * What the jobs asked for on a page are known by.
     */
    private const REFERENCE = 'load_invoices';

    /**
     * Somebody is waiting for it, so it goes before the scheduled jobs.
     */
    private const PRIORITY = 1;

    /**
     * The import removes its file, unless the worker was killed. After this many seconds nothing
     * waits for the file any more.
     */
    private const FILE_KEPT_FOR = 24 * 60 * 60;

    /**
     * Where the uploaded files wait. The queue may run in a container of its own, which shares the
     * data with the web server but not the temporary files.
     *
     * @return string
     */
    public static function directory(): string
    {
        return Configure::read('Data.root') . DS . 'invoices' . DS . 'import';
    }

    /**
     * Put an import from the accounting system in the queue.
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
     * Keep the uploaded file and put its import in the queue.
     *
     * @param \Psr\Http\Message\UploadedFileInterface $file Uploaded file.
     * @param \Bookkeeping\Model\Enum\InvoiceImportFormat $format Import format.
     * @return void
     */
    public function addFile(UploadedFileInterface $file, InvoiceImportFormat $format): void
    {
        $directory = self::directory();

        if (!is_dir($directory) && !mkdir($directory, 0770, true) && !is_dir($directory)) {
            throw new RuntimeException('The directory for the uploaded invoices could not be created.');
        }

        foreach (glob($directory . DS . '*') ?: [] as $left) {
            if (is_file($left) && filemtime($left) < time() - self::FILE_KEPT_FOR) {
                unlink($left);
            }
        }

        $stored = Text::uuid();
        $file->moveTo($directory . DS . $stored);

        $this->queuedJobs()->createJob(
            self::FILE_TASK,
            ['file' => $stored, 'name' => (string)$file->getClientFilename(), 'format' => $format->value],
            ['reference' => self::REFERENCE, 'unique' => true, 'priority' => self::PRIORITY],
        );
    }

    /**
     * The import that runs, or the newest one in the queue, whether somebody asked for it or the
     * schedule did.
     *
     * @return \Queue\Model\Entity\QueuedJob|null
     */
    public function latest(): ?QueuedJob
    {
        return $this->running() ?? $this->imports()->orderBy(['id' => 'DESC'])->first();
    }

    /**
     * Where the import that runs says how far it has got.
     *
     * A command does not know the job it was started by.
     *
     * @return \Bookkeeping\Service\InvoiceImportProgress|null Null when none runs from the queue.
     */
    public function progress(): ?InvoiceImportProgress
    {
        $job = $this->running();

        return $job !== null ? new InvoiceImportProgress($job->id) : null;
    }

    /**
     * The import that runs.
     *
     * They run one at a time, so it can only be the one started last. An older one that looks
     * unfinished had its worker killed.
     *
     * @return \Queue\Model\Entity\QueuedJob|null
     */
    private function running(): ?QueuedJob
    {
        $job = $this->imports()
            ->where(['fetched IS NOT' => null])
            ->orderBy(['fetched' => 'DESC', 'id' => 'DESC'])
            ->first();

        return $job !== null && self::isPending($job) ? $job : null;
    }

    /**
     * The imports in the queue.
     *
     * @return \Cake\ORM\Query\SelectQuery<\Queue\Model\Entity\QueuedJob>
     */
    private function imports(): SelectQuery
    {
        /** @var \Cake\ORM\Query\SelectQuery<\Queue\Model\Entity\QueuedJob> */
        return $this->queuedJobs()
            ->find()
            ->where([
                'OR' => [
                    ['job_task' => self::FILE_TASK],
                    ['job_task' => self::TASK, 'data LIKE' => '%LoadInvoicesCommand%'],
                ],
            ], ['data' => 'string']);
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
