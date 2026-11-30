<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\ItemDetail;
use App\Models\User;
use App\Services\BusinessAlertService;
use App\Services\InventoryStockService;
use App\Services\OrderPaymentService;
use App\Services\OrderTrackingService;
use App\Services\PaymentProofFiles;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminOrderController extends Controller
{
    public function __construct(private InventoryStockService $stock, private BusinessAlertService $alerts) {}

    public function cart(Request $request, Customer $customer): JsonResponse
    {
        $user = $this->authorizeOrders($request);

        return response()->json(['lines' => $this->cartLines($user, $customer)]);
    }

    public function adjustCart(Request $request, Customer $customer): JsonResponse
    {
        $user = $this->authorizeOrders($request);
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'min:1'],
            'change' => ['required', 'integer', 'in:-1,1'],
        ]);

        $lines = DB::transaction(function () use ($user, $customer, $data): Collection {
            $this->lockCartOwner($user, $customer);
            $cart = $this->cartQuery($user, $customer)->where('item_id', $data['item_id']);
            $quantity = max(0, (int) $cart->value('quantity') + (int) $data['change']);

            if ($data['change'] > 0) {
                $item = ItemDetail::query()->lockForUpdate()->find($data['item_id']);
                $this->checkStock($item, $quantity);
            }

            if ($quantity === 0) {
                $cart->delete();
            } else {
                DB::table('admin_cart_items')->updateOrInsert([
                    'user_id' => $user->id,
                    'customer_id' => $customer->id,
                    'item_id' => $data['item_id'],
                ], ['quantity' => $quantity]);
            }

            return $this->cartLines($user, $customer);
        }, 3);

        return response()->json(['lines' => $lines]);
    }

    public function removeCartItem(Request $request, Customer $customer, int $itemId): JsonResponse
    {
        $user = $this->authorizeOrders($request);

        $lines = DB::transaction(function () use ($user, $customer, $itemId): Collection {
            $this->lockCartOwner($user, $customer);
            $this->cartQuery($user, $customer)->where('item_id', $itemId)->delete();

            return $this->cartLines($user, $customer);
        }, 3);

        return response()->json(['lines' => $lines]);
    }

    public function checkout(Request $request, Customer $customer): JsonResponse
    {
        $user = $this->authorizeOrders($request);
        $data = $request->validate([
            'request_id' => ['required', 'uuid'],
            'item_id' => ['sometimes', 'required', 'integer', 'min:1'],
            'lines' => ['required', 'array', 'min:1'],
            'lines.*.item_id' => ['required', 'integer', 'min:1', 'distinct'],
            'lines.*.quantity' => ['required', 'integer', 'min:1', 'max:'.InventoryStockService::QUANTITY_LIMIT],
            'lines.*.unit_price' => ['required', 'numeric', 'min:0', 'max:99999999.99', 'decimal:0,2'],
        ]);

        $order = DB::transaction(function () use ($user, $customer, $data): object {
            $customer = $this->lockCartOwner($user, $customer);
            $orders = $this->ordersQuery($user, $customer);
            $existing = (clone $orders)->where('request_id', $data['request_id'])->first();

            if ($existing) {
                return $existing;
            }

            if (! $customer->is_active) {
                throw ValidationException::withMessages(['customer' => 'This customer is inactive.']);
            }

            $cart = $this->cartQuery($user, $customer);
            $quantities = isset($data['item_id'])
                ? collect([(int) $data['item_id'] => 1])
                : (clone $cart)->pluck('quantity', 'item_id');

            if ($quantities->isEmpty()) {
                throw ValidationException::withMessages(['cart' => 'Add an item before placing an order.']);
            }

            $items = ItemDetail::query()->whereKey($quantities->keys()->all())
                ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $reviewed = collect($data['lines'])->keyBy('item_id');

            foreach ($quantities as $id => $quantity) {
                $this->checkStock($items->get($id), (int) $quantity);
            }

            $matchesReview = $reviewed->count() === $quantities->count()
                && $quantities->every(function ($quantity, $id) use ($reviewed, $items): bool {
                    $line = $reviewed->get($id);

                    return $line && (int) $line['quantity'] === (int) $quantity
                        && round((float) $line['unit_price'], 2) === round((float) $items->get($id)->sell_price, 2);
                });

            if (! $matchesReview) {
                throw ValidationException::withMessages(['cart' => 'The items or prices changed. Review the latest selection before placing the order.']);
            }

            $orderId = DB::table('admin_orders')->insertGetId([
                'user_id' => $user->id,
                'customer_id' => $customer->id,
                'customer_name' => $customer->business_name ?: $customer->name,
                'request_id' => $data['request_id'],
                'order_mode' => isset($data['item_id']) ? 'buy_now' : 'cart',
                'created_at' => now('UTC'),
            ]);

            foreach ($quantities as $id => $quantity) {
                $item = $items->get($id);
                if (! $this->stock->deduct($item->id, (int) $quantity)) {
                    throw $this->stockUnavailable($item);
                }

                DB::table('admin_order_items')->insert([
                    'order_id' => $orderId,
                    'item_id' => $id,
                    'name' => $item->name,
                    'sku' => $item->sku,
                    'unit_price' => $item->sell_price,
                    'quantity' => $quantity,
                ]);
            }

            if (! isset($data['item_id'])) {
                $cart->delete();
            }

            $this->alerts->orderPlaced($customer, $orderId);

            return $orders->where('id', $orderId)->first();
        }, 3);

        return response()->json([
            'message' => 'Order placed successfully.',
            'order' => $order,
            'lines' => $this->cartLines($user, $customer),
        ]);
    }

    public function index(Request $request, Customer $customer, OrderTrackingService $tracking, OrderPaymentService $payments): JsonResponse
    {
        $this->authorizeOrders($request);
        $orders = DB::table('admin_orders')->where('customer_id', $customer->id)->orderByDesc('id')->simplePaginate(20);
        $orderIds = $orders->getCollection()->pluck('id')->all();
        $items = DB::table('admin_order_items')->whereIn('order_id', $orderIds)
            ->orderBy('id')->get()->groupBy('order_id');
        $histories = $tracking->histories($orderIds, includeStaff: true);
        $paymentSummaries = $payments->summaries($orderIds, includeHistory: true);

        $orders->through(function (object $order) use ($items, $histories, $tracking, $paymentSummaries): object {
            $order->items = $items->get($order->id, collect());
            $order->timeline = $tracking->timeline($order, $histories->get($order->id, collect()));
            $order->next_status = $tracking->nextStatus($order->status);
            $order->payment = $paymentSummaries->get($order->id);
            unset($order->request_id);

            return $order;
        });

        return response()->json(['orders' => $orders, 'payments_enabled' => $payments->enabled()]);
    }

    public function preparePayment(Request $request, Customer $customer, int $orderId, OrderPaymentService $payments): JsonResponse
    {
        $this->authorizeOrders($request);
        $data = $request->validate([
            'amount_paise' => ['required_with:request_id', 'integer', 'min:100'],
            'request_id' => ['required_with:amount_paise', 'uuid'],
            'advance_percent' => ['sometimes', 'required', 'integer', Rule::in(OrderPaymentService::ADVANCE_PERCENTAGES)],
        ]);

        return response()->json(['payment' => $payments->prepare($customer->id, $orderId, $data['amount_paise'] ?? null, $data['request_id'] ?? null, $data['advance_percent'] ?? null)]);
    }

    public function recordOfflinePayment(Request $request, Customer $customer, int $orderId, OrderPaymentService $payments): JsonResponse
    {
        $staff = $this->authorizeOrders($request);
        $data = $request->validate([
            'method' => ['required', Rule::in(OrderPaymentService::OFFLINE_METHODS)],
            'reference' => ['nullable', 'required_unless:method,cash', 'string', 'max:100'],
            'amount_paise' => ['sometimes', 'required', 'integer', 'min:1'],
            'request_id' => ['required_with:amount_paise', 'uuid'],
            'advance_percent' => ['sometimes', 'required', 'integer', Rule::in(OrderPaymentService::ADVANCE_PERCENTAGES)],
        ]);

        return response()->json([
            'message' => 'Offline payment recorded.',
            'payment' => $payments->recordOffline($customer->id, $orderId, $staff->id, $data['method'], $data['reference'] ?? null, $data['amount_paise'] ?? null, $data['request_id'] ?? null, $data['advance_percent'] ?? null),
        ]);
    }

    public function verifyPaymentProof(Request $request, Customer $customer, int $orderId, OrderPaymentService $payments): JsonResponse
    {
        $staff = $this->authorizeOrders($request);
        $data = $request->validate([
            'tracking_id' => ['required', 'string', 'max:40'],
            'payment_id' => ['required', 'string', 'max:100'],
        ]);

        return response()->json([
            'message' => 'Payment proof verified.',
            'payment' => $payments->verifyProof($customer->id, $orderId, $staff->id, $data['tracking_id'], $data['payment_id']),
        ]);
    }

    public function uploadPaymentProof(Request $request, Customer $customer, int $orderId, PaymentProofFiles $proofs): JsonResponse
    {
        $staff = $this->authorizeOrders($request);
        $data = $request->validate([
            'tracking_id' => ['required', 'string', 'max:40'],
            'proof' => ['required', File::types(['jpg', 'jpeg', 'png', 'webp', 'pdf'])->max('5mb')],
        ]);

        return response()->json([
            'message' => 'Payment proof uploaded.',
            'id' => $proofs->store($customer->id, $orderId, $data['tracking_id'], $staff->id, $data['proof']),
        ], 201);
    }

    public function downloadPaymentProof(Request $request, Customer $customer, int $orderId, int $proofId, PaymentProofFiles $proofs): StreamedResponse
    {
        $this->authorizeOrders($request);

        return $proofs->download($customer->id, $orderId, $proofId);
    }

    public function updateStatus(Request $request, Customer $customer, int $orderId, OrderTrackingService $tracking): JsonResponse
    {
        $user = $this->authorizeOrders($request);
        $data = $request->validate([
            'status' => ['required', Rule::in(OrderTrackingService::STAGES)],
            'tracking_number' => ['nullable', 'string', 'max:100', 'prohibited_unless:status,shipped'],
        ]);

        DB::transaction(function () use ($user, $customer, $orderId, $tracking, $data): void {
            $query = DB::table('admin_orders')->where('customer_id', $customer->id)->where('id', $orderId);
            $order = (clone $query)->lockForUpdate()->first();
            abort_unless($order, 404);
            $status = $data['status'];
            if ($order->status === $status && ($status !== 'shipped' || $order->tracking_number === ($data['tracking_number'] ?? null))) {
                return;
            }

            abort_unless($tracking->nextStatus($order->status) === $status, 409, 'Order status has changed. Reload and check the next step.');

            $fields = ['status' => $status];
            if ($status === 'shipped') {
                $fields['tracking_number'] = $data['tracking_number'] ?? null;
            }
            $query->update($fields);
            DB::table('admin_order_status_changes')->insert([
                'order_id' => $orderId,
                'user_id' => $user->id,
                'status' => $status,
                'created_at' => now('UTC'),
            ]);
            $this->alerts->orderStatusChanged($customer, $orderId, $status, $tracking->link($orderId));
        }, 3);

        return response()->json(['message' => 'Order status updated.']);
    }

    private function authorizeOrders(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->is_active, 401);
        abort_unless($user->canManageRoles() || in_array('orders.view', $user->permissionKeys(), true), 403);

        return $user;
    }

    private function lockCartOwner(User $user, Customer $customer): Customer
    {
        User::query()->lockForUpdate()->findOrFail($user->id);

        return Customer::query()->lockForUpdate()->findOrFail($customer->id);
    }

    private function cartQuery(User $user, Customer $customer): Builder
    {
        return DB::table('admin_cart_items')->where('user_id', $user->id)->where('customer_id', $customer->id);
    }

    private function ordersQuery(User $user, Customer $customer): Builder
    {
        return DB::table('admin_orders')->where('user_id', $user->id)->where('customer_id', $customer->id);
    }

    private function cartLines(User $user, Customer $customer): Collection
    {
        $rows = $this->cartQuery($user, $customer)->orderBy('id')->get();
        $items = ItemDetail::withTrashed()->whereKey($rows->pluck('item_id')->all())->get()->keyBy('id');

        return $rows->map(function (object $row) use ($items): array {
            $item = $items->get($row->item_id);

            return [
                'quantity' => (int) $row->quantity,
                'item' => [
                    'id' => (int) $row->item_id,
                    'name' => $item?->name ?? 'Unavailable item',
                    'sku' => $item?->sku,
                    'sell_price' => $item?->sell_price ?? '0.00',
                    'quantity' => $item && ! $item->trashed() && $item->status ? $item->quantity : 0,
                ],
            ];
        });
    }

    private function checkStock(?ItemDetail $item, int $quantity): void
    {
        if (! $this->stock->hasAvailable($item, $quantity)) {
            throw $this->stockUnavailable($item);
        }
    }

    private function stockUnavailable(?ItemDetail $item): ValidationException
    {
        return ValidationException::withMessages([
            'stock' => $item ? 'Insufficient stock for '.$item->name.'.' : 'This item is no longer available.',
        ]);
    }
}
