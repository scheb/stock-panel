<?php

declare(strict_types=1);

namespace App\Provider\PriceSource;

use App\Provider\NobleBc\NobleBcApi;

class NobleBcPriceSource implements PriceSourceInterface
{
    public function __construct(
        private readonly NobleBcApi $nobleBcApi,
    ) {
    }

    public function supports(string $symbol): bool
    {
        return NobleBcApi::isMetalSymbol($symbol);
    }

    public function getRecentPrices(array $symbols): array
    {
        $prices = [];
        foreach ($symbols as $symbol) {
            $recentPrice = $this->nobleBcApi->getRecentPrice($symbol);
            if (null !== $recentPrice) {
                $prices[$symbol] = $recentPrice;
            }
        }

        return $prices;
    }

    public function getLastDayPrice(string $symbol): ?HistoricalPrice
    {
        $previous = $this->nobleBcApi->getPreviousPrice($symbol);
        if (null === $previous) {
            return null;
        }

        return new HistoricalPrice(
            date: $previous->date,
            price: $previous->price,
            currency: NobleBcApi::CURRENCY,
        );
    }

    public function getHistoricalPrices(string $symbol, \DateTimeInterface $endDate): array
    {
        $startDate = new \DateTime('-28 days');
        $pricePoints = $this->nobleBcApi->getHistoricalPrices($symbol, $startDate, $endDate);

        $history = [];
        foreach ($pricePoints as $point) {
            if ($point->price <= 0) {
                continue;
            }
            $history[] = new HistoricalPrice(
                date: $point->date,
                price: $point->price,
                currency: NobleBcApi::CURRENCY,
            );
        }

        return $history;
    }

    public function usesAuthoritativeLastDayPrice(): bool
    {
        return true;
    }
}
