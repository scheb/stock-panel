<?php

declare(strict_types=1);

namespace App\Sync;

use App\Entity\Stock;
use App\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;

class PortfolioSynchronizer
{
    public function __construct(
        private readonly StockRepository $stockRepository,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * @param CsvPosition[] $positions
     * @return SyncChange[] Only created and updated positions
     */
    public function sync(array $positions): array
    {
        $stocksByIsin = [];
        foreach ($this->stockRepository->getAll() as $stock) {
            $isin = $stock->getIsin();
            if (null !== $isin && '' !== $isin) {
                $stocksByIsin[strtoupper($isin)] = $stock;
            }
        }

        $changes = [];

        foreach ($positions as $position) {
            $isin = strtoupper($position->isin);

            if (isset($stocksByIsin[$isin])) {
                $stock = $stocksByIsin[$isin];
                $oldQuantity = $stock->getQuantity();
                $oldInitialPrice = $stock->getInitialPrice();
                $oldCurrency = $stock->getCurrency();

                $quantityChanged = !$this->floatsEqual($oldQuantity, $position->quantity);
                $initialPriceChanged = !$this->floatsEqual($oldInitialPrice, $position->initialPrice);
                $currencyChanged = $oldCurrency !== $position->currency;

                if (!$quantityChanged && !$initialPriceChanged && !$currencyChanged) {
                    continue;
                }

                $stock->setQuantity($position->quantity);
                $stock->setInitialPrice($position->initialPrice);
                $stock->setCurrency($position->currency);
                $this->em->persist($stock);

                $changes[] = new SyncChange(
                    status: SyncChange::STATUS_UPDATED,
                    stock: $stock,
                    oldQuantity: $oldQuantity,
                    newQuantity: $position->quantity,
                    oldInitialPrice: $oldInitialPrice,
                    newInitialPrice: $position->initialPrice,
                    oldCurrency: $oldCurrency,
                    newCurrency: $position->currency,
                );
                continue;
            }

            $stock = new Stock();
            $stock->setIsin($isin);
            $stock->setName(mb_substr($position->name, 0, 50));
            $stock->setSymbols([]);
            $stock->setQuantity($position->quantity);
            $stock->setInitialPrice($position->initialPrice);
            $stock->setCurrency($position->currency);

            $this->em->persist($stock);
            $stocksByIsin[$isin] = $stock;

            $changes[] = new SyncChange(
                status: SyncChange::STATUS_CREATED,
                stock: $stock,
                oldQuantity: null,
                newQuantity: $position->quantity,
                oldInitialPrice: null,
                newInitialPrice: $position->initialPrice,
                oldCurrency: null,
                newCurrency: $position->currency,
            );
        }

        if ($changes) {
            $this->em->flush();
        }

        return $changes;
    }

    private function floatsEqual(?float $a, float $b): bool
    {
        if (null === $a) {
            return false;
        }

        return round($a, 6) === round($b, 6);
    }
}
