<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Service;

use App\Test\Traits\ConfigureTestTrait;
use Bookkeeping\Command\LoadInvoicesCommand;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Bookkeeping\Provider\Pohoda\PohodaProvider;
use Bookkeeping\Service\InvoiceImportQueue;
use Cake\Cache\Cache;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Http\TestSuite\HttpClientTrait;
use Cake\I18n\DateTime;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\TestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use Queue\Command\InfoCommand;
use Queue\Model\Table\QueuedJobsTable;
use Settings\Utility\Settings;

/**
 * Bookkeeping\Service\InvoiceImportQueue Test Case
 */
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
        if (is_file($this->dataRoot . DS . 'invoices' . DS . 'last_sync.txt')) {
            unlink($this->dataRoot . DS . 'invoices' . DS . 'last_sync.txt');
        }
        rmdir($this->dataRoot . DS . 'invoices');
        rmdir($this->dataRoot);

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
}
