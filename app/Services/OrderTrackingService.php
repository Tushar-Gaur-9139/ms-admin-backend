<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;

class OrderTrackingService
{
    public const STAGES = ['placed', 'processing', 'packed', 'shipped', 'delivered'];

    public function nextStatus(string $status): ?string
    {
        $index = array_search($status, self::STAGES, true);

        return $index === false ? null : (self::STAGES[$index + 1] ?? null);
    }

    public function link(int $orderId): string
    {
        return rtrim(config('app.url'), '/').URL::temporarySignedRoute('orders.track', now()->addDays(60), ['orderId' => $orderId], absolute: false);
    }

    public function histories(array $orderIds, bool $includeStaff = false): Collection
    {
        $query = DB::table('admin_order_status_changes as changes')
            ->whereIn('changes.order_id', $orderIds)
            ->orderBy('changes.id')
            ->select(['changes.order_id', 'changes.status', 'changes.created_at']);

        if ($includeStaff) {
            $query->leftJoin('users', 'users.id', '=', 'changes.user_id')->addSelect('users.name as changed_by');
        }

        return $query->get()->groupBy('order_id');
    }

    public function timeline(object $order, Collection $changes): Collection
    {
        return $changes->prepend((object) ['status' => ($order->payment_preference ?? null) === 'online' && ($order->source ?? null) === 'website' ? 'pending_payment' : 'placed', 'created_at' => $order->created_at])
            ->map(function (object $change): object {
                $change->created_at = Carbon::parse($change->created_at, 'UTC')->toISOString();

                return $change;
            });
    }
}
