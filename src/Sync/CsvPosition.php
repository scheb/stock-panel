<?php

declare(strict_types=1);

namespace App\Sync;

readonly class CsvPosition
{
    public function __construct(
        public string $isin,
        public string $name,
        public float $quantity,
        public float $initialPrice,
        public string $currency,
    ) {
    }
}
