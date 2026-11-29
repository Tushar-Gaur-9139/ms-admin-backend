<?php

namespace App\Services;

use App\Models\ItemDetail;
use InvalidArgumentException;

class InventoryStockService
{
    public const QUANTITY_LIMIT = 4294967295;

    public function hasAvailable(?ItemDetail $item, int $quantity): bool
    {
        return $quantity > 0 && $item !== null && $item->status && $item->quantity >= $quantity;
    }

    /** Include this call in the same transaction as the order or issue record. */
    public function deduct(int $itemId, int $quantity): bool
    {
        $this->validateQuantity($quantity);

        return ItemDetail::query()->whereKey($itemId)
            ->where('status', true)
            ->where('quantity', '>=', $quantity)
            ->decrement('quantity', $quantity) === 1;
    }

    public function receive(int $itemId, int $quantity): bool
    {
        $this->validateQuantity($quantity);

        return ItemDetail::query()->whereKey($itemId)
            ->where('quantity', '<=', self::QUANTITY_LIMIT - $quantity)
            ->increment('quantity', $quantity) === 1;
    }

    private function validateQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > self::QUANTITY_LIMIT) {
            throw new InvalidArgumentException('Stock movement quantity is outside the allowed range.');
        }
    }
}
