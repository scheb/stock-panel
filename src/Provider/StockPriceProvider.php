<?php

namespace App\Provider;

use App\Entity\Exchange;
use App\Entity\RecentPrice;
use App\Entity\Stock;
use App\Entity\StockHistory;
use App\Provider\PriceSource\PriceSourceInterface;
use App\Repository\StockHistoryRepository;
use App\Repository\StockRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Scheb\YahooFinanceApi\ApiClient;

class StockPriceProvider
{
    private const int UPDATE_PERIOD_MINUTES = 5;

    private const string ETFS_CATEGORY = 'ETFs';
    private const string DEFAULT_CATEGORY = 'Sonstige';
    private const string FAVOURITES_CATEGORY = '⭐ Favoriten';
    private const string WATCHLIST_CATEGORY = '👀 Watchlist';

    private array $exchangeRates = [];

    private readonly StockRepository $stockRepo;

    /**
     * @param list<PriceSourceInterface> $priceSources Ordered list of price sources (first matching wins)
     */
    public function __construct(
        private readonly EntityManagerInterface   $em,
        private readonly ApiClient                $api,
        private readonly array                    $priceSources,
        private readonly EventDispatcherInterface $eventDispatcher,
        private readonly StockHistoryRepository $stockHistoryRepository,
        private readonly LoggerInterface $logger,
    ) {
        $this->stockRepo = $em->getRepository(Stock::class);
    }

    /**
     * @return Stock[]
     */
    public function getStocks(): array
    {
        return $this->stockRepo->getAll();
    }

    /**
     * @return Stock[][]
     */
    public function getCategorizedStocks(): array
    {
        $categories = [];
        $favourites = [];
        $watchlist = [];
        $uncategorized = [];
        $etfs = [];
        $stocks = $this->getStocks();
        foreach ($stocks as $stock) {
            if ($stock->isFavourite()) {
                $favourites[] = $stock;
                continue;
            }

            if (!$stock->getQuantity()) {
                $watchlist[] = $stock;
                continue;
            }

            $category = $stock->getCategory();
            if (!$category) {
                $uncategorized[] = $stock;
                continue;
            }

            if (self::ETFS_CATEGORY === $category) {
                $etfs[] = $stock;
                continue;
            }

            if (!isset($categories[$category])) {
                $categories[$category] = [];
            }

            $categories[$category][] = $stock;
        }

        $all = [];
        if ($favourites) {
            $all[self::FAVOURITES_CATEGORY] = $favourites;
        }
        ksort($categories);
        $all = array_merge($all, $categories);
        if ($uncategorized) {
            $all[self::DEFAULT_CATEGORY] = $uncategorized;
        }
        if ($etfs) {
            $all[self::ETFS_CATEGORY] = $etfs;
        }
        if ($watchlist) {
            $all[self::WATCHLIST_CATEGORY] = $watchlist;
        }

        return $all;
    }

    public function initStock(Stock $stock): Stock
    {
        $symbols = $stock->getSymbols();
        $recentPrices = $this->fetchRecentPrices($symbols);
        $mostRecentPrice = $this->getMostRecentPrice($symbols, $recentPrices);
        if ($mostRecentPrice) {
            $this->updateStockPrice($stock, $mostRecentPrice);
            $source = $this->resolveSource($mostRecentPrice->symbol);
            if ($source && $source->usesAuthoritativeLastDayPrice()) {
                $this->applySourceLastDayPrice($stock, $source, $mostRecentPrice->symbol);
            }
        }

        return $stock;
    }

    public function updateStocks(): void
    {
        $stocks = $this->getStocks();
        $allSymbols = $stocks ? array_merge(...array_map(fn (Stock $stock): array => $stock->getSymbols(), $stocks)) : [];
        $recentPrices = $this->fetchRecentPrices($allSymbols);
        foreach ($stocks as $stock) {
            $mostRecentPrice = $this->getMostRecentPrice($stock->getSymbols(), $recentPrices);
            if (!$mostRecentPrice) {
                continue;
            }

            $source = $this->resolveSource($mostRecentPrice->symbol);
            if ($source && $source->usesAuthoritativeLastDayPrice()) {
                $this->applySourceLastDayPrice($stock, $source, $mostRecentPrice->symbol);
            } elseif (
                null === $stock->getCurrentPriceTime()
                || $stock->getCurrentPriceTime()->format('Y-m-d') < date('Y-m-d')
                || $stock->getCurrentPriceTime()->format('Y-m-d') < $mostRecentPrice->time->format('Y-m-d')
            ) {
                // Remember previous day's price
                $stock->setLastDayPrice($stock->getCurrentPrice());
                $stock->setLastDayPriceTime($stock->getCurrentPriceTime());
            }

            // Update current price
            $this->updateStockPrice($stock, $mostRecentPrice);
            $this->em->persist($stock);
        }
        $this->em->flush();

        $this->eventDispatcher->dispatch(new StockUpdateEvent());
    }

    /**
     * @param string[] $symbols
     * @return array<string, RecentPrice>
     */
    private function fetchRecentPrices(array $symbols): array
    {
        if (!$symbols) {
            return [];
        }

        $grouped = [];
        $sourcesById = [];
        foreach ($symbols as $symbol) {
            $source = $this->resolveSource($symbol);
            if (null === $source) {
                continue;
            }

            $sourceId = spl_object_id($source);
            $sourcesById[$sourceId] = $source;
            $grouped[$sourceId][] = $symbol;
        }

        $recentPrices = [];
        foreach ($grouped as $sourceId => $groupSymbols) {
            $prices = $sourcesById[$sourceId]->getRecentPrices($groupSymbols);
            foreach ($prices as $symbol => $recentPrice) {
                $recentPrices[$symbol] = $recentPrice;
            }
        }

        return $recentPrices;
    }

    private function resolveSource(string $symbol): ?PriceSourceInterface
    {
        foreach ($this->priceSources as $source) {
            if ($source->supports($symbol)) {
                return $source;
            }
        }

        return null;
    }

    /**
     * @param string[] $symbols
     * @param array<string, RecentPrice> $recentPrices
     */
    private function getMostRecentPrice(array $symbols, array $recentPrices): ?RecentPrice
    {
        $mostRecentPriceTime = null;
        $mostRecentPrice = null;
        foreach ($symbols as $symbol) {
            if (!isset($recentPrices[$symbol])) {
                continue; // Ignore unknown symbols
            }

            $recentPrice = $recentPrices[$symbol];
            if (!$mostRecentPriceTime || $recentPrice->time > $mostRecentPriceTime) {
                $mostRecentPrice = $recentPrice;
                $mostRecentPriceTime = $recentPrice->time;
            }
        }

        return $mostRecentPrice;
    }

    private function applySourceLastDayPrice(Stock $stock, PriceSourceInterface $source, string $symbol): bool
    {
        $lastDayPricePoint = $source->getLastDayPrice($symbol);
        if (null === $lastDayPricePoint) {
            return false;
        }

        $price = $lastDayPricePoint->price;
        $stockCurrency = $stock->getCurrency();
        if ($stockCurrency !== $lastDayPricePoint->currency) {
            try {
                $price = $this->convertPrice($price, $lastDayPricePoint->currency, $stockCurrency);
            } catch (\UnexpectedValueException) {
                return false; // Could not determine exchange rate
            }
        }

        $stock->setLastDayPrice($price);
        $stock->setLastDayPriceTime($lastDayPricePoint->date);
        return true;
    }

    public function hasToUpdate(): bool
    {
        $timeout = new \DateTime("-" . self::UPDATE_PERIOD_MINUTES . " minutes");
        return $this->stockRepo->getLastUpdate() < $timeout;
    }

    private function updateStockPrice(Stock $stock, RecentPrice $mostRecentPrice): void
    {
        try {
            $exchange = Exchange::from($mostRecentPrice->exchange);
        } catch (\ValueError) {
            $exchange = null;
            $this->logger->error('Could not map exchange "{exchange}" for symbol "{symbol}".', [
                'exchange' => $mostRecentPrice->exchange,
                'symbol' => $mostRecentPrice->symbol,
            ]);
        }

        // Currency conversion
        $stockCurrency = $stock->getCurrency();
        if ($stockCurrency !== $mostRecentPrice->currency) {
            try {
                $mostRecentPrice->price = $this->convertPrice($mostRecentPrice->price, $mostRecentPrice->currency, $stockCurrency);
                $mostRecentPrice->priceLow = $this->convertPrice($mostRecentPrice->priceLow, $mostRecentPrice->currency, $stockCurrency);
                $mostRecentPrice->priceHigh = $this->convertPrice($mostRecentPrice->priceHigh, $mostRecentPrice->currency, $stockCurrency);
                $mostRecentPrice->change = $this->convertPrice($mostRecentPrice->change, $mostRecentPrice->currency, $stockCurrency);
            } catch (\UnexpectedValueException) {
                return; // Could not determine exchange rate
            }
        }

        $stock
            ->setCurrentPrice($mostRecentPrice->price)
            ->setCurrentPriceTime($mostRecentPrice->time)
            ->setCurrentPriceMarket($mostRecentPrice->market)
            ->setCurrentPriceExchange($exchange)
            ->setCurrentPriceSymbol($mostRecentPrice->symbol)
            ->setCurrentChange($mostRecentPrice->change)
            ->setUpdatedAt(new \DateTime());

        // Dynamic threshold
        if (null !== $stock->getAlertDynamicThresholdPercent() && null !== $stock->getAlertComparator()) {
            if (Stock::COMPARATOR_ABOVE === $stock->getAlertComparator()) {
                $newThreshold = $mostRecentPrice->priceLow * (1 + abs($stock->getAlertDynamicThresholdPercent()) / 100);
                $stock->setAlertThreshold(min(array_filter([$newThreshold, $stock->getAlertThreshold()])));
            } elseif (Stock::COMPARATOR_BELOW === $stock->getAlertComparator()) {
                $newThreshold = $mostRecentPrice->priceHigh * (1 - abs($stock->getAlertDynamicThresholdPercent()) / 100);
                $stock->setAlertThreshold(max(array_filter([$newThreshold, $stock->getAlertThreshold()])));
            }
        }
    }

    public function convertPrice(float $price, string $fromCurrency, string $toCurrency): ?float
    {
        return $price * $this->getExchangeRate($fromCurrency, $toCurrency);
    }

    private function getExchangeRate(string $fromCurrency, string $toCurrency): float
    {
        if (!isset($this->exchangeRates[$fromCurrency.':'.$toCurrency])) {
            $quote = $this->api->getExchangeRate($fromCurrency, $toCurrency);
            if (null === $quote) {
                throw new \UnexpectedValueException("Could not find exchange rate for $fromCurrency $toCurrency");
            }

            $recentPrice = RecentPrice::fromQuote($quote);
            if (null === $recentPrice) {
                throw new \UnexpectedValueException("Could not find exchange rate for $fromCurrency $toCurrency");
            }

            $this->exchangeRates[$fromCurrency.':'.$toCurrency] = $recentPrice->price;
        }

        return $this->exchangeRates[$fromCurrency.':'.$toCurrency];
    }

    public function setLastDayPrices(): void
    {
        $stocks = $this->stockRepo->findAll();
        foreach ($stocks as $stock) {
            foreach ($stock->getSymbols() as $symbol) {
                $source = $this->resolveSource($symbol);
                if (null === $source) {
                    continue;
                }

                if ($this->applySourceLastDayPrice($stock, $source, $symbol)) {
                    $this->em->persist($stock);
                    break;
                }
            }
        }

        $this->em->flush();
    }

    public function updateStocksHistory(): void
    {
        $endDate = new \DateTime('today');

        $stocks = $this->stockRepo->findAll();
        foreach ($stocks as $stock) {
            $stockCurrency = $stock->getCurrency();
            foreach ($stock->getSymbols() as $symbol) {
                $source = $this->resolveSource($symbol);
                if (null === $source) {
                    continue;
                }

                foreach ($source->getHistoricalPrices($symbol, $endDate) as $point) {
                    $price = $point->price;
                    if ($stockCurrency !== $point->currency) {
                        try {
                            $price = $this->convertPrice($price, $point->currency, $stockCurrency);
                        } catch (\UnexpectedValueException) {
                            continue; // Could not determine exchange rate
                        }
                    }

                    $stockHistory = new StockHistory();
                    $stockHistory
                        ->setStock($stock)
                        ->setSymbol($symbol)
                        ->setDate($point->date)
                        ->setPrice($price);
                    $this->stockHistoryRepository->insertOrUpdate($stockHistory);
                }
            }
        }
    }
}
