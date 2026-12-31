<?php
declare(strict_types=1);

namespace Bookkeeping\Test\TestCase\Provider\Pohoda;

use Bookkeeping\Provider\Pohoda\TableExportParser;
use Cake\TestSuite\TestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use SimpleXMLElement;

/**
 * Bookkeeping\Provider\Pohoda\TableExportParser Test Case
 */
#[CoversClass(TableExportParser::class)]
class TableExportParserTest extends TestCase
{
    /**
     * A response carrying the given records, each in an element of its own as mServer sends them.
     *
     * @param array<string, string> ...$records Values by the name of the column.
     * @return \SimpleXMLElement
     */
    private function response(array ...$records): SimpleXMLElement
    {
        $exports = '';
        foreach ($records as $record) {
            $exports .= '<lst:tableExport version="2.0" table="FA">';
            foreach ($record as $column => $value) {
                $exports .= "<tbe:$column>$value</tbe:$column>";
            }
            $exports .= '</lst:tableExport>';
        }

        return new SimpleXMLElement(
            '<?xml version="1.0" encoding="UTF-8"?>'
            . '<rsp:responsePack state="ok"'
            . ' xmlns:rsp="http://www.stormware.cz/schema/version_2/response.xsd"'
            . ' xmlns:lst="http://www.stormware.cz/schema/version_2/list.xsd"'
            . ' xmlns:tbe="http://www.stormware.cz/schema/version_2/tableExport.xsd">'
            . '<rsp:responsePackItem id="list_001" state="ok">'
            . '<lst:listTableExport version="2.0" state="ok">' . $exports . '</lst:listTableExport>'
            . '</rsp:responsePackItem>'
            . '</rsp:responsePack>',
        );
    }

    /**
     * An invoice partly paid, as the table holds it.
     *
     * @return array<string, string>
     */
    private function record(): array
    {
        return [
            'ID' => '4711',
            'Cislo' => '2026000123',
            'VarSym' => '117512',
            'Datum' => '2026-01-15',
            'DatSplat' => '2026-01-29',
            'DatLikv' => '2026-01-20',
            'SText' => 'Internet access 1/2026',
            'KcCelkem' => '121.0000',
            'KcLikv' => '21.5000',
        ];
    }

    /**
     * Every column asked for reaches the draft.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\TableExportParser::parse()
     */
    public function testARecordBecomesADraft(): void
    {
        $this->assertSame(TableExportParser::COLUMNS, array_keys($this->record()));

        $drafts = (new TableExportParser())->parse($this->response($this->record()));

        $this->assertCount(1, $drafts);
        $draft = $drafts[0];
        $this->assertTrue($draft->isValid());
        $this->assertSame('4711', $draft->accountingIdentifier);
        $this->assertSame('2026000123', $draft->number);
        $this->assertSame('117512', $draft->variableSymbol);
        $this->assertSame('117512', $draft->customerNumber);
        $this->assertSame('2026-01-15', $draft->creationDate->format('Y-m-d'));
        $this->assertSame('2026-01-29', $draft->dueDate->format('Y-m-d'));
        $this->assertSame('2026-01-20', $draft->paymentDate?->format('Y-m-d'));
        $this->assertSame('Internet access 1/2026', $draft->text);
        $this->assertSame('121.00', (string)$draft->total);
        $this->assertSame('21.50', (string)$draft->debt);
        $this->assertSame('pohoda-table-export', $draft->metadata['source']);
    }

    /**
     * A date is read whether or not the time comes with it.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\TableExportParser::parse()
     */
    public function testADateMayComeWithTheTime(): void
    {
        $drafts = (new TableExportParser())->parse(
            $this->response(['Datum' => '2026-01-15T00:00:00'] + $this->record()),
        );

        $this->assertSame('2026-01-15', $drafts[0]->creationDate?->format('Y-m-d'));
    }

    /**
     * An invoice nobody has paid has no date of payment, and an amount not filled in is nothing.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\TableExportParser::parse()
     */
    public function testAnEmptyColumnIsNotFilledIn(): void
    {
        $drafts = (new TableExportParser())->parse(
            $this->response(['DatLikv' => '', 'KcLikv' => '', 'SText' => ''] + $this->record()),
        );

        $this->assertNull($drafts[0]->paymentDate);
        $this->assertNull($drafts[0]->text);
        $this->assertTrue($drafts[0]->debt?->isZero());
    }

    /**
     * An export with no records is an empty answer, not an error.
     *
     * @return void
     * @link \Bookkeeping\Provider\Pohoda\TableExportParser::parse()
     */
    public function testAnEmptyExportYieldsNoDrafts(): void
    {
        $this->assertSame([], (new TableExportParser())->parse($this->response()));
    }
}
