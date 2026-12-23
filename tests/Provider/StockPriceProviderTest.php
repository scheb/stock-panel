<?php

declare(strict_types=1);

namespace App\Tests\Provider;

use App\Entity\Exchange;
use App\Entity\RecentPrice;
use App\Entity\Stock;
use App\Entity\StockHistory;
use App\Provider\PriceSource\HistoricalPrice;
use App\Provider\PriceSource\PriceSourceInterface;
use App\Provider\StockPriceProvider;
use App\Provider\StockUpdateEvent;
use App\Repository\StockHistoryRepository;
use App\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\NullLogger;
use Scheb\YahooFinanceApi\ApiClient;

class StockPriceProviderTest extends TestCase
{
    private function createProvider(
        array $priceSources,
        StockRepository $stockRepo,
        ?EntityManagerInterface $em = null,
        ?EventDispatcherInterface $eventDispatcher = null,
        ?StockHistoryRepository $stockHistoryRepo = null,
    ): StockPriceProvider {
        $em ??= $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($stockRepo);

        return new StockPriceProvider(
            $em,
            $this->createStub(ApiClient::class),
            $priceSources,
            $eventDispatcher ?? $this->createStub(EventDispatcherInterface::class),
            $stockHistoryRepo ?? $this->createStub(StockHistoryRepository::class),
            new NullLogger(),
        );
    }

    public function testUpdateStocksBatchesSymbolsAndRespectsAuthoritativeLastDayPrice(): void
    {
        $metalStock = (new Stock())
            ->setName('Gallium')
            ->setSymbols(['metal:gallium'])
            ->setCurrency('EUR');

        $yahooStock = (new Stock())
            ->setName('Apple')
            ->setSymbols(['AAPL'])
            ->setCurrency('EUR')
            ->setCurrentPrice(100.0)
            ->setCurrentPriceTime(new \DateTime('2026-12-10'));

        $yahooStock2 = (new Stock())
            ->setName('Microsoft')
            ->setSymbols(['MSFT'])
            ->setCurrency('EUR')
            ->setCurrentPrice(200.0)
            ->setCurrentPriceTime(new \DateTime('2026-12-10'));

        $metalSource = $this->createMock(PriceSourceInterface::class);
        $metalSource->method('supports')->willReturnCallback(fn (string $s): bool => str_starts_with($s, 'metal:'));
        $metalSource->method('usesAuthoritativeLastDayPrice')->willReturn(true);
        $metalSource->expects($this->once())
            ->method('getRecentPrices')
            ->with(['metal:gallium'])
            ->willReturn([
                'metal:gallium' => new RecentPrice(
                    Stock::PRICE_TYPE_REGULAR_MARKET,
                    Exchange::NOBLE_BC->value,
                    'metal:gallium',
                    3.08,
                    3.07,
                    3.08,
                    'EUR',
                    0.01,
                    new \DateTime('2026-12-16'),
                ),
            ]);
        $metalSource->expects($this->once())
            ->method('getLastDayPrice')
            ->with('metal:gallium')
            ->willReturn(new HistoricalPrice(new \DateTime('2026-12-14'), 3.07, 'EUR'));

        $yahooSource = $this->createMock(PriceSourceInterface::class);
        $yahooSource->method('supports')->willReturn(true);
        $yahooSource->method('usesAuthoritativeLastDayPrice')->willReturn(false);
        $yahooSource->expects($this->once())
            ->method('getRecentPrices')
            ->with(['AAPL', 'MSFT'])
            ->willReturn([
                'AAPL' => new RecentPrice(
                    Stock::PRICE_TYPE_REGULAR_MARKET,
                    Exchange::NMS->value,
                    'AAPL',
                    105.0,
                    104.0,
                    106.0,
                    'EUR',
                    5.0,
                    new \DateTime('2026-12-23'),
                ),
                'MSFT' => new RecentPrice(
                    Stock::PRICE_TYPE_REGULAR_MARKET,
                    Exchange::NMS->value,
                    'MSFT',
                    205.0,
                    204.0,
                    206.0,
                    'EUR',
                    5.0,
                    new \DateTime('2026-12-23'),
                ),
            ]);
        $yahooSource->expects($this->never())->method('getLastDayPrice');

        $stockRepo = $this->createStub(StockRepository::class);
        $stockRepo->method('getAll')->willReturn([$metalStock, $yahooStock, $yahooStock2]);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->expects($this->exactly(3))->method('persist');
        $em->expects($this->once())->method('flush');

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->expects($this->once())
            ->method('dispatch')
            ->with($this->isInstanceOf(StockUpdateEvent::class));

        $provider = $this->createProvider([$metalSource, $yahooSource], $stockRepo, $em, $dispatcher);
        $provider->updateStocks();

        $this->assertSame(3.08, $metalStock->getCurrentPrice());
        $this->assertSame(3.07, $metalStock->getLastDayPrice());
        $this->assertSame(Exchange::NOBLE_BC, $metalStock->getCurrentPriceExchange());

        // Yahoo stock rolled over its previous currentPrice into lastDayPrice
        $this->assertSame(105.0, $yahooStock->getCurrentPrice());
        $this->assertSame(100.0, $yahooStock->getLastDayPrice());
        $this->assertSame(205.0, $yahooStock2->getCurrentPrice());
        $this->assertSame(200.0, $yahooStock2->getLastDayPrice());
    }

    public function testInitStockSetsAuthoritativeLastDayPrice(): void
    {
        $stock = (new Stock())
            ->setName('Gallium')
            ->setSymbols(['metal:gallium'])
            ->setCurrency('EUR');

        $metalSource = $this->createMock(PriceSourceInterface::class);
        $metalSource->method('supports')->willReturn(true);
        $metalSource->method('usesAuthoritativeLastDayPrice')->willReturn(true);
        $metalSource->expects($this->once())
            ->method('getRecentPrices')
            ->with(['metal:gallium'])
            ->willReturn([
                'metal:gallium' => new RecentPrice(
                    Stock::PRICE_TYPE_REGULAR_MARKET,
                    Exchange::NOBLE_BC->value,
                    'metal:gallium',
                    3.08,
                    3.07,
                    3.08,
                    'EUR',
                    0.01,
                    new \DateTime('2026-12-16'),
                ),
            ]);
        $metalSource->expects($this->once())
            ->method('getLastDayPrice')
            ->with('metal:gallium')
            ->willReturn(new HistoricalPrice(new \DateTime('2026-12-14'), 3.07, 'EUR'));

        $provider = $this->createProvider([$metalSource], $this->createStub(StockRepository::class));
        $provider->initStock($stock);

        $this->assertSame(3.08, $stock->getCurrentPrice());
        $this->assertSame(3.07, $stock->getLastDayPrice());
    }

    public function testSetLastDayPricesAndUpdateStocksHistoryDelegateToSource(): void
    {
        $stock = (new Stock())
            ->setName('Gallium')
            ->setSymbols(['metal:gallium'])
            ->setCurrency('EUR');

        $prevDate = new \DateTime('2026-12-14');
        $latestDate = new \DateTime('2026-12-16');

        $metalSource = $this->createMock(PriceSourceInterface::class);
        $metalSource->method('supports')->willReturn(true);
        $metalSource->expects($this->once())
            ->method('getLastDayPrice')
            ->with('metal:gallium')
            ->willReturn(new HistoricalPrice($prevDate, 3.07, 'EUR'));
        $metalSource->expects($this->once())
            ->method('getHistoricalPrices')
            ->willReturn([
                new HistoricalPrice($prevDate, 3.07, 'EUR'),
                new HistoricalPrice($latestDate, 3.08, 'EUR'),
            ]);

        $stockRepo = $this->createStub(StockRepository::class);
        $stockRepo->method('findAll')->willReturn([$stock]);

        $historyRepo = $this->createMock(StockHistoryRepository::class);
        $historyRepo->expects($this->exactly(2))
            ->method('insertOrUpdate')
            ->with($this->isInstanceOf(StockHistory::class));

        $provider = $this->createProvider([$metalSource], $stockRepo, stockHistoryRepo: $historyRepo);
        $provider->setLastDayPrices();
        $provider->updateStocksHistory();

        $this->assertSame(3.07, $stock->getLastDayPrice());
        $this->assertSame($prevDate, $stock->getLastDayPriceTime());
    }
}
