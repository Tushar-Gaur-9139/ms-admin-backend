<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ItemDetail;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

class StoreCartController extends Controller
{
    private const GUEST_COOKIE = 'ms_cart_token';

    /**
     * Resolve the cart owner: authenticated customer if signed in, otherwise guest cookie token.
     *
     * @return array{customer_id: int|null, guest_token: string|null, cookie: Cookie|null}
     */
    private function resolveOwner(Request $request, bool $createGuestToken = false): array
    {
        $user = Auth::guard('sanctum')->user();
        if ($user instanceof User && $user->canShop() && $user->customer_id) {
            return [
                'customer_id' => (int) $user->customer_id,
                'guest_token' => null,
                'cookie' => null,
            ];
        }

        $token = $this->readGuestToken($request);
        $cookie = null;
        if (! $token && $createGuestToken) {
            $token = Str::uuid()->toString();
            $cookie = $this->makeGuestCookie($request, $token);
        }

        return [
            'customer_id' => null,
            'guest_token' => $token,
            'cookie' => $cookie,
        ];
    }

    private function readGuestToken(Request $request): ?string
    {
        $raw = $request->cookie(self::GUEST_COOKIE) ?? $request->header('X-Cart-Token');
        if (! is_string($raw)) {
            return null;
        }
        $trimmed = trim($raw);

        return preg_match('/^[a-zA-Z0-9-]{16,80}$/', $trimmed) ? $trimmed : null;
    }

    private function makeGuestCookie(Request $request, string $token): Cookie
    {
        return cookie(
            self::GUEST_COOKIE,
            $token,
            60 * 24 * 30,
            '/',
            null,
            $request->isSecure(),
            true,
            false,
            'Lax'
        );
    }

    /**
     * @param  array{customer_id: int|null, guest_token: string|null, cookie: Cookie|null}  $owner
     */
    private function scopeQuery(array $owner): Builder
    {
        $query = DB::table('customer_cart_items');

        if ($owner['customer_id'] !== null) {
            return $query->where('customer_id', $owner['customer_id']);
        }

        return $query->whereNull('customer_id')->where('guest_token', $owner['guest_token']);
    }

    /**
     * @param  array{customer_id: int|null, guest_token: string|null, cookie: Cookie|null}  $owner
     * @return array{customer_id: int|null, guest_token: string|null}
     */
    private function ownerKey(array $owner): array
    {
        return $owner['customer_id'] !== null
            ? ['customer_id' => $owner['customer_id'], 'guest_token' => null]
            : ['customer_id' => null, 'guest_token' => $owner['guest_token']];
    }

    private function activeItem(int $itemId): ?ItemDetail
    {
        return ItemDetail::query()
            ->where('status', true)
            ->whereHas('brand')->whereHas('product')->whereHas('model')
            ->find($itemId);
    }

    /**
     * @param  array{customer_id: int|null, guest_token: string|null, cookie: Cookie|null}  $owner
     */
    private function cartPayload(array $owner): JsonResponse
    {
        if ($owner['customer_id'] === null && $owner['guest_token'] === null) {
            $response = response()->json([
                'items' => [],
                'total_items' => 0,
                'subtotal' => 0,
            ], headers: ['Cache-Control' => 'no-store']);

            return $owner['cookie'] ? $response->withCookie($owner['cookie']) : $response;
        }

        $rows = $this->scopeQuery($owner)
            ->orderBy('id')
            ->get(['id', 'item_detail_id', 'quantity']);

        if ($rows->isEmpty()) {
            $response = response()->json([
                'items' => [],
                'total_items' => 0,
                'subtotal' => 0,
            ], headers: ['Cache-Control' => 'no-store']);

            return $owner['cookie'] ? $response->withCookie($owner['cookie']) : $response;
        }

        $itemsById = ItemDetail::query()
            ->whereIn('id', $rows->pluck('item_detail_id')->all())
            ->where('status', true)
            ->whereHas('brand')->whereHas('product')->whereHas('model')
            ->with(['brand:id,name,logo', 'product:id,name,type', 'model:id,model_number'])
            ->get(['id', 'brand_id', 'product_id', 'model_id', 'name', 'sku', 'img', 'sell_price', 'quantity'])
            ->keyBy('id');

        $staleRowIds = [];
        $items = [];
        $totalItems = 0;
        $subtotalPaise = 0;

        foreach ($rows as $row) {
            $product = $itemsById->get($row->item_detail_id);
            if (! $product) {
                $staleRowIds[] = $row->id;

                continue;
            }

            $stock = max(0, (int) $product->quantity);
            $quantity = $stock > 0 ? min((int) $row->quantity, $stock) : 0;

            if ($quantity === 0) {
                $staleRowIds[] = $row->id;

                continue;
            }

            if ($quantity !== (int) $row->quantity) {
                DB::table('customer_cart_items')
                    ->where('id', $row->id)
                    ->update(['quantity' => $quantity, 'updated_at' => now('UTC')]);
            }

            $unitPaise = (int) round(((float) $product->sell_price) * 100);
            $subtotalPaise += $unitPaise * $quantity;
            $totalItems += $quantity;

            $items[] = [
                'item_id' => (int) $product->id,
                'quantity' => $quantity,
                'product' => $product,
            ];
        }

        if ($staleRowIds !== []) {
            DB::table('customer_cart_items')->whereIn('id', $staleRowIds)->delete();
        }

        $response = response()->json([
            'items' => $items,
            'total_items' => $totalItems,
            'subtotal' => $subtotalPaise / 100,
        ], headers: ['Cache-Control' => 'no-store']);

        return $owner['cookie'] ? $response->withCookie($owner['cookie']) : $response;
    }

    public function index(Request $request): JsonResponse
    {
        return $this->cartPayload($this->resolveOwner($request, false));
    }

    public function store(Request $request): JsonResponse
    {
        $owner = $this->resolveOwner($request, true);
        $data = $request->validate([
            'item_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:9999'],
        ]);

        $item = $this->activeItem((int) $data['item_id']);
        if (! $item || (int) $item->quantity <= 0) {
            return response()->json([
                'message' => 'This part is unavailable or out of stock.',
            ], 422, headers: ['Cache-Control' => 'no-store']);
        }

        $stock = (int) $item->quantity;
        $requestedAdd = (int) $data['quantity'];

        $exceeds = DB::transaction(function () use ($owner, $item, $stock, $requestedAdd): bool {
            $existing = $this->scopeQuery($owner)
                ->where('item_detail_id', $item->id)
                ->lockForUpdate()
                ->first();

            $nextQuantity = ($existing ? (int) $existing->quantity : 0) + $requestedAdd;
            if ($nextQuantity > $stock) {
                return true;
            }

            if ($existing) {
                DB::table('customer_cart_items')
                    ->where('id', $existing->id)
                    ->update(['quantity' => $nextQuantity, 'updated_at' => now('UTC')]);
            } else {
                DB::table('customer_cart_items')->insert([
                    ...$this->ownerKey($owner),
                    'item_detail_id' => $item->id,
                    'quantity' => $nextQuantity,
                    'created_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);
            }

            return false;
        });

        if ($exceeds) {
            $response = response()->json([
                'message' => "Only {$stock} available in stock.",
            ], 422, headers: ['Cache-Control' => 'no-store']);

            return $owner['cookie'] ? $response->withCookie($owner['cookie']) : $response;
        }

        return $this->cartPayload($owner);
    }

    public function update(Request $request, int $itemId): JsonResponse
    {
        $owner = $this->resolveOwner($request, true);
        $data = $request->validate([
            'quantity' => ['required', 'integer', 'min:0', 'max:9999'],
        ]);

        $requested = (int) $data['quantity'];
        if ($requested === 0) {
            $this->scopeQuery($owner)->where('item_detail_id', $itemId)->delete();

            return $this->cartPayload($owner);
        }

        $item = $this->activeItem($itemId);
        if (! $item || (int) $item->quantity <= 0) {
            $this->scopeQuery($owner)->where('item_detail_id', $itemId)->delete();

            return $this->cartPayload($owner);
        }

        $clamped = min($requested, (int) $item->quantity);

        DB::transaction(function () use ($owner, $itemId, $clamped): void {
            $existing = $this->scopeQuery($owner)
                ->where('item_detail_id', $itemId)
                ->lockForUpdate()
                ->first();

            if ($existing) {
                DB::table('customer_cart_items')
                    ->where('id', $existing->id)
                    ->update(['quantity' => $clamped, 'updated_at' => now('UTC')]);
            } else {
                DB::table('customer_cart_items')->insert([
                    ...$this->ownerKey($owner),
                    'item_detail_id' => $itemId,
                    'quantity' => $clamped,
                    'created_at' => now('UTC'),
                    'updated_at' => now('UTC'),
                ]);
            }
        });

        return $this->cartPayload($owner);
    }

    public function destroy(Request $request, int $itemId): JsonResponse
    {
        $owner = $this->resolveOwner($request, false);
        if ($owner['customer_id'] !== null || $owner['guest_token'] !== null) {
            $this->scopeQuery($owner)->where('item_detail_id', $itemId)->delete();
        }

        return $this->cartPayload($owner);
    }

    public function merge(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->canShop() && $user->customer_id, 403, 'Sign in with an active customer account.');

        $customerId = (int) $user->customer_id;
        $guestToken = $this->readGuestToken($request);
        $data = $request->validate([
            'items' => ['sometimes', 'array', 'max:100'],
            'items.*.item_id' => ['required_with:items', 'integer', 'min:1'],
            'items.*.quantity' => ['required_with:items', 'integer', 'min:1', 'max:9999'],
        ]);

        DB::transaction(function () use ($customerId, $guestToken, $data): void {
            $mergeMap = [];

            if ($guestToken) {
                $guestRows = DB::table('customer_cart_items')
                    ->whereNull('customer_id')
                    ->where('guest_token', $guestToken)
                    ->lockForUpdate()
                    ->get(['id', 'item_detail_id', 'quantity']);

                foreach ($guestRows as $row) {
                    $itemId = (int) $row->item_detail_id;
                    $mergeMap[$itemId] = ($mergeMap[$itemId] ?? 0) + (int) $row->quantity;
                }

                if ($guestRows->isNotEmpty()) {
                    DB::table('customer_cart_items')->whereIn('id', $guestRows->pluck('id')->all())->delete();
                }
            }

            foreach ($data['items'] ?? [] as $line) {
                $itemId = (int) $line['item_id'];
                $mergeMap[$itemId] = ($mergeMap[$itemId] ?? 0) + (int) $line['quantity'];
            }

            foreach ($mergeMap as $itemId => $quantityToAdd) {
                $item = $this->activeItem($itemId);
                if (! $item || (int) $item->quantity <= 0) {
                    continue;
                }

                $stock = (int) $item->quantity;
                $existing = DB::table('customer_cart_items')
                    ->where('customer_id', $customerId)
                    ->where('item_detail_id', $item->id)
                    ->lockForUpdate()
                    ->first();

                $merged = min($stock, ($existing ? (int) $existing->quantity : 0) + $quantityToAdd);

                if ($existing) {
                    DB::table('customer_cart_items')
                        ->where('id', $existing->id)
                        ->update(['quantity' => $merged, 'updated_at' => now('UTC')]);
                } else {
                    DB::table('customer_cart_items')->insert([
                        'customer_id' => $customerId,
                        'guest_token' => null,
                        'item_detail_id' => $item->id,
                        'quantity' => $merged,
                        'created_at' => now('UTC'),
                        'updated_at' => now('UTC'),
                    ]);
                }
            }
        });

        $response = $this->cartPayload([
            'customer_id' => $customerId,
            'guest_token' => null,
            'cookie' => null,
        ]);

        return $guestToken ? $response->withCookie(cookie()->forget(self::GUEST_COOKIE, '/')) : $response;
    }

    public function clear(Request $request): JsonResponse
    {
        $owner = $this->resolveOwner($request, false);
        if ($owner['customer_id'] !== null || $owner['guest_token'] !== null) {
            $this->scopeQuery($owner)->delete();
        }

        return $this->cartPayload($owner);
    }
}
