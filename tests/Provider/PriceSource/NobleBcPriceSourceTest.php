<?php

declare(strict_types=1);

namespace App\Tests\Provider\PriceSource;

use App\Entity\Exchange;
use App\Entity\RecentPrice;
use App\Entity\Stock;
use App\Provider\NobleBc\NobleBcApi;
use App\Provider\NobleBc\NobleBcPricePoint;
use App\Provider\PriceSource\NobleBcPriceSource;
use PHPUnit\Framework\TestCase;

class NobleBcPriceSourceTest extends TestCase
{
    public function testSupportsAndAuthoritativeFlag(): void
    {
        $source = new NobleBcPriceSource($this->createStub(NobleBcApi::class));

        $this->assertTrue($source->supports('metal:gallium'));
        $this->assertTrue($source->supports('Metal:Rhenium'));
        $this->assertFalse($source->supports('AAPL'));
        $this->assertTrue($source->usesAuthoritativeLastDayPrice());
    }

    public function testGetRecentPricesDelegatesToApi(): void
    {
        $recentPrice = new RecentPrice(
            Stock::PRICE_TYPE_REGULAR_MARKET,
            Exchange::NOBLE_BC->value,
            'metal:gallium',
            3.08,
            3.07,
            3.08,
            'EUR',
            0.01,
            new \DateTime('2026-12-16'),
        );

        $api = $this->createMock(NobleBcApi::class);
        $api->expects($this->exactly(2))
            ->method('getRecentPrice')
            ->willReturnMap([
                ['metal:gallium', $recentPrice],
                ['metal:unknown', null],
            ]);

        $source = new NobleBcPriceSource($api);
        $result = $source->getRecentPrices(['metal:gallium', 'metal:unknown']);

        $this->assertSame(['metal:gallium' => $recentPrice], $result);
    }

    public function testGetLastDayPriceAndHistoricalPrices(): void
    {
        $prevDate = new \DateTime('2026-12-14');
        $latestDate = new \DateTime('2026-12-16');

        $api = $this->createMock(NobleBcApi::class);
        $api->expects($this->once())
            ->method('getPreviousPrice')
            ->with('metal:gallium')
            ->willReturn(new NobleBcPricePoint($prevDate, 3.07));
        $api->expects($this->once())
            ->method('getHistoricalPrices')
            ->willReturn([
                new NobleBcPricePoint($prevDate, 0.0), // filtered out
                new NobleBcPricePoint($prevDate, 3.07),
                new NobleBcPricePoint($latestDate, 3.08),
            ]);

        $source = new NobleBcPriceSource($api);

        $lastDay = $source->getLastDayPrice('metal:gallium');
        $this->assertNotNull($lastDay);
        $this->assertSame($prevDate, $lastDay->date);
        $this->assertSame(3.07, $lastDay->price);
        $this->assertSame('EUR', $lastDay->currency);

        $history = $source->getHistoricalPrices('metal:gallium', new \DateTime('2026-12-16'));
        $this->assertCount(2, $history);
        $this->assertSame(3.07, $history[0]->price);
        $this->assertSame(3.08, $history[1]->price);
        $this->assertSame('EUR', $history[0]->currency);
    }
}
