<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Provider\Eurofaktura;

use App\Model\Entity\Customer;
use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Bookkeeping\Model\ValueObject\InvoiceDraft;
use Bookkeeping\Provider\Eurofaktura\EurofakturaProvider;
use Bookkeeping\Service\InvoiceImportProgress;
use Cake\Http\Client\Request;
use Cake\Http\TestSuite\HttpClientTrait;
use Cake\I18n\DateTime;
use Cake\TestSuite\LogTestTrait;
use Cake\TestSuite\TestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Bookkeeping\Provider\Eurofaktura\EurofakturaProvider Test Case
 *
 * A listing of what has changed gives only so many invoices and does not say that there are more.
 * All invoices are listed customer by customer.
 */
#[CoversClass(EurofakturaProvider::class)]
class EurofakturaProviderSyncTest extends TestCase
{
    use HttpClientTrait;
    use LogTestTrait;

    private const URL = 'https://e-racuni.com/H7i/API';

    /**
     * Fixtures
     *
     * @var list<string>
     */
    protected array $fixtures = [
        'app.Users',
        'app.AccountingProfiles',
        'app.Customers',
        'plugin.Queue.QueuedJobs',
    ];

    /**
     * What was asked for, in order.
     *
     * @var list<array<string, string>>
     */
    private array $asked = [];

    /**
     * setUp method
     *
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        DateTime::setTestNow(new DateTime('2026-12-31 04:00:00'));
    }

    /**
     * tearDown method
     *
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        DateTime::setTestNow();

        parent::tearDown();
    }

    /**
     * Let the API answer the next request with the given invoices.
     *
     * @param string ...$numbers Numbers of the invoices.
     * @return void
     */
    private function lists(string ...$numbers): void
    {
        $this->mockClientPost(
            self::URL,
            $this->newClientResponse(
                200,
                ['Content-Type: application/json'],
                (string)json_encode(['response' => [
                    'status' => 'ok',
                    'result' => array_map(
                        static fn(string $number): array => ['number' => $number, 'reference' => '117001'],
                        $numbers,
                    ),
                ]]),
            ),
            ['match' => function (Request $request): bool {
                $this->asked[] = json_decode((string)$request->getBody(), true)['parameters'];

                return true;
            }],
        );
    }

    /**
     * Synchronize what has changed, where a listing gives two invoices at most.
     *
     * @param string $lastChanges When it was last done.
     * @return list<string|null> Numbers of the invoices.
     */
    private function sync(string $lastChanges): array
    {
        return array_map(
            static fn(InvoiceDraft $draft): ?string => $draft->number,
            (new EurofakturaProvider(2, 0))->syncInvoices(InvoiceSyncMode::DELTA, new DateTime($lastChanges)),
        );
    }

    /**
     * What was issued and what was paid takes one listing each, as long as they are not full.
     *
     * @return void
     * @link \Bookkeeping\Provider\Eurofaktura\EurofakturaProvider::syncInvoices()
     */
    public function testAListingThatIsNotFullIsAll(): void
    {
        $this->lists('1');
        $this->lists('2');

        $this->assertSame(['1', '2'], $this->sync('2026-12-31 03:40:03'));
        $this->assertSame([
            ['issuedTimestampFrom' => '2026-12-31T03:40:02'],
            ['dateOfFullPaymentFrom' => '2026-12-31'],
        ], $this->asked);
    }

    /**
     * A full listing may have left some out, so its period is asked for by halves. They follow each
     * other to the second.
     *
     * @return void
     * @link \Bookkeeping\Provider\Eurofaktura\EurofakturaProvider::syncInvoices()
     */
    public function testAFullListingIsAskedForByHalves(): void
    {
        $this->lists('1', '2');
        $this->lists('1');
        $this->lists('2', '3');
        $this->lists('2');
        $this->lists('3');
        $this->lists();

        $this->assertSame(['1', '2', '3'], $this->sync('2026-12-31 03:00:01'));
        $this->assertSame([
            ['issuedTimestampFrom' => '2026-12-31T03:00:00'],
            ['issuedTimestampFrom' => '2026-12-31T03:00:00', 'issuedTimestampTo' => '2026-12-31T03:30:00'],
            ['issuedTimestampFrom' => '2026-12-31T03:30:01'],
            ['issuedTimestampFrom' => '2026-12-31T03:30:01', 'issuedTimestampTo' => '2026-12-31T03:45:00'],
            ['issuedTimestampFrom' => '2026-12-31T03:45:01'],
            ['dateOfFullPaymentFrom' => '2026-12-31'],
        ], $this->asked);
    }

    /**
     * The payments go by days. A single day has no halves, so what it leaves out is at least said.
     *
     * @return void
     * @link \Bookkeeping\Provider\Eurofaktura\EurofakturaProvider::syncInvoices()
     */
    public function testADayFullOfPaymentsIsSaid(): void
    {
        $this->setupLog(['error' => ['levels' => ['warning']]]);

        $this->lists();
        $this->lists('1', '2');
        $this->lists('1');
        $this->lists('2', '3');

        $this->assertSame(['1', '2', '3'], $this->sync('2026-12-30 22:05:03'));
        $this->assertSame([
            ['issuedTimestampFrom' => '2026-12-30T22:05:02'],
            ['dateOfFullPaymentFrom' => '2026-12-30'],
            ['dateOfFullPaymentFrom' => '2026-12-30', 'dateOfFullPaymentTo' => '2026-12-30'],
            ['dateOfFullPaymentFrom' => '2026-12-31'],
        ], $this->asked);
        $this->assertLogMessageContains('warning', 'dateOfFullPayment 2026-12-31');
    }

    /**
     * All invoices are asked for customer by customer to the last one, and it is said how far that
     * has got.
     *
     * @return void
     * @link \Bookkeeping\Provider\Eurofaktura\EurofakturaProvider::syncInvoices()
     */
    public function testAllInvoicesAreAskedForByEveryCustomer(): void
    {
        /** @var list<\App\Model\Entity\Customer> $customers */
        $customers = $this->fetchTable('Customers')->find()->orderBy(['nid' => 'ASC'])->all()->toList();
        $this->assertGreaterThan(1, count($customers));

        foreach ($customers as $customer) {
            $this->lists($customer->number . '/1', $customer->number . '/2');
        }

        /** @var \Queue\Model\Table\QueuedJobsTable $jobs */
        $jobs = $this->fetchTable('Queue.QueuedJobs');
        $job = $jobs->createJob('QueueScheduler.CommandExecute');

        $drafts = (new EurofakturaProvider(500, 0))->syncInvoices(
            InvoiceSyncMode::FULL,
            new DateTime('2026-12-31 03:40:03'),
            new InvoiceImportProgress($job->id),
        );

        $this->assertCount(2 * count($customers), $drafts);
        $this->assertSame(
            array_map(static fn(Customer $customer): array => ['buyer' => $customer->number], $customers),
            $this->asked,
        );
        $this->assertStringContainsString('out of ' . count($customers), (string)$jobs->get($job->id)->status);
    }
}
