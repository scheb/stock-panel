<?php

declare(strict_types=1);

namespace App\Provider\PriceSource;

use App\Entity\RecentPrice;

interface PriceSourceInterface
{
    public function supports(string $symbol): bool;

    /**
     * @param string[] $symbols
     * @return array<string, RecentPrice> Indexed by symbol
     */
    public function getRecentPrices(array $symbols): array;

    public function getLastDayPrice(string $symbol): ?HistoricalPrice;

    /**
     * @return list<HistoricalPrice>
     */
    public function getHistoricalPrices(string $symbol, \DateTimeInterface $endDate): array;

    /**
     * When true, updateStocks() / initStock() populate lastDayPrice directly
     * from getLastDayPrice() instead of using day-rollover logic.
     */
    public function usesAuthoritativeLastDayPrice(): bool;
}
