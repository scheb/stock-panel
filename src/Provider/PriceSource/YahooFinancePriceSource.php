<?php

declare(strict_types=1);

namespace App\Provider\PriceSource;

use App\Entity\RecentPrice;
use Scheb\YahooFinanceApi\ApiClient;
use Scheb\YahooFinanceApi\Exception\ApiException;
use Scheb\YahooFinanceApi\Results\HistoricalData;
use Scheb\YahooFinanceApi\Results\Quote;

class YahooFinancePriceSource implements PriceSourceInterface
{
    private const int FETCH_QUOTES_MAX_TRIES = 3;

    public function __construct(
        private readonly ApiClient $api,
    ) {
    }

    public function supports(string $symbol): bool
    {
        return true;
    }

    public function getRecentPrices(array $symbols): array
    {
        $quotes = $this->fetchQuotes($symbols);
        $prices = [];
        foreach ($symbols as $symbol) {
            if (!isset($quotes[$symbol])) {
                continue;
            }

            $recentPrice = RecentPrice::fromQuote($quotes[$symbol]);
            if (null !== $recentPrice) {
                $prices[$symbol] = $recentPrice;
            }
        }

        return $prices;
    }

    public function getLastDayPrice(string $symbol): ?HistoricalPrice
    {
        $startDate = new \DateTime('-7 days');
        $endDate = new \DateTime('today');

        $historicalData = $this->api->getHistoricalQuoteData($symbol, ApiClient::INTERVAL_1_DAY, $startDate, $endDate);
        if (!$historicalData) {
            return null;
        }

        /** @var HistoricalData $lastDayValues */
        $lastDayValues = array_pop($historicalData);
        $quote = $this->api->getQuote($symbol);
        $lastDayPrice = $lastDayValues->getAdjClose() ?? $lastDayValues->getClose();
        if (null === $quote || null === $lastDayPrice || null === $quote->getCurrency()) {
            return null;
        }

        return new HistoricalPrice(
            date: $lastDayValues->getDate(),
            price: $lastDayPrice,
            currency: $quote->getCurrency(),
        );
    }

    public function getHistoricalPrices(string $symbol, \DateTimeInterface $endDate): array
    {
        $quote = $this->api->getQuote($symbol);
        if (null === $quote || null === $quote->getCurrency()) {
            return [];
        }

        $startDate = new \DateTime('-14 days');
        $historicalDataPoints = $this->api->getHistoricalQuoteData($symbol, ApiClient::INTERVAL_1_DAY, $startDate, $endDate);
        $history = [];
        foreach ($historicalDataPoints as $historicalData) {
            $price = $historicalData->getAdjClose() ?? $historicalData->getClose();
            if ($price <= 0) {
                continue;
            }

            $history[] = new HistoricalPrice(
                date: $historicalData->getDate(),
                price: $price,
                currency: $quote->getCurrency(),
            );
        }

        return $history;
    }

    public function usesAuthoritativeLastDayPrice(): bool
    {
        return false;
    }

    /**
     * @param string[] $symbols
     * @return array<string, Quote> Indexed by symbol
     */
    private function fetchQuotes(array $symbols, int $try = 0): array
    {
        if (!$symbols) {
            return [];
        }

        try {
            $quotesIndex = [];
            $quotes = $this->api->getQuotes($symbols);
            foreach ($quotes as $quote) {
                $quotesIndex[$quote->getSymbol()] = $quote;
            }
            return $quotesIndex;
        } catch (ApiException) {
            // Retry if the query fails
            if ($try < self::FETCH_QUOTES_MAX_TRIES) {
                return $this->fetchQuotes($symbols, $try + 1);
            }
        }

        return [];
    }
}
