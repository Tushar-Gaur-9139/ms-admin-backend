<?php

namespace App\Services;

use App\Models\ItemDetail;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class InventoryStockService
{
    public const QUANTITY_LIMIT = 4294967295;

    public function __construct(private BusinessAlertService $alerts) {}

    public function hasAvailable(?ItemDetail $item, int $quantity): bool
    {
        return $quantity > 0 && $item !== null && $item->status && $item->quantity >= $quantity;
    }

    /** Include this call in the same transaction as the order or issue record. */
    public function deduct(int $itemId, int $quantity): bool
    {
        $this->validateQuantity($quantity);

        return DB::transaction(function () use ($itemId, $quantity): bool {
            $item = ItemDetail::query()->lockForUpdate()->find($itemId);
            if (! $item || ! $this->hasAvailable($item, $quantity)) {
                return false;
            }

            $wasLow = $this->isLow($item);
            $item->decrement('quantity', $quantity);
            $this->notifyIfNewlyLow($item, $wasLow);

            return true;
        }, 3);
    }

    public function receive(int $itemId, int $quantity): bool
    {
        $this->validateQuantity($quantity);

        return ItemDetail::query()->whereKey($itemId)
            ->where('quantity', '<=', self::QUANTITY_LIMIT - $quantity)
            ->increment('quantity', $quantity) === 1;
    }

    public function isLow(ItemDetail $item): bool
    {
        return $item->status && $item->alert_quantity !== null && $item->quantity <= $item->alert_quantity;
    }

    public function notifyIfNewlyLow(ItemDetail $item, bool $wasLow = false): void
    {
        if (! $wasLow && $this->isLow($item)) {
            $this->alerts->lowStock($item);
        }
    }

    private function validateQuantity(int $quantity): void
    {
        if ($quantity < 1 || $quantity > self::QUANTITY_LIMIT) {
            throw new InvalidArgumentException('Stock movement quantity is outside the allowed range.');
        }
    }
}
