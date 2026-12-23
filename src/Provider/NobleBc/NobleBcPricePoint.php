<?php

declare(strict_types=1);

namespace App\Provider\NobleBc;

final readonly class NobleBcPricePoint
{
    public function __construct(
        public \DateTime $date,
        public float $price,
    ) {
    }
}
