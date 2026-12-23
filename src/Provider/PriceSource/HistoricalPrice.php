<?php

declare(strict_types=1);

namespace App\Provider\PriceSource;

final readonly class HistoricalPrice
{
    public function __construct(
        public \DateTime $date,
        public float $price,
        public string $currency,
    ) {
    }
}
