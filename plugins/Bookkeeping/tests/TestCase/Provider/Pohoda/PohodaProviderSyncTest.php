<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Provider\Pohoda;

use Bookkeeping\Model\Enum\InvoiceSyncMode;
use Bookkeeping\Model\ValueObject\InvoiceDraft;
use Bookkeeping\Provider\Pohoda\PohodaProvider;
use Cake\Cache\Cache;
use Cake\Http\Client\Request;
use Cake\Http\TestSuite\HttpClientTrait;
use Cake\I18n\DateTime;
use Cake\TestSuite\TestCase;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use RuntimeException;
use Settings\Utility\Settings;

/**
 * Bookkeeping\Provider\Pohoda\PohodaProvider Test Case
 *
 * Synchronizing the invoices: what mServer is asked for, and when a run is through.
 */
#[CoversClass(PohodaProvider::class)]
class PohodaProviderSyncTest extends TestCase
{
    use HttpClientTrait;

    private const URL = 'http://mserver.invalid';

    /**
     * Fixtures
     *
     * @var array<string>
     */
    protected array $fixtures = [
        'plugin.Settings.Settings',
    ];

    /**
     * The requests mServer was sent, in order.
     *
     * @var list<string>
     */
    private array $requests = [];

    /**
     * setUp method
     *
     * @return void
     */
    #[Override]
    protected function setUp(): void
    {
        parent::setUp();

        Cache::clear('default');
        Settings::set(PohodaProvider::SETTINGS_ROOT . '.api.url', self::URL);
    }

    /**
     * tearDown method
     *
     * @return void
     */
    #[Override]
    protected function tearDown(): void
    {
        Cache::clear('default');

        parent::tearDown();
    }

    /**
     * Let mServer answer the next request with invoices of the given IDs.
     *
     * @param list<int> $ids IDs of the invoices.
     * @param string $state State of the item the invoices come in.
     * @return void
     */
    private function mServerAnswers(array $ids, string $state = 'ok'): void
    {
        $exports = '';
        foreach ($ids as $id) {
            $exports .= '<lst:tableExport version="2.0" table="FA">'
                . "<tbe:ID>$id</tbe:ID><tbe:Cislo>20260$id</tbe:Cislo>"
                . '</lst:tableExport>';
        }

        $this->mockClientPost(
            self::URL . '/xml',
            $this->newClientResponse(
                200,
                ['Content-Type: application/xml'],
                '<?xml version="1.0" encoding="UTF-8"?>'
                . '<rsp:responsePack version="2.0" id="001" state="ok"'
                . ' xmlns:rsp="http://www.stormware.cz/schema/version_2/response.xsd"'
                . ' xmlns:lst="http://www.stormware.cz/schema/version_2/list.xsd"'
                . ' xmlns:tbe="http://www.stormware.cz/schema/version_2/tableExport.xsd">'
                . '<rsp:responsePackItem version="2.0" id="list_001" state="' . $state . '" note="Note">'
                . '<lst:listTableExport version="2.0" state="' . $state . '">' . $exports . '</lst:listTableExport>'
                . '</rsp:responsePackItem></rsp:responsePack>',
            ),
            ['match' => function (Request $request): bool {
                $this->requests[] = (string)$request->getBody();

                return true;
            }],
        );
    }

    /**
     * Synchronize, two invoices at a time.
     *
     * @param \Bookkeeping\Model\Enum\InvoiceSyncMode $mode Synchronization mode.
     * @return list<string|null> IDs of the invoices fetched.
     */
    private function sync(InvoiceSyncMode $mode): array
    {
        return array_map(
            static fn(InvoiceDraft $draft): ?string => $draft->accountingIdentifier,
            (new PohodaProvider(2))->syncInvoices($mode, new DateTime('2026-09-30 13:14:15')),
        );
    }

    /**
     * A delta synchronization asks only for what was saved or paid since the last one.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\PohodaProvider::syncInvoices()
     */
    public function testADeltaAsksForTheChangesOnly(): void
    {
        $this->mServerAnswers([5]);

        $this->assertSame(['5'], $this->sync(InvoiceSyncMode::DELTA));
        $this->assertCount(1, $this->requests);
        $this->assertStringContainsString('09/30/2026 13:14:15', $this->requests[0]);
    }

    /**
     * A full synchronization asks for everything, whenever the last one was.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\PohodaProvider::syncInvoices()
     */
    public function testAFullSynchronizationAsksForEverything(): void
    {
        $this->mServerAnswers([5]);

        $this->assertSame(['5'], $this->sync(InvoiceSyncMode::FULL));
        $this->assertCount(1, $this->requests);
        $this->assertStringNotContainsString('queryFilter', $this->requests[0]);
    }

    /**
     * Pages are asked for until one comes that is not full, each from the ID after the last one.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\PohodaProvider::syncInvoices()
     */
    public function testThePagesAreAskedForUntilOneIsNotFull(): void
    {
        $this->mServerAnswers([5, 8]);
        $this->mServerAnswers([9, 20]);
        $this->mServerAnswers([]);

        $this->assertSame(['5', '8', '9', '20'], $this->sync(InvoiceSyncMode::FULL));

        $this->assertSame([1, 9, 21], array_map(static function (string $request): int {
            preg_match('/<ftr:idFrom>(\d+)</', $request, $idFrom);

            return (int)($idFrom[1] ?? 0);
        }, $this->requests));
    }

    /**
     * A page refused ends the run, rather than reading as the last one.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\PohodaProvider::syncInvoices()
     */
    public function testARefusedPageEndsTheRun(): void
    {
        $this->mServerAnswers([5, 8]);
        $this->mServerAnswers([], 'error');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Pohoda refused to export the invoices: list_001 (Note)');

        $this->sync(InvoiceSyncMode::FULL);
    }

    /**
     * An answer that does not go by the ID asked for would be asked for again without end.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\PohodaProvider::syncInvoices()
     */
    public function testAnAnswerNotGoingByTheIdEndsTheRun(): void
    {
        $this->mServerAnswers([5, 8]);
        $this->mServerAnswers([5, 8]);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('with an ID that was not asked for');

        $this->sync(InvoiceSyncMode::FULL);
    }
}
