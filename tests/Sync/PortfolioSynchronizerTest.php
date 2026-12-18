<?php

declare(strict_types=1);

namespace App\Tests\Sync;

use App\Entity\Stock;
use App\Repository\StockRepository;
use App\Sync\CsvPosition;
use App\Sync\PortfolioSynchronizer;
use App\Sync\SyncChange;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;

class PortfolioSynchronizerTest extends TestCase
{
    private StockRepository&MockObject $stockRepository;
    private EntityManagerInterface&MockObject $em;
    private PortfolioSynchronizer $synchronizer;

    protected function setUp(): void
    {
        $this->stockRepository = $this->createMock(StockRepository::class);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->synchronizer = new PortfolioSynchronizer($this->stockRepository, $this->em);
    }

    public function testSyncUpdatesCreatesAndSkipsUnchanged(): void
    {
        $updatedStock = (new Stock())
            ->setName('Airbus')
            ->setIsin('NL0000235190')
            ->setSymbols(['AIR.DE'])
            ->setQuantity(2.0)
            ->setInitialPrice(140.0)
            ->setCurrency('USD');

        $unchangedStock = (new Stock())
            ->setName('Apple')
            ->setIsin('US0378331005')
            ->setSymbols(['AAPL'])
            ->setQuantity(3.0)
            ->setInitialPrice(28.7324)
            ->setCurrency('EUR');

        $untouchedStock = (new Stock())
            ->setName('Watchlist Item')
            ->setIsin('DE0000000001')
            ->setSymbols(['WL.DE'])
            ->setQuantity(null)
            ->setInitialPrice(null)
            ->setCurrency('EUR');

        $this->stockRepository
            ->method('getAll')
            ->willReturn([$updatedStock, $unchangedStock, $untouchedStock]);

        $this->em->expects(self::once())->method('flush');
        $this->em->expects(self::exactly(2))->method('persist');

        $longName = str_repeat('A', 60);
        $changes = $this->synchronizer->sync([
            new CsvPosition('NL0000235190', 'AIRBUS SE', 5.0, 156.169, 'EUR'),
            new CsvPosition('US0378331005', 'APPLE INC.', 3.0, 28.7324, 'EUR'),
            new CsvPosition('US9999999999', $longName, 1.0, 42.5, 'EUR'),
        ]);

        self::assertCount(2, $changes);

        // First change: updated Airbus
        self::assertSame(SyncChange::STATUS_UPDATED, $changes[0]->status);
        self::assertSame($updatedStock, $changes[0]->stock);
        self::assertSame(2.0, $changes[0]->oldQuantity);
        self::assertSame(5.0, $changes[0]->newQuantity);
        self::assertSame(140.0, $changes[0]->oldInitialPrice);
        self::assertSame(156.169, $changes[0]->newInitialPrice);
        self::assertSame('USD', $changes[0]->oldCurrency);
        self::assertSame('EUR', $changes[0]->newCurrency);

        self::assertSame(5.0, $updatedStock->getQuantity());
        self::assertSame(156.169, $updatedStock->getInitialPrice());
        self::assertSame('EUR', $updatedStock->getCurrency());

        // Second change: created new stock with empty symbols and truncated name
        self::assertSame(SyncChange::STATUS_CREATED, $changes[1]->status);
        self::assertSame('US9999999999', $changes[1]->stock->getIsin());
        self::assertSame(50, mb_strlen($changes[1]->stock->getName()));
        self::assertSame([], $changes[1]->stock->getSymbols());
        self::assertSame(1.0, $changes[1]->stock->getQuantity());
        self::assertSame(42.5, $changes[1]->stock->getInitialPrice());
        self::assertSame('EUR', $changes[1]->stock->getCurrency());

        // Untouched stock remains unchanged
        self::assertNull($untouchedStock->getQuantity());
    }

    public function testSyncDoesNotFlushWhenNoChanges(): void
    {
        $stock = (new Stock())
            ->setName('Apple')
            ->setIsin('US0378331005')
            ->setSymbols(['AAPL'])
            ->setQuantity(3.0)
            ->setInitialPrice(28.7324)
            ->setCurrency('EUR');

        $this->stockRepository
            ->method('getAll')
            ->willReturn([$stock]);

        $this->em->expects(self::never())->method('persist');
        $this->em->expects(self::never())->method('flush');

        $changes = $this->synchronizer->sync([
            new CsvPosition('US0378331005', 'APPLE INC.', 3.0, 28.7324, 'EUR'),
        ]);

        self::assertSame([], $changes);
    }
}
