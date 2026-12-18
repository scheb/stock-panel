<?php

declare(strict_types=1);

namespace App\Tests\Sync;

use App\Sync\PortfolioCsvParser;
use PHPUnit\Framework\TestCase;

class PortfolioCsvParserTest extends TestCase
{
    private PortfolioCsvParser $parser;

    protected function setUp(): void
    {
        $this->parser = new PortfolioCsvParser();
    }

    public function testParseBankExportCsv(): void
    {
        $utf8Csv = implode("\r\n", [
            'Depotübersicht vom 18.12.2026 19:49;;;;;;;;;;;;;;;;',
            'Kunde;Max Mustermann;;;;;;;;;;;;;;;',
            ';;;;;;;;;;;;;;;;',
            'ISIN;Wertpapiername;Stück/Nominale;Einheitskennzeichen;Einstandskurs;Währung;Einstandswert;Währung;Bewertungskurs;Währung;Zeit;Handelsplatz;Kurswert;Währung;Gewinn/Verlust;Währung;Gewinn/Verlust (%)',
            'NL0000235190;AIRBUS SE;1;Stück;156,169;EUR;0;EUR;0;EUR;19:48 Uhr;Direkthandel;0;EUR;0;EUR;27,52%',
            'US0378331005;APPLE INC.;1.234,5;Stück;28,7324;USD;0;EUR;0;EUR;19:48 Uhr;Direkthandel;0;EUR;0;EUR;1000,50%',
            ';;;;;Depot-Gesamtwert;;EUR;;;;;0;EUR;0;EUR;20,52%',
        ]);

        $isoCsv = iconv('UTF-8', 'ISO-8859-1', $utf8Csv);
        self::assertIsString($isoCsv);

        $positions = $this->parser->parse($isoCsv);

        self::assertCount(2, $positions);

        self::assertSame('NL0000235190', $positions[0]->isin);
        self::assertSame('AIRBUS SE', $positions[0]->name);
        self::assertSame(1.0, $positions[0]->quantity);
        self::assertSame(156.169, $positions[0]->initialPrice);
        self::assertSame('EUR', $positions[0]->currency);

        self::assertSame('US0378331005', $positions[1]->isin);
        self::assertSame('APPLE INC.', $positions[1]->name);
        self::assertSame(1234.5, $positions[1]->quantity);
        self::assertSame(28.7324, $positions[1]->initialPrice);
        self::assertSame('USD', $positions[1]->currency);
    }

    public function testParseThrowsWhenHeaderMissing(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->parse("foo;bar\nbaz;qux\n");
    }

    public function testParseExampleExportFile(): void
    {
        $exportPath = dirname(__DIR__, 2) . '/export.csv';
        if (!file_exists($exportPath)) {
            self::markTestSkipped('export.csv not found.');
        }

        $positions = $this->parser->parseFile($exportPath);

        self::assertCount(17, $positions);
        self::assertSame('NL0000235190', $positions[0]->isin);
        self::assertSame('AIRBUS SE', $positions[0]->name);
        self::assertSame(1.0, $positions[0]->quantity);
        self::assertSame(156.169, $positions[0]->initialPrice);
        self::assertSame('EUR', $positions[0]->currency);
    }
}
