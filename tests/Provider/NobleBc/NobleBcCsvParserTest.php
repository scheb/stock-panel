<?php

declare(strict_types=1);

namespace App\Tests\Provider\NobleBc;

use App\Provider\NobleBc\NobleBcApi;
use App\Provider\NobleBc\NobleBcCsvParser;
use PHPUnit\Framework\TestCase;

class NobleBcCsvParserTest extends TestCase
{
    private NobleBcCsvParser $parser;

    protected function setUp(): void
    {
        $this->parser = new NobleBcCsvParser();
    }

    public function testExtractCsvUrlWithUnescapedUrl(): void
    {
        $html = '<script>window.__DATA__ = {"csvFile":{"ID":52952,"url":"https://api.noble-bc.de/wp-content/uploads/2026/12/Rohstoffe-_-Tabelle-1-1_161226.csv","filename":"test.csv"}};</script>';

        $url = $this->parser->extractCsvUrl($html);

        $this->assertSame(
            'https://api.noble-bc.de/wp-content/uploads/2026/12/Rohstoffe-_-Tabelle-1-1_161226.csv',
            $url,
        );
    }

    public function testExtractCsvUrlWithJsonEscapedSlashes(): void
    {
        $html = '{"csvFile":{"ID":1,"url":"https:\/\/api.noble-bc.de\/wp-content\/uploads\/2026\/12\/Rohstoffe.csv"}}';

        $url = $this->parser->extractCsvUrl($html);

        $this->assertSame(
            'https://api.noble-bc.de/wp-content/uploads/2026/12/Rohstoffe.csv',
            $url,
        );
    }

    public function testExtractCsvUrlThrowsWhenMissing(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->parser->extractCsvUrl('<html><body>No CSV here</body></html>');
    }

    public function testParseHandlesBomEmptyCellsSortingAndFactor(): void
    {
        $csv = "\xEF\xBB\xBF"
            . "date,price-Dysprosiumoxid,price-gallium\n"
            . "16/12/2026,5.41870935,4.24704938\n"
            . "02/01/2020,,0.28036196\n"
            . "14/12/2026,5.39756414,4.23047629\n"
            . "\n"
            . "invalid-date,1.0,2.0\n";

        $result = $this->parser->parse($csv, NobleBcApi::PRICE_FACTOR);

        $this->assertArrayHasKey('dysprosiumoxid', $result);
        $this->assertArrayHasKey('gallium', $result);

        // Empty cell on 02/01/2020 is skipped for dysprosiumoxid
        $this->assertCount(2, $result['dysprosiumoxid']);
        $this->assertInstanceOf(\DateTime::class, $result['dysprosiumoxid'][0]->date);
        $this->assertSame('2026-12-14', $result['dysprosiumoxid'][0]->date->format('Y-m-d'));
        $this->assertEqualsWithDelta(5.39756414 * NobleBcApi::PRICE_FACTOR, $result['dysprosiumoxid'][0]->price, 0.000001);
        $this->assertSame('2026-12-16', $result['dysprosiumoxid'][1]->date->format('Y-m-d'));
        $this->assertEqualsWithDelta(5.41870935 * NobleBcApi::PRICE_FACTOR, $result['dysprosiumoxid'][1]->price, 0.000001);

        // Gallium has all 3 rows sorted chronologically ascending
        $this->assertCount(3, $result['gallium']);
        $this->assertSame('2020-01-02', $result['gallium'][0]->date->format('Y-m-d'));
        $this->assertSame('2026-12-14', $result['gallium'][1]->date->format('Y-m-d'));
        $this->assertSame('2026-12-16', $result['gallium'][2]->date->format('Y-m-d'));
    }

    public function testParseThrowsOnMissingHeader(): void
    {
        $this->expectException(\RuntimeException::class);

        $this->parser->parse("   \n\n", NobleBcApi::PRICE_FACTOR);
    }
}
