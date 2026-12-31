<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Controller;

use App\Test\Traits\ConfigureTestTrait;
use App\Test\Traits\ControllerTestTrait;
use Bookkeeping\Controller\InvoicesController;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Bookkeeping\Service\InvoiceImportQueue;
use Cake\I18n\Date;
use Cake\TestSuite\IntegrationTestTrait;
use Cake\TestSuite\TestCase;
use Cake\Utility\Filesystem;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Laminas\Diactoros\UploadedFile;
use Override;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Queue\Model\Table\QueuedJobsTable;

/**
 * Bookkeeping\Controller\InvoicesController Test Case
 *
 * Smoke tests: every action is requested once and has to answer. They are deliberately shallow -
 * their job is to notice an action that stopped answering at all, which is how the query building
 * bugs in this application have shown up.
 */
#[UsesClass(InvoicesController::class)]
class InvoicesControllerTest extends TestCase
{
    use ConfigureTestTrait;
    use ControllerTestTrait;
    use IntegrationTestTrait;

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
    ];

    /**
     * setUp method
     *
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->fetchTable('Queue.QueuedJobs')->deleteAll([]);
    }

    /**
     * tearDown method
     *
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        $this->restoreConfigure();

        parent::tearDown();
    }

    /**
     * The listing renders.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::index()
     */
    public function testIndex(): void
    {
        $this->login();
        $this->get('/bookkeeping/invoices');

        $this->assertResponseOk();
    }

    /**
     * An invoice due today is not overdue yet, the same as for the debtors the blocking goes by.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::index()
     */
    public function testAnInvoiceDueTodayIsNotOverdue(): void
    {
        $this->getTableLocator()->get('Bookkeeping.Invoices')->updateAll(
            ['due_date' => Date::today()->toDateString()],
            ['1 = 1'],
        );

        $this->login();
        $this->get('/bookkeeping/invoices');

        $this->assertResponseOk();
        $this->assertEquals(0, $this->viewVariable('total_overdue_debt'));
    }

    /**
     * The listing renders with the search filled in, which builds a different query than the plain
     * listing does and is therefore worth requesting on its own.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::index()
     */
    public function testIndexWithSearch(): void
    {
        $this->login();
        $this->get('/bookkeeping/invoices?search=Lorem');

        $this->assertResponseOk();
    }

    /**
     * The detail of a record renders.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::view()
     */
    public function testView(): void
    {
        $this->login();
        $this->get('/bookkeeping/invoices/view/' . $this->firstId('Bookkeeping.Invoices'));

        $this->assertResponseOk();
    }

    /**
     * The form for a new record renders.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::add()
     */
    public function testAdd(): void
    {
        $this->login();
        $this->get('/bookkeeping/invoices/add');

        $this->assertResponseOk();
    }

    /**
     * A number written by hand that the year already holds comes back beside its field.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::add()
     */
    public function testANumberTheYearHoldsIsToldBesideItsField(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();

        $this->post('/bookkeeping/invoices/add', [
            'customer_id' => '403bab0e-52cd-4a8e-83f8-43c2457d0481',
            'number' => '123/TEST/2026',
            'creation_date' => '2021-03-01',
            'due_date' => '2021-03-15',
            'total' => 100,
            'debt' => 100,
        ]);

        $this->assertResponseOk();
        $this->assertResponseContains('An invoice of the same year already has this number.');
    }

    /**
     * The form of an existing record renders.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::edit()
     */
    public function testEdit(): void
    {
        $this->login();
        $this->get('/bookkeeping/invoices/edit/' . $this->firstId('Bookkeeping.Invoices'));

        $this->assertResponseOk();
    }

    /**
     * The delete action runs and redirects. Whether the record really goes depends on what else
     * still references it, which is the application rules' business rather than this test's.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::delete()
     */
    public function testDelete(): void
    {
        $this->login();
        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/bookkeeping/invoices/delete/' . $this->firstId('Bookkeeping.Invoices'));

        $this->assertRedirect();
    }

    /**
     * Without access to the accounting system there is only the import from a file.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::import()
     */
    public function testImportOffersOnlyAFileWhereNothingElseIsConfigured(): void
    {
        $this->withConfigure(['Bookkeeping.pohoda.username' => '']);

        $this->login();
        $this->get('/bookkeeping/invoices/import');

        $this->assertResponseOk();
        $this->assertResponseContains('Import from File');
        $this->assertResponseNotContains('Import from Accounting System');

        $this->enableCsrfToken();
        $this->enableSecurityToken();
        $this->post('/bookkeeping/invoices/import', ['mode' => 'full', 'format' => 'xml']);

        $this->assertFlashMessage('No file was uploaded.');
        $this->assertSame(0, $this->fetchTable('Queue.QueuedJobs')->find()->count());
    }

    /**
     * An import asked for goes in the queue, and only once until it is through. It is asked for with
     * what the browser would send from the page, as a test that posts by itself gets past the form
     * protection whatever the page holds.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::import()
     */
    public function testImportIsQueuedOnce(): void
    {
        $this->withConfigure(['Bookkeeping.pohoda.username' => 'watcher']);

        $this->login('bookkeeper');
        $this->get('/bookkeeping/invoices/import');

        $document = new DOMDocument();
        $document->loadHTML((string)$this->_response?->getBody(), LIBXML_NOERROR);
        $sent = 'mode=full';
        foreach ((new DOMXPath($document))->query('//form[.//button[@name="mode"]]//input') ?: [] as $input) {
            if ($input instanceof DOMElement && $input->getAttribute('name') !== '_csrfToken') {
                $sent .= '&' . rawurlencode($input->getAttribute('name'))
                    . '=' . rawurlencode($input->getAttribute('value'));
            }
        }
        parse_str($sent, $data);

        $this->enableCsrfToken();
        $this->post('/bookkeeping/invoices/import', $data);

        $this->assertRedirect(['plugin' => 'Bookkeeping', 'controller' => 'Invoices', 'action' => 'import']);

        $this->enableSecurityToken();
        $this->post('/bookkeeping/invoices/import', ['mode' => 'delta']);

        $this->assertRedirect(['plugin' => 'Bookkeeping', 'controller' => 'Invoices', 'action' => 'import']);
        $this->assertFlashMessage('The invoices are already being imported.');

        /** @var array<\Queue\Model\Entity\QueuedJob> $jobs */
        $jobs = $this->fetchTable('Queue.QueuedJobs')->find()->all()->toList();
        $this->assertCount(1, $jobs);
        $this->assertSame(['--mode', 'full'], $jobs[0]->data['args'] ?? null);
    }

    /**
     * An uploaded file goes in the queue as well, under the name it came with.
     *
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::import()
     */
    public function testImportFromAFileIsQueued(): void
    {
        $dataRoot = TMP . uniqid('import-test-', true);
        mkdir($dataRoot);
        file_put_contents($dataRoot . DS . 'uploaded', 'any');
        $this->withConfigure(['Data.root' => $dataRoot]);

        try {
            $this->login('bookkeeper');
            $this->enableCsrfToken();
            $this->enableSecurityToken();
            $this->post('/bookkeeping/invoices/import', [
                'file' => new UploadedFile($dataRoot . DS . 'uploaded', 3, UPLOAD_ERR_OK, 'export.dbf'),
                'format' => 'dbf',
            ]);

            $this->assertRedirect(['plugin' => 'Bookkeeping', 'controller' => 'Invoices', 'action' => 'import']);
            $this->assertFlashMessage('The import has been queued.');

            $job = (new InvoiceImportQueue())->latest();
            $this->assertNotNull($job);
            $this->assertSame('export.dbf', $job->data['name'] ?? null);
            $this->assertSame('dbf', $job->data['format'] ?? null);
            $this->assertFileExists(InvoiceImportQueue::directory() . DS . ($job->data['file'] ?? ''));
        } finally {
            (new Filesystem())->deleteDir($dataRoot);
        }
    }

    /**
     * The page says how the last import stands, and asks again only while there is something to
     * wait for.
     *
     * @param array<string, mixed> $state What the queue has written of the import.
     * @param string $says What the page says.
     * @param bool $isPending Whether it is waited for.
     * @return void
     * @link \Bookkeeping\Controller\InvoicesController::import()
     */
    #[DataProvider('statesOfAnImport')]
    public function testImportSaysHowTheLastOneStands(array $state, string $says, bool $isPending): void
    {
        $this->withConfigure(['Bookkeeping.pohoda.username' => 'watcher']);
        (new InvoiceImportQueue())->add(InvoiceSyncMode::DELTA);
        $this->fetchTable('Queue.QueuedJobs')->updateAll($state, []);

        $this->login();
        $this->get('/bookkeeping/invoices/import');

        $this->assertResponseOk();
        $this->assertResponseContains('Import from Accounting System');
        $this->assertResponseContains($says);

        if ($isPending) {
            $this->assertResponseContains('http-equiv="refresh"');
        } else {
            $this->assertResponseNotContains('http-equiv="refresh"');
            $this->assertResponseContains('What it &lt;said&gt;');
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string, bool}>
     */
    public static function statesOfAnImport(): array
    {
        $at = '2026-12-31 10:00:00';
        $output = 'What it <said>';

        return [
            'waiting' => [['fetched' => null], 'An import has been waiting to start since', true],
            'running' => [['fetched' => $at], 'An import has been running since', true],
            'running and saying how far it has got' => [
                ['fetched' => $at, 'status' => 'Processed 10 invoices out of 40.', 'progress' => 0.25],
                '<p>Processed 10 invoices out of 40.</p>',
                true,
            ],
            'finished' => [
                ['fetched' => $at, 'completed' => $at, 'output' => $output],
                'The import finished at',
                false,
            ],
            'failed' => [
                ['fetched' => $at, 'status' => QueuedJobsTable::STATUS_ABORTED, 'output' => $output],
                'has failed.',
                false,
            ],
        ];
    }
}
