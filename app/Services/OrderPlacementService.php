<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\ItemDetail;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrderPlacementService
{
    public function __construct(private InventoryStockService $stock, private BusinessAlertService $alerts) {}

    /** Called inside the checkout transaction, after locking its owner and idempotency record. */
    public function place(Customer $customer, Collection $quantities, array $review, array $attributes): object
    {
        if (! $customer->is_active || $quantities->isEmpty()) {
            throw ValidationException::withMessages(['cart' => 'An active customer and at least one item are required.']);
        }

        $items = ItemDetail::query()->whereKey($quantities->keys()->all())
            ->whereHas('brand')->whereHas('product')->whereHas('model')
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        $reviewed = collect($review)->keyBy('item_id');
        if ($reviewed->count() !== $quantities->count()) {
            throw ValidationException::withMessages(['cart' => 'The selection changed. Review your order again.']);
        }
        foreach ($quantities as $id => $quantity) {
            $item = $items->get($id);
            if (! $this->stock->hasAvailable($item, (int) $quantity)) {
                throw ValidationException::withMessages(['stock' => $item ? 'Insufficient stock for '.$item->name.'.' : 'This item is no longer available.']);
            }
            $line = $reviewed->get($id);
            if (! $line || (int) $line['quantity'] !== (int) $quantity
                || round((float) $line['unit_price'] * 100) !== round((float) $item->sell_price * 100)) {
                throw ValidationException::withMessages(['cart' => 'The items or prices changed. Review the latest selection before placing the order.']);
            }
        }

        $orderId = DB::table('admin_orders')->insertGetId([
            ...$attributes,
            'status' => ($attributes['payment_preference'] ?? null) === 'online' ? 'pending_payment' : 'placed',
            'customer_id' => $customer->id,
            'customer_name' => $customer->business_name ?: $customer->name,
            'created_at' => now('UTC'),
        ]);
        foreach ($quantities as $id => $quantity) {
            $item = $items->get($id);
            if (! $this->stock->deduct($item->id, (int) $quantity)) {
                throw ValidationException::withMessages(['stock' => 'Insufficient stock for '.$item->name.'.']);
            }
            DB::table('admin_order_items')->insert([
                'order_id' => $orderId, 'item_id' => $id, 'name' => $item->name,
                'sku' => $item->sku, 'unit_price' => $item->sell_price, 'quantity' => $quantity,
            ]);
        }
        if (($attributes['payment_preference'] ?? null) !== 'online') {
            $this->alerts->orderPlaced($customer, $orderId);
        }

        return DB::table('admin_orders')->find($orderId);
    }
}
