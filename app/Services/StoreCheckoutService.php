<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class StoreCheckoutService
{
    public function __construct(private OrderPlacementService $placement) {}

    public function checkout(array $data, User $user): object
    {
        abort_unless($user->canShop(), 403, 'Sign in with an active customer account.');
        $data['user_id'] = $user->id;
        $requestId = strtolower($data['request_id']);
        unset($data['request_id']);
        $data['lines'] = collect($data['lines'])->sortBy('item_id')->values()->all();
        ksort($data['customer']);
        $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
        $existing = DB::table('store_checkouts')->where('request_id', $requestId)->first();
        if ($existing) {
            return $this->replay($existing, $hash);
        }

        try {
            return DB::transaction(function () use ($data, $requestId, $hash, $user): object {
                DB::table('store_checkouts')->insert([
                    'request_id' => $requestId, 'payload_hash' => $hash, 'created_at' => now('UTC'),
                ]);
                $details = $data['customer'];
                $customer = $user->customer()->lockForUpdate()->first();
                abort_unless($customer?->is_active, 403);
                // The submitted delivery contact belongs to this order, not to the customer's account profile.
                $contact = clone $customer;
                $contact->fill($details);
                $order = $this->placement->place($contact, collect($data['lines'])->pluck('quantity', 'item_id'), $data['lines'], [
                    'user_id' => $user->id, 'request_id' => $requestId, 'source' => 'website',
                    'order_mode' => $data['order_mode'], 'payment_preference' => $data['payment_preference'],
                    'delivery_address' => json_encode($details, JSON_THROW_ON_ERROR),
                ]);
                DB::table('store_checkouts')->where('request_id', $requestId)->update(['order_id' => $order->id]);
                if ($data['order_mode'] === 'cart') {
                    DB::table('customer_cart_items')->where('customer_id', $customer->id)->delete();
                }

                return $order;
            }, 3);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = DB::table('store_checkouts')->where('request_id', $requestId)->first();
            if (! $existing) {
                throw $exception;
            }

            return $this->replay($existing, $hash);
        }
    }

    private function replay(object $checkout, string $hash): object
    {
        abort_unless(hash_equals($checkout->payload_hash, $hash), 409, 'This checkout request was already used with different details.');
        $order = DB::table('admin_orders')->find($checkout->order_id);
        abort_unless($order, 409, 'Checkout is still processing. Retry the same request.');

        return $order;
    }
}
