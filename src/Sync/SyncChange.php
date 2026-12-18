<?php

declare(strict_types=1);

namespace App\Sync;

use App\Entity\Stock;

readonly class SyncChange
{
    public const string STATUS_CREATED = 'created';
    public const string STATUS_UPDATED = 'updated';

    public function __construct(
        public string $status,
        public Stock $stock,
        public ?float $oldQuantity,
        public float $newQuantity,
        public ?float $oldInitialPrice,
        public float $newInitialPrice,
        public ?string $oldCurrency,
        public string $newCurrency,
    ) {
    }

    public function isCreated(): bool
    {
        return self::STATUS_CREATED === $this->status;
    }

    public function hasQuantityChanged(): bool
    {
        return null === $this->oldQuantity || round($this->oldQuantity, 6) !== round($this->newQuantity, 6);
    }

    public function hasInitialPriceChanged(): bool
    {
        return null === $this->oldInitialPrice || round($this->oldInitialPrice, 6) !== round($this->newInitialPrice, 6);
    }

    public function hasCurrencyChanged(): bool
    {
        return null === $this->oldCurrency || $this->oldCurrency !== $this->newCurrency;
    }
}
