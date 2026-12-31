<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Service;

use App\Test\Traits\ConfigureTestTrait;
use Bookkeeping\Command\LoadInvoicesCommand;
use Bookkeeping\Model\Enum\InvoiceImportFormat;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Bookkeeping\Provider\Pohoda\PohodaProvider;
use Bookkeeping\Queue\Task\ImportInvoicesFromFileTask;
use Bookkeeping\Service\InvoiceImportProgress;
use Bookkeeping\Service\InvoiceImportQueue;
use Cake\Cache\Cache;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Http\TestSuite\HttpClientTrait;
use Cake\I18n\DateTime;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\TestCase;
use Cake\Utility\Filesystem;
use Laminas\Diactoros\UploadedFile;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Queue\Command\InfoCommand;
use Queue\Model\Table\QueuedJobsTable;
use Settings\Utility\Settings;

/**
 * Bookkeeping\Service\InvoiceImportQueue Test Case
 */
#[CoversClass(ImportInvoicesFromFileTask::class)]
#[CoversClass(InvoiceImportProgress::class)]
#[CoversClass(InvoiceImportQueue::class)]
class InvoiceImportQueueTest extends TestCase
{
    use ConfigureTestTrait;
    use ConsoleIntegrationTestTrait;
    use EmailTrait;
    use HttpClientTrait;

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.AccountingProfiles',
        'app.Customers',
        'plugin.Bookkeeping.Invoices',
        'plugin.Queue.QueuedJobs',
        'plugin.Queue.QueueProcesses',
        'plugin.QueueScheduler.SchedulerRows',
        'plugin.Settings.Settings',
    ];

    private QueuedJobsTable $jobs;

    private InvoiceImportQueue $queue;

    private string $dataRoot;

    /**
     * setUp method
     *
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        /** @var \Queue\Model\Table\QueuedJobsTable $jobs */
        $jobs = $this->fetchTable('Queue.QueuedJobs');
        $this->jobs = $jobs;
        $this->jobs->deleteAll([]);
        $this->queue = new InvoiceImportQueue();

        $this->dataRoot = TMP . uniqid('import-queue-test-', true);
        mkdir($this->dataRoot . DS . 'invoices', 0777, true);
        $this->withConfigure([
            'Report.errorEmails' => ['nobody@example.com'],
            'Data.root' => $this->dataRoot,
            'Customers.series' => 117000,
        ]);
        Cache::clear('default');
    }

    /**
     * tearDown method
     *
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        (new Filesystem())->deleteDir($this->dataRoot);

        $this->restoreConfigure();
        Cache::clear('default');

        parent::tearDown();
    }

    /**
     * What is put in the queue is what the worker runs, in the mode asked for.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceImportQueue::add()
     */
    public function testTheWorkerRunsWhatWasAsked(): void
    {
        Settings::set(PohodaProvider::SETTINGS_ROOT . '.api.url', 'http://mserver.invalid');
        $this->mockClientPost('http://mserver.invalid/xml', $this->newClientResponse(
            200,
            ['Content-Type: application/xml'],
            '<rsp:responsePack xmlns:rsp="http://www.stormware.cz/schema/version_2/response.xsd" state="ok"/>',
        ));

        $this->queue->add(InvoiceSyncMode::FULL);

        $job = $this->queue->latest();
        $this->assertNotNull($job);
        $this->assertTrue(InvoiceImportQueue::isPending($job));

        $this->exec('queue run');

        $job = $this->queue->latest();
        $this->assertNotNull($job);
        $this->assertNotNull($job->completed, (string)$job->failure_message);
        $this->assertFalse(InvoiceImportQueue::isPending($job));
        $this->assertStringContainsString(InvoiceSyncMode::FULL->label(), (string)$job->output);
        $this->assertStringContainsString('imported 0 invoices', (string)$job->output);
        $this->assertSame('Processed 0 invoices out of 0.', $job->status);
    }

    /**
     * An import that failed is not waited for any more.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceImportQueue::isPending()
     */
    public function testAFailedImportIsNotPending(): void
    {
        Settings::set(PohodaProvider::SETTINGS_ROOT . '.api.url', '');

        $this->queue->add(InvoiceSyncMode::DELTA);
        $this->exec('queue run');

        $job = $this->queue->latest();
        $this->assertNotNull($job);
        $this->assertNull($job->completed);
        $this->assertFalse(InvoiceImportQueue::isPending($job));
    }

    /**
     * An uploaded file.
     *
     * @param string $content What is in it.
     * @return \Laminas\Diactoros\UploadedFile
     */
    private function uploaded(string $content): UploadedFile
    {
        $path = $this->dataRoot . DS . 'uploaded';
        file_put_contents($path, $content);

        return new UploadedFile($path, strlen($content), UPLOAD_ERR_OK, 'export.xml');
    }

    /**
     * The files waiting for their import.
     *
     * @return list<string>
     */
    private function waitingFiles(): array
    {
        return glob(InvoiceImportQueue::directory() . DS . '*') ?: [];
    }

    /**
     * The uploaded file is kept until the worker has imported it.
     *
     * @return void
     * @link \Bookkeeping\Queue\Task\ImportInvoicesFromFileTask::run()
     */
    public function testTheWorkerImportsTheUploadedFile(): void
    {
        $this->queue->addFile($this->uploaded(
            '<rsp:responsePack xmlns:rsp="http://www.stormware.cz/schema/version_2/response.xsd"'
            . ' xmlns:lst="http://www.stormware.cz/schema/version_2/list.xsd"'
            . ' xmlns:inv="http://www.stormware.cz/schema/version_2/invoice.xsd"'
            . ' xmlns:typ="http://www.stormware.cz/schema/version_2/type.xsd">'
            . '<lst:invoice><inv:invoiceHeader>'
            . '<inv:number><typ:numberRequested>2026000123</typ:numberRequested></inv:number>'
            . '<inv:symVar>117001</inv:symVar><inv:date>2026-01-15</inv:date><inv:dateDue>2026-01-29</inv:dateDue>'
            . '<inv:text>Internet access 1/2026</inv:text>'
            . '</inv:invoiceHeader></lst:invoice></rsp:responsePack>',
        ), InvoiceImportFormat::XML);

        $this->assertCount(1, $this->waitingFiles());

        $this->exec('queue run');

        $job = $this->queue->latest();
        $this->assertNotNull($job);
        $this->assertNotNull($job->completed, (string)$job->failure_message);
        $this->assertStringContainsString('export.xml', (string)$job->output);
        $this->assertStringContainsString('imported 1 invoices. Created 1,', (string)$job->output);
        $this->assertSame('Processed 1 invoices out of 1.', $job->status);
        $this->assertTrue($this->fetchTable('Bookkeeping.Invoices')->exists(['number' => '2026000123']));
        $this->assertSame([], $this->waitingFiles());
    }

    /**
     * A file that cannot be read is let go of too, and the page can say why.
     *
     * @return void
     * @link \Bookkeeping\Queue\Task\ImportInvoicesFromFileTask::run()
     */
    public function testAFileThatCannotBeReadIsNotKept(): void
    {
        $this->queue->addFile($this->uploaded('not an XML'), InvoiceImportFormat::XML);

        $this->exec('queue run');

        $job = $this->queue->latest();
        $this->assertNotNull($job);
        $this->assertSame(QueuedJobsTable::STATUS_ABORTED, $job->status);
        $this->assertStringContainsString('An error occurred while importing the file', (string)$job->output);
        $this->assertSame([], $this->waitingFiles());
    }

    /**
     * A file whose worker was killed goes with a later upload, one that may still be waited for stays.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceImportQueue::addFile()
     */
    public function testAFileLeftBehindIsRemoved(): void
    {
        mkdir(InvoiceImportQueue::directory());
        touch(InvoiceImportQueue::directory() . DS . 'left', time() - 2 * 24 * 60 * 60);
        touch(InvoiceImportQueue::directory() . DS . 'waiting', time() - 60 * 60);

        $this->queue->addFile($this->uploaded('any'), InvoiceImportFormat::DBF);

        $this->assertCount(2, $this->waitingFiles());
        $this->assertFileDoesNotExist(InvoiceImportQueue::directory() . DS . 'left');
    }

    /**
     * An import the schedule has put in the queue counts as well, another command does not.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceImportQueue::latest()
     */
    public function testTheImportOfTheScheduleIsFoundToo(): void
    {
        $task = 'QueueScheduler.CommandExecute';
        $this->jobs->createJob($task, ['class' => InfoCommand::class, 'args' => []]);
        $none = $this->queue->latest();
        $this->assertNull($none);

        $scheduled = $this->jobs->createJob($task, ['class' => LoadInvoicesCommand::class, 'args' => []]);
        $this->jobs->createJob($task, ['class' => InfoCommand::class, 'args' => []]);

        $this->assertSame($scheduled->id, $this->queue->latest()?->id);

        $this->jobs->updateAll(['completed' => DateTime::now()], ['id' => $scheduled->id]);
        $this->queue->add(InvoiceSyncMode::DELTA);

        $this->assertGreaterThan($scheduled->id, $this->queue->latest()?->id);
    }

    /**
     * The import that runs goes before the ones waiting for it, unless its worker was killed and
     * another one has run since.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceImportQueue::latest()
     */
    public function testTheRunningImportGoesBeforeTheWaitingOnes(): void
    {
        $task = 'QueueScheduler.CommandExecute';
        $data = ['class' => LoadInvoicesCommand::class, 'args' => []];
        $first = $this->jobs->createJob($task, $data);
        $second = $this->jobs->createJob($task, $data);
        $waiting = $this->jobs->createJob($task, $data);

        $this->assertNull($this->queue->progress());

        $this->jobs->updateAll(['fetched' => DateTime::now()->subHours(1)], ['id' => $first->id]);
        $this->assertSame($first->id, $this->queue->latest()?->id);

        $this->jobs->updateAll(
            ['fetched' => DateTime::now()->subMinutes(5), 'completed' => DateTime::now()],
            ['id' => $second->id],
        );
        $this->assertSame($waiting->id, $this->queue->latest()->id);
        $this->assertNull($this->queue->progress());
    }

    /**
     * The beginning and the end of each part are always written, what is between only now and then.
     *
     * @return void
     * @link \Bookkeeping\Service\InvoiceImportProgress
     */
    public function testHowFarTheRunningImportHasGot(): void
    {
        $this->queue->add(InvoiceSyncMode::FULL);
        $this->jobs->updateAll(['fetched' => DateTime::now()], ['completed IS' => null]);

        $progress = $this->queue->progress();
        $this->assertNotNull($progress);

        $progress->loaded(10);
        $this->assertProgress('Loaded 10 invoices.', 0);

        $progress->processed(0, 40);
        $this->assertProgress('Processed 0 invoices out of 40.', 0);

        $progress->processed(10, 40);
        $this->assertProgress('Processed 0 invoices out of 40.', 0);

        $progress->processed(40, 40);
        $this->assertProgress('Processed 40 invoices out of 40.', 1);

        $this->queue->progress()?->loadedCustomers(10, 40);
        $this->assertProgress('Loaded the invoices of 10 customers out of 40.', 0.25);
    }

    /**
     * What the job says about how far it has got.
     *
     * @param string $status In words.
     * @param float $progress As a part of the whole.
     * @return void
     */
    private function assertProgress(string $status, float $progress): void
    {
        $job = $this->queue->latest();
        $this->assertNotNull($job);
        $this->assertSame($status, $job->status);
        $this->assertSame($progress, $job->progress);
    }
}
