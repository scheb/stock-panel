<?php

declare(strict_types=1);

namespace App\Provider\NobleBc;

use App\Entity\Exchange;
use App\Entity\RecentPrice;
use App\Entity\Stock;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;

class NobleBcApi
{
    public const string SYMBOL_PREFIX = 'metal:';
    public const string CURRENCY = 'EUR';
    public const float PRICE_FACTOR = 0.726650615;

    private const string PAGE_URL = 'https://noble-bc.de/rohstoffe/';
    private const string CACHE_KEY = 'noble_bc_metal_prices';
    private const string CACHE_TIMEZONE = 'Europe/Berlin';
    private const int CACHE_EXPIRE_HOUR = 12;

    /** @var array<string, list<NobleBcPricePoint>>|null */
    private ?array $cachedPrices = null;

    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly NobleBcCsvParser $csvParser,
        private readonly CacheItemPoolInterface $cache,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function isMetalSymbol(string $symbol): bool
    {
        return str_starts_with(strtolower($symbol), self::SYMBOL_PREFIX);
    }

    public static function extractMetalName(string $symbol): string
    {
        return strtolower(substr($symbol, strlen(self::SYMBOL_PREFIX)));
    }

    public function getRecentPrice(string $symbol): ?RecentPrice
    {
        $points = $this->getMetalPrices($symbol);
        if (!$points) {
            return null;
        }

        $latest = $points[array_key_last($points)];
        $previous = count($points) >= 2 ? $points[count($points) - 2] : null;

        $priceLow = null !== $previous ? min($previous->price, $latest->price) : $latest->price;
        $priceHigh = null !== $previous ? max($previous->price, $latest->price) : $latest->price;
        $change = null !== $previous ? $latest->price - $previous->price : 0.0;

        return new RecentPrice(
            Stock::PRICE_TYPE_REGULAR_MARKET,
            Exchange::NOBLE_BC->value,
            $symbol,
            $latest->price,
            $priceLow,
            $priceHigh,
            self::CURRENCY,
            $change,
            $latest->date,
        );
    }

    public function getPreviousPrice(string $symbol): ?NobleBcPricePoint
    {
        $points = $this->getMetalPrices($symbol);
        if (count($points) < 2) {
            return null;
        }

        return $points[count($points) - 2];
    }

    /**
     * @return list<NobleBcPricePoint>
     */
    public function getHistoricalPrices(string $symbol, \DateTimeInterface $startDate, \DateTimeInterface $endDate): array
    {
        $points = $this->getMetalPrices($symbol);
        if (!$points) {
            return [];
        }

        return array_values(array_filter(
            $points,
            static fn (NobleBcPricePoint $point): bool => $point->date >= $startDate && $point->date <= $endDate,
        ));
    }

    public function getNextCacheExpiration(?\DateTimeImmutable $now = null): \DateTimeImmutable
    {
        $timezone = new \DateTimeZone(self::CACHE_TIMEZONE);
        $current = ($now ?? new \DateTimeImmutable('now', $timezone))->setTimezone($timezone);
        $expiration = $current->setTime(self::CACHE_EXPIRE_HOUR, 0, 0);

        if ($current >= $expiration) {
            $expiration = $expiration->modify('+1 day');
        }

        return $expiration;
    }

    /**
     * @return list<NobleBcPricePoint>
     */
    private function getMetalPrices(string $symbol): array
    {
        if (!self::isMetalSymbol($symbol)) {
            return [];
        }

        $metalName = self::extractMetalName($symbol);
        $allPrices = $this->loadAllPrices();

        return $allPrices[$metalName] ?? [];
    }

    /**
     * @return array<string, list<NobleBcPricePoint>>
     */
    private function loadAllPrices(): array
    {
        if (null !== $this->cachedPrices) {
            return $this->cachedPrices;
        }

        $cacheItem = $this->cache->getItem(self::CACHE_KEY);
        if ($cacheItem->isHit()) {
            /** @var array<string, list<NobleBcPricePoint>> $cached */
            $cached = $cacheItem->get();
            $this->cachedPrices = $cached;
            return $this->cachedPrices;
        }

        try {
            $html = (string) $this->httpClient->request('GET', self::PAGE_URL)->getBody();
            $csvUrl = $this->csvParser->extractCsvUrl($html);
            $csvContent = (string) $this->httpClient->request('GET', $csvUrl)->getBody();
            $prices = $this->csvParser->parse($csvContent, self::PRICE_FACTOR);

            $cacheItem->set($prices);
            $cacheItem->expiresAt($this->getNextCacheExpiration());
            $this->cache->save($cacheItem);

            $this->cachedPrices = $prices;
            return $prices;
        } catch (GuzzleException|\RuntimeException $e) {
            $this->logger->error('Failed to fetch Noble BC metal prices: {message}', [
                'message' => $e->getMessage(),
                'exception' => $e,
            ]);

            $this->cachedPrices = [];
            return [];
        }
    }
}
