<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Command;

use App\Test\Traits\ConfigureTestTrait;
use Bookkeeping\Command\LoadInvoicesCommand;
use Bookkeeping\Provider\Pohoda\PohodaProvider;
use Cake\Cache\Cache;
use Cake\Console\TestSuite\ConsoleIntegrationTestTrait;
use Cake\Http\TestSuite\HttpClientTrait;
use Cake\TestSuite\EmailTrait;
use Cake\TestSuite\TestCase;
use Override;
use PHPUnit\Framework\Attributes\UsesClass;
use Settings\Utility\Settings;

/**
 * Bookkeeping\Command\LoadInvoicesCommand Test Case
 *
 * The description and the options a cron entry names it by, and what a run says of the invoices,
 * with the accounting system made up.
 */
#[UsesClass(LoadInvoicesCommand::class)]
class LoadInvoicesCommandTest extends TestCase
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
        'plugin.Settings.Settings',
    ];

    /**
     * Where the time of the last synchronization is kept.
     *
     * @var string
     */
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

        // A run that cannot start reports it by mail, so a test of that path needs somebody to
        // report it to - said here rather than left to whatever the environment was built with.
        $this->dataRoot = TMP . uniqid('load-invoices-test-', true);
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
     * The command says what it does in the list of commands, which is where an operator looks.
     *
     * @return void
     * @link \Bookkeeping\Command\LoadInvoicesCommand::getDescription()
     */
    public function testGetDescription(): void
    {
        $this->assertNotEmpty(LoadInvoicesCommand::getDescription());

        $this->exec('load_invoices --help');

        $this->assertExitSuccess();
        $this->assertOutputContains(LoadInvoicesCommand::getDescription());
    }

    /**
     * Both options are still there. Which invoices are fetched is chosen by option, so a renamed
     * one silently changes what a scheduled run brings back.
     *
     * @return void
     * @link \Bookkeeping\Command\LoadInvoicesCommand::buildOptionParser()
     */
    public function testBuildOptionParser(): void
    {
        $this->exec('load_invoices --help');

        $this->assertExitSuccess();
        $this->assertOutputContains('--last_changes');
        $this->assertOutputContains('--mode');
    }

    /**
     * A run is told how far back to sync from, and one it cannot read that from does not start.
     *
     * Going ahead with a date it could not make out would mean asking the accounting system for a
     * span nobody chose - either a sliver, and invoices quietly missed, or everything there has
     * ever been. The reach for the accounting system itself is what a test is no place for, and
     * what the loader makes of what comes back belongs to a test of the loader.
     *
     * @return void
     * @link \Bookkeeping\Command\LoadInvoicesCommand::execute()
     */
    public function testExecuteWillNotStartFromADateItCannotRead(): void
    {
        $this->exec('load_invoices --last_changes yesterday-ish');

        $this->assertExitError();
        $this->assertMailCount(1);
    }

    /**
     * Let mServer answer with an invoice of a customer and one of somebody else.
     *
     * @return void
     */
    private function mServerAnswersWithTwoInvoices(): void
    {
        Settings::set(PohodaProvider::SETTINGS_ROOT . '.api.url', 'http://mserver.invalid');

        $exports = '';
        foreach (['2026001' => '117001', '2026002' => '42'] as $number => $variableSymbol) {
            $exports .= '<lst:tableExport version="2.0" table="FA">'
                . "<tbe:ID>$number</tbe:ID><tbe:Cislo>$number</tbe:Cislo><tbe:VarSym>$variableSymbol</tbe:VarSym>"
                . '<tbe:Datum>2026-09-30</tbe:Datum><tbe:DatSplat>2026-10-14</tbe:DatSplat>'
                . '<tbe:SText>Internet access 9/2026</tbe:SText>'
                . '<tbe:KcCelkem>121.0000</tbe:KcCelkem><tbe:KcLikv>0.0000</tbe:KcLikv>'
                . '</lst:tableExport>';
        }

        $this->mockClientPost('http://mserver.invalid/xml', $this->newClientResponse(
            200,
            ['Content-Type: application/xml'],
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rsp:responsePack version="2.0" id="001" state="ok"'
            . ' xmlns:rsp="http://www.stormware.cz/schema/version_2/response.xsd"'
            . ' xmlns:lst="http://www.stormware.cz/schema/version_2/list.xsd"'
            . ' xmlns:tbe="http://www.stormware.cz/schema/version_2/tableExport.xsd">'
            . '<rsp:responsePackItem version="2.0" id="list_001" state="ok">'
            . '<lst:listTableExport version="2.0" state="ok">' . $exports . '</lst:listTableExport>'
            . '</rsp:responsePackItem></rsp:responsePack>',
        ));
    }

    /**
     * A full synchronization names the invoices it left out, and the unpaid ones only the CRM has.
     *
     * @return void
     * @link \Bookkeeping\Command\LoadInvoicesCommand::execute()
     */
    public function testAFullSynchronizationNamesWhatDoesNotMatch(): void
    {
        $this->mServerAnswersWithTwoInvoices();

        $this->exec('load_invoices --mode=full');

        $this->assertExitSuccess();
        $this->assertOutputContains('imported 2 invoices. Created 1, modified 0, skipped 1.');
        $this->assertOutputContains('Skipped invoices: 2026002');
        $this->assertErrorContains('Unpaid invoices the accounting system does not have: 123/TEST/2026');
        $this->assertFileExists($this->dataRoot . DS . 'invoices' . DS . 'last_sync.txt');
    }

    /**
     * A delta synchronization has only the changes to go by, so what is not among them says nothing.
     *
     * @return void
     * @link \Bookkeeping\Command\LoadInvoicesCommand::execute()
     */
    public function testADeltaSynchronizationNamesNothing(): void
    {
        $this->mServerAnswersWithTwoInvoices();

        $this->exec('load_invoices --last_changes "2026-09-30 00:00:00"');

        $this->assertExitSuccess();
        $this->assertOutputContains('imported 2 invoices. Created 1, modified 0, skipped 1.');
        $this->assertOutputNotContains('Skipped invoices');
        $this->assertErrorEmpty();
    }
}
