<?php

declare(strict_types=1);

namespace App\Tests\Provider\NobleBc;

use App\Entity\Exchange;
use App\Entity\Stock;
use App\Provider\NobleBc\NobleBcApi;
use App\Provider\NobleBc\NobleBcCsvParser;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class NobleBcApiTest extends TestCase
{
    private const string SAMPLE_HTML = '{"csvFile":{"ID":1,"url":"https://api.noble-bc.de/wp-content/uploads/2026/12/test.csv"}}';
    private const string SAMPLE_CSV = "date,price-gallium,price-rhenium\n"
        . "01/12/2026,4.0,\n"
        . "14/12/2026,4.23047629,7.93048118\n"
        . "16/12/2026,4.24704938,7.9615492\n";

    public function testSymbolHelpers(): void
    {
        $this->assertTrue(NobleBcApi::isMetalSymbol('metal:gallium'));
        $this->assertTrue(NobleBcApi::isMetalSymbol('Metal:Gallium'));
        $this->assertFalse(NobleBcApi::isMetalSymbol('AAPL'));
        $this->assertFalse(NobleBcApi::isMetalSymbol('gallium'));

        $this->assertSame('gallium', NobleBcApi::extractMetalName('metal:gallium'));
        $this->assertSame('gallium', NobleBcApi::extractMetalName('Metal:Gallium'));
    }

    public function testGetRecentPriceAppliesFactorAndUsesCache(): void
    {
        $mock = new MockHandler([
            new Response(200, [], self::SAMPLE_HTML),
            new Response(200, [], self::SAMPLE_CSV),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $cache = new ArrayAdapter();

        $api = new NobleBcApi($client, new NobleBcCsvParser(), $cache, new NullLogger());
        $price = $api->getRecentPrice('metal:gallium');

        $this->assertNotNull($price);
        $this->assertSame(Stock::PRICE_TYPE_REGULAR_MARKET, $price->market);
        $this->assertSame(Exchange::NOBLE_BC->value, $price->exchange);
        $this->assertSame('metal:gallium', $price->symbol);
        $this->assertSame('EUR', $price->currency);
        $this->assertSame('2026-12-16', $price->time->format('Y-m-d'));

        $expectedLatest = 4.24704938 * NobleBcApi::PRICE_FACTOR;
        $expectedPrevious = 4.23047629 * NobleBcApi::PRICE_FACTOR;
        $this->assertEqualsWithDelta($expectedLatest, $price->price, 0.000001);
        $this->assertEqualsWithDelta($expectedPrevious, $price->priceLow, 0.000001);
        $this->assertEqualsWithDelta($expectedLatest, $price->priceHigh, 0.000001);
        $this->assertEqualsWithDelta($expectedLatest - $expectedPrevious, $price->change, 0.000001);

        // Second instance sharing the same cache must not make any more HTTP requests
        $apiFromCache = new NobleBcApi($client, new NobleBcCsvParser(), $cache, new NullLogger());
        $cachedPrice = $apiFromCache->getRecentPrice('Metal:Rhenium');
        $this->assertNotNull($cachedPrice);
        $this->assertEqualsWithDelta(7.9615492 * NobleBcApi::PRICE_FACTOR, $cachedPrice->price, 0.000001);
    }

    public function testGetPreviousAndHistoricalPrices(): void
    {
        $mock = new MockHandler([
            new Response(200, [], self::SAMPLE_HTML),
            new Response(200, [], self::SAMPLE_CSV),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $api = new NobleBcApi($client, new NobleBcCsvParser(), new ArrayAdapter(), new NullLogger());

        $previous = $api->getPreviousPrice('metal:gallium');
        $this->assertNotNull($previous);
        $this->assertSame('2026-12-14', $previous->date->format('Y-m-d'));
        $this->assertEqualsWithDelta(4.23047629 * NobleBcApi::PRICE_FACTOR, $previous->price, 0.000001);

        $history = $api->getHistoricalPrices(
            'metal:gallium',
            new \DateTimeImmutable('2026-12-10'),
            new \DateTimeImmutable('2026-12-16'),
        );
        $this->assertCount(2, $history);
        $this->assertSame('2026-12-14', $history[0]->date->format('Y-m-d'));
        $this->assertSame('2026-12-16', $history[1]->date->format('Y-m-d'));

        $this->assertNull($api->getRecentPrice('metal:unknown'));
    }

    public function testNextCacheExpirationUsesGermanNoon(): void
    {
        $api = new NobleBcApi(
            new Client(),
            new NobleBcCsvParser(),
            new ArrayAdapter(),
            new NullLogger(),
        );

        $beforeNoon = new \DateTimeImmutable('2026-12-23 11:30:00', new \DateTimeZone('Europe/Berlin'));
        $this->assertSame(
            '2026-12-23 12:00:00',
            $api->getNextCacheExpiration($beforeNoon)->format('Y-m-d H:i:s'),
        );

        $atNoon = new \DateTimeImmutable('2026-12-23 12:00:00', new \DateTimeZone('Europe/Berlin'));
        $this->assertSame(
            '2026-12-24 12:00:00',
            $api->getNextCacheExpiration($atNoon)->format('Y-m-d H:i:s'),
        );

        $afterNoon = new \DateTimeImmutable('2026-12-23 13:05:00', new \DateTimeZone('Europe/Berlin'));
        $this->assertSame(
            '2026-12-24 12:00:00',
            $api->getNextCacheExpiration($afterNoon)->format('Y-m-d H:i:s'),
        );
    }

    public function testReturnsNullGracefullyOnHttpError(): void
    {
        $mock = new MockHandler([
            new ConnectException('Network error', new Request('GET', 'https://noble-bc.de/rohstoffe/')),
        ]);
        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $api = new NobleBcApi($client, new NobleBcCsvParser(), new ArrayAdapter(), new NullLogger());

        $this->assertNull($api->getRecentPrice('metal:gallium'));
        $this->assertNull($api->getPreviousPrice('metal:gallium'));
        $this->assertSame([], $api->getHistoricalPrices('metal:gallium', new \DateTimeImmutable('-30 days'), new \DateTimeImmutable()));
    }
}
