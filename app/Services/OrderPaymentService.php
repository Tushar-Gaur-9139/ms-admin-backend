<?php

namespace App\Services;

use App\Models\Customer;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

class OrderPaymentService
{
    public const OFFLINE_METHODS = ['cash', 'bank_transfer', 'upi', 'card'];

    public const ADVANCE_PERCENTAGES = [20, 50, 75, 100];

    private const CLOSED = ['expired', 'cancelled'];

    private const CAPTURED = ['paid', 'partially_refunded', 'refunded'];

    private const ACTIVE = ['creating', 'pending', 'processing', 'failed', 'review'];

    public function enabled(): bool
    {
        $provider = config('payments.default');

        return is_string($provider) && $this->gateway($provider)?->configured() === true;
    }

    public function summaries(array $orderIds, bool $includeHistory = false): Collection
    {
        $attempts = DB::table('order_payment_attempts')->whereIn('order_id', $orderIds)->orderByDesc('id')->get();
        $events = collect();
        $refunds = collect();
        $recorders = collect();
        $proofFiles = collect();
        if ($attempts->isNotEmpty()) {
            $ids = $attempts->pluck('id')->all();
            $refunds = DB::table('order_payment_refunds')->whereIn('payment_attempt_id', $ids)->latest('id')
                ->get(['payment_attempt_id', 'gateway_refund_id', 'status', 'amount', 'created_at', 'updated_at'])->groupBy('payment_attempt_id');
            $events = DB::table('order_payment_events')->whereIn('payment_attempt_id', $ids)->latest('id')
                ->get(['payment_attempt_id', 'status', 'applied', 'created_at', 'occurred_at'])->groupBy('payment_attempt_id');
            if ($includeHistory) {
                $staffIds = $attempts->pluck('recorded_by')->merge($attempts->pluck('proof_verified_by'))->filter()->unique()->all();
                $recorders = DB::table('users')->whereIn('id', $staffIds)->pluck('name', 'id');
                $proofFiles = DB::table('order_payment_proof_files as files')
                    ->leftJoin('users', 'users.id', '=', 'files.uploaded_by')->whereIn('files.payment_attempt_id', $ids)
                    ->latest('files.id')->get(['files.id', 'files.payment_attempt_id', 'files.filename', 'files.created_at', 'users.name as uploader'])->groupBy('payment_attempt_id');
            }
        }

        $orderTotals = $this->orderTotals($attempts->pluck('order_id')->unique()->all());

        return $attempts->groupBy('order_id')->map(function (Collection $attempts, int $orderId) use ($includeHistory, $events, $refunds, $recorders, $proofFiles, $orderTotals): array {
            $captured = $attempts->filter(fn (object $attempt): bool => in_array($attempt->status, self::CAPTURED, true));
            $active = $attempts->first(fn (object $attempt): bool => in_array($attempt->status, self::ACTIVE, true));
            $payment = $attempts->first(fn (object $attempt): bool => in_array($attempt->status, self::CAPTURED, true))
                ?? $attempts->first();
            $payment = $active ?? $payment;
            $summary = $this->summary($payment);
            $collected = (int) $captured->sum('amount');
            $refunded = (int) $captured->sum('refunded_amount');
            $total = $orderTotals->get($orderId, 0);
            $balance = max(0, $total - $collected);
            $summary['order_total'] = $total;
            $summary['paid_amount'] = $collected;
            $summary['balance_due'] = $balance;
            $summary['refunded_amount'] = $refunded;
            $summary['attempt_status'] = $active?->status;
            if ($collected > $total || ($active && $active->amount > $balance)) {
                $summary['status'] = 'review';
                $summary['checkout_url'] = null;
                $summary['share_url'] = null;
            } elseif ($collected > 0) {
                $summary['status'] = $balance > 0 ? 'partially_paid'
                    : ($refunded === $collected ? 'refunded' : ($refunded > 0 ? 'partially_refunded' : 'paid'));
            }
            $summary['receipts'] = $captured->values()->map(fn (object $attempt): array => [
                'tracking_id' => $attempt->reference,
                'mode' => $attempt->mode,
                'method' => $attempt->method,
                'amount' => (int) $attempt->amount,
                'refunded_amount' => (int) $attempt->refunded_amount,
                'confirmed_at' => $attempt->confirmed_at ? Carbon::parse($attempt->confirmed_at, 'UTC')->toISOString() : null,
                'confirmation_time_source' => $attempt->confirmation_time_source,
                ...($includeHistory ? [
                    'gateway_reference' => $attempt->gateway_payment_id,
                    'offline_reference' => $attempt->offline_reference,
                    'recorded_by' => $recorders->get($attempt->recorded_by),
                    'proof_verified_by' => $recorders->get($attempt->proof_verified_by),
                    'proof_verified_at' => $attempt->proof_verified_at ? Carbon::parse($attempt->proof_verified_at, 'UTC')->toISOString() : null,
                ] : []),
            ]);
            $summary['refunds'] = $captured->flatMap(fn (object $attempt) => $refunds->get($attempt->id, collect()))->map(fn (object $refund): array => [
                'status' => $refund->status,
                'amount' => (int) $refund->amount,
                'tracking_id' => $refund->gateway_refund_id,
                'updated_at' => Carbon::parse($refund->updated_at, 'UTC')->toISOString(),
            ]);
            if ($includeHistory) {
                $summary['proof_options'] = $attempts->values()->map(fn (object $attempt): array => [
                    'tracking_id' => $attempt->reference,
                    'amount' => (int) $attempt->amount,
                    'status' => $attempt->status,
                    ...$this->linkTracking($attempt),
                    'can_verify' => $attempt->mode === 'online' && $attempt->gateway_link_id !== null,
                    'files' => $proofFiles->get($attempt->id, collect())->map(fn (object $file): array => [
                        'id' => $file->id,
                        'filename' => $file->filename,
                        'uploader' => $file->uploader,
                        'uploaded_at' => Carbon::parse($file->created_at, 'UTC')->toISOString(),
                    ]),
                ]);
                $summary['offline_reference'] = $payment->offline_reference;
                $summary['recorded_by'] = $recorders->get($payment->recorded_by);
                $summary['history'] = $attempts->map(fn (object $attempt): array => [
                    'id' => $attempt->id,
                    'provider' => $attempt->provider,
                    'mode' => $attempt->mode,
                    'method' => $attempt->method,
                    'status' => $attempt->status,
                    'events' => $events->get($attempt->id, collect())->map(fn (object $event): array => [
                        'status' => $event->status,
                        'applied' => (bool) $event->applied,
                        'at' => Carbon::parse($event->occurred_at ?? $event->created_at, 'UTC')->toISOString(),
                        'received_at' => Carbon::parse($event->created_at, 'UTC')->toISOString(),
                    ]),
                    'refunds' => $refunds->get($attempt->id, collect()),
                ]);
            }

            $summary['activity'] = $attempts->values()->map(fn (object $attempt): array => [
                'tracking_id' => $attempt->reference,
                'status' => $attempt->status,
                'amount' => (int) $attempt->amount,
                'method' => $attempt->method,
                'created_at' => Carbon::parse($attempt->created_at, 'UTC')->toISOString(),
                'updated_at' => Carbon::parse($attempt->updated_at, 'UTC')->toISOString(),
                'events' => $events->get($attempt->id, collect())->map(fn (object $event): array => [
                    'status' => $event->status,
                    'label' => PaymentStatusDetails::forPayment(['status' => $event->status])['label'],
                    'applied' => (bool) $event->applied,
                    'at' => Carbon::parse($event->occurred_at ?? $event->created_at, 'UTC')->toISOString(),
                    'received_at' => Carbon::parse($event->created_at, 'UTC')->toISOString(),
                ]),
            ]);
            $summary['status_details'] = PaymentStatusDetails::forPayment($summary);

            return $summary;
        });
    }

    public function expireUnpaidCheckouts(): int
    {
        $expired = 0;
        $orders = DB::table('admin_orders')->where('status', 'pending_payment')
            ->where('created_at', '<', now('UTC')->subDays(8))->orderBy('id')->limit(100)->get();
        foreach ($orders as $order) {
            try {
                $this->refreshStatus($order->customer_id, $order->id);
            } catch (\Throwable $error) {
                report($error);

                continue;
            }
            $expired += DB::transaction(function () use ($order): int {
                $current = DB::table('admin_orders')->where('id', $order->id)->lockForUpdate()->first();
                if ($current->status !== 'pending_payment'
                    || DB::table('order_payment_attempts')->where('order_id', $order->id)->whereNotIn('status', self::CLOSED)->exists()) {
                    return 0;
                }
                $items = DB::table('admin_order_items')->where('order_id', $order->id)->orderBy('item_id')->get();
                foreach ($items as $item) {
                    abort_unless(app(InventoryStockService::class)->receive($item->item_id, $item->quantity), 409, 'Stock release needs review.');
                }
                DB::table('admin_orders')->where('id', $order->id)->update(['status' => 'checkout_expired']);
                DB::table('admin_order_status_changes')->insert([
                    'order_id' => $order->id, 'status' => 'checkout_expired', 'created_at' => now('UTC'),
                ]);

                return 1;
            }, 3);
        }

        return $expired;
    }

    public function refreshStatus(int $customerId, int $orderId): void
    {
        abort_unless(DB::table('admin_orders')->where('customer_id', $customerId)->where('id', $orderId)->exists(), 404);
        $attempts = DB::table('order_payment_attempts')->where('order_id', $orderId)->where('mode', 'online')
            ->whereNotNull('gateway_link_id')->whereNotIn('status', ['refunded'])->orderBy('id')->get();
        foreach ($attempts as $attempt) {
            $gateway = $this->gateway($attempt->provider);
            abort_unless($gateway?->configured(), 503, 'Payment status is temporarily unavailable. Do not pay again if your account was debited.');
            $update = $gateway->checkout($attempt->reference, (int) $attempt->amount, $attempt->currency,
                'M.S. Enterprises order #'.$orderId, $attempt->gateway_link_id);
            $this->apply($attempt, $update);
        }
    }

    public function verifyProof(int $customerId, int $orderId, int $staffId, string $trackingId, string $paymentId): array
    {
        $attempt = DB::table('order_payment_attempts as attempts')
            ->join('admin_orders as orders', 'orders.id', '=', 'attempts.order_id')
            ->where('orders.customer_id', $customerId)->where('orders.id', $orderId)
            ->where('attempts.mode', 'online')->where('attempts.reference', $trackingId)
            ->select('attempts.*')->first();
        abort_unless($attempt && $attempt->gateway_link_id, 404, 'Payment link could not be found for this order.');
        abort_if($attempt->gateway_payment_id !== null && $attempt->gateway_payment_id !== $paymentId, 422, 'This installment already has a different Payment ID.');
        if ($attempt->proof_verified_at !== null) {
            return $this->summary($attempt);
        }

        $gateway = $this->gateway($attempt->provider);
        abort_unless($gateway?->configured(), 503, 'This payment gateway is not configured.');
        $update = $gateway->verifyPayment($attempt->reference, $attempt->gateway_link_id, $paymentId);
        $updated = $this->apply($attempt, [
            ...$update,
            'event_id' => 'proof:'.$paymentId,
            'proof_verified_by' => $staffId,
        ]);

        return $this->summary($updated);
    }

    public function prepare(int $customerId, int $orderId, ?int $requestedAmount = null, ?string $requestId = null, ?int $advancePercent = null): array
    {
        abort_if($advancePercent !== null && $requestedAmount === null, 422, 'An amount is required for an advance payment.');
        $orderState = DB::table('admin_orders')->where('customer_id', $customerId)->where('id', $orderId)->value('status');
        abort_if(in_array($orderState, ['checkout_expired', 'payment_review'], true), 409, 'This checkout is closed or needs review. Do not pay again; contact support.');
        $requestId = $requestId === null ? null : strtolower($requestId);
        $attempt = DB::transaction(function () use ($customerId, $orderId, $requestedAmount, $requestId, $advancePercent): object {
            $order = DB::table('admin_orders')->where('customer_id', $customerId)->lockForUpdate()->find($orderId);
            abort_unless($order, 404);
            abort_if(in_array($order->status, ['checkout_expired', 'payment_review'], true), 409, 'Checkout is closed or needs review. Contact support.');
            $attempts = DB::table('order_payment_attempts')->where('order_id', $orderId);
            if ($requestId !== null && $existing = (clone $attempts)->where('installment_request_id', $requestId)->first()) {
                abort_unless($existing->mode === 'online' && $requestedAmount === (int) $existing->amount
                    && $this->advanceMatches($existing, $advancePercent), 409, 'This payment request was already used with different details.');
                abort_if(in_array($existing->status, self::ACTIVE, true) && (int) $existing->amount > $this->remaining($orderId), 409, 'The active link exceeds the outstanding balance.');

                return $existing;
            }
            $active = (clone $attempts)->whereIn('status', self::ACTIVE)->latest('id')->first();
            if ($active) {
                abort_if($requestedAmount !== null, 409, 'An online payment link is already open for this order.');
                abort_if((int) $active->amount > $this->remaining($orderId), 409, 'The active link exceeds the outstanding balance. Review the order before collecting payment.');

                return $active;
            }
            $balance = $this->remaining($orderId);
            if ($balance === 0) {
                abort_if($requestedAmount !== null, 409, 'This order has no outstanding balance.');
                $captured = (clone $attempts)->whereIn('status', self::CAPTURED)->latest('id')->first();
                abort_unless($captured, 422, 'This order has no amount to collect.');

                return $captured;
            }

            abort_unless($this->enabled(), 503, 'Payment gateway is not configured.');
            $amount = $requestedAmount ?? $balance;
            abort_if($amount > $balance, 422, 'Payment amount exceeds the outstanding balance.');
            abort_if($amount < 100, 422, 'Payment links require an order total of at least ₹1.');
            $this->validateAdvance($orderId, $balance, $amount, $advancePercent);
            $id = DB::table('order_payment_attempts')->insertGetId([
                'order_id' => $orderId,
                'provider' => config('payments.default'),
                'reference' => 'mse_'.Str::uuid()->toString(),
                'amount' => $amount,
                'currency' => 'INR',
                'status' => 'creating',
                'installment_request_id' => $requestId,
                'advance_percent' => $advancePercent,
                'created_at' => now('UTC'),
                'updated_at' => now('UTC'),
            ]);

            return DB::table('order_payment_attempts')->find($id);
        }, 3);

        if ($attempt->mode === 'online' && (in_array($attempt->status, self::ACTIVE, true)
            || ($requestId === null && in_array($attempt->status, ['paid', 'partially_refunded'], true)))) {
            $gateway = $this->gateway($attempt->provider);
            abort_unless($gateway?->configured(), 503, 'This payment gateway is not configured.');
            $update = $gateway->checkout(
                $attempt->reference,
                (int) $attempt->amount,
                $attempt->currency,
                'M.S. Enterprises order #'.$orderId,
                $attempt->gateway_link_id,
                rtrim(config('app.url'), '/').route('orders.payment-return', ['reference' => $attempt->reference], absolute: false),
            );
            $attempt = $this->apply($attempt, $update);
        }

        return $this->summary($attempt);
    }

    public function paymentReturn(string $reference, Request $request): array
    {
        $attempt = DB::table('order_payment_attempts')->where('reference', $reference)->where('mode', 'online')->first();
        abort_unless($attempt && $attempt->gateway_link_id, 404);
        $gateway = $this->gateway($attempt->provider);
        abort_unless($gateway, 404);
        $paymentId = $gateway->callbackPaymentId($request, $attempt->reference, $attempt->gateway_link_id);
        abort_if($attempt->gateway_payment_id !== null && $attempt->gateway_payment_id !== $paymentId, 403);
        if (! in_array($attempt->status, self::CAPTURED, true)) {
            try {
                $verified = $gateway->verifyPayment($attempt->reference, $attempt->gateway_link_id, $paymentId);
                $attempt = $this->apply($attempt, [...$verified, 'event_id' => 'return:'.$paymentId]);
            } catch (HttpExceptionInterface $error) {
                if (! in_array($error->getStatusCode(), [409, 502, 503], true)) {
                    throw $error;
                }
                $attempt = DB::table('order_payment_attempts')->find($attempt->id);
                abort_if($attempt->gateway_payment_id !== null && $attempt->gateway_payment_id !== $paymentId, 403);
            }
        }

        return [
            'order_id' => (int) $attempt->order_id,
            'status' => in_array($attempt->status, self::CAPTURED, true) ? $attempt->status : 'pending',
            'tracking_id' => $attempt->reference,
            'payment_id' => $attempt->gateway_payment_id,
            'amount' => (int) $attempt->amount,
            'balance' => $this->remaining($attempt->order_id),
        ];
    }

    public function recordOffline(int $customerId, int $orderId, int $staffId, string $method, ?string $reference, ?int $requestedAmount, ?string $requestId, ?int $advancePercent = null): array
    {
        abort_if($advancePercent !== null && $requestedAmount === null, 422, 'An amount is required for an advance payment.');
        $requestId = $requestId === null ? null : strtolower($requestId);
        $reference = $reference === null ? null : Str::upper($reference);

        try {
            $attempt = DB::transaction(function () use ($customerId, $orderId, $staffId, $method, $reference, $requestedAmount, $requestId, $advancePercent): object {
                $order = DB::table('admin_orders')->where('customer_id', $customerId)->lockForUpdate()->find($orderId);
                abort_unless($order, 404);
                abort_if(in_array($order->status, ['checkout_expired', 'payment_review'], true), 409, 'Checkout is closed or needs review. Contact support.');
                $attempts = DB::table('order_payment_attempts');
                $orderAttempts = (clone $attempts)->where('order_id', $orderId);
                $receipt = (clone $orderAttempts)->where('mode', 'offline')->where('method', $method);
                if ($requestId !== null) {
                    $existing = (clone $orderAttempts)->where('installment_request_id', $requestId)->first();
                } elseif ($reference !== null || $requestedAmount === null) {
                    $existing = $receipt->where('offline_reference', $reference)->latest('id')->first();
                } else {
                    abort(422, 'A request ID is required for a partial cash payment.');
                }
                if ($existing) {
                    abort_unless($existing->method === $method && $existing->offline_reference === $reference
                        && $this->advanceMatches($existing, $advancePercent)
                        && ($requestedAmount === null || $requestedAmount === (int) $existing->amount), 409, 'This payment request was already used with different details.');

                    return $existing;
                }
                abort_if((clone $orderAttempts)->whereIn('status', self::ACTIVE)->exists(), 409, 'Close or expire the online payment link before recording an offline payment.');
                $balance = $this->remaining($orderId);
                abort_if($balance <= 0, 409, 'This order has no outstanding balance.');
                $amount = $requestedAmount ?? $balance;
                abort_if($amount <= 0 || $amount > $balance, 422, 'Enter an amount within the outstanding balance.');
                $this->validateAdvance($orderId, $balance, $amount, $advancePercent);
                $recordedAt = now('UTC');
                $id = $attempts->insertGetId([
                    'order_id' => $orderId,
                    'provider' => 'offline',
                    'mode' => 'offline',
                    'method' => $method,
                    'offline_reference' => $reference,
                    'installment_request_id' => $requestId,
                    'advance_percent' => $advancePercent,
                    'recorded_by' => $staffId,
                    'reference' => 'mse_'.Str::uuid()->toString(),
                    'amount' => $amount,
                    'currency' => 'INR',
                    'status' => 'paid',
                    'confirmed_at' => $recordedAt,
                    'confirmation_time_source' => 'recorded',
                    'created_at' => $recordedAt,
                    'updated_at' => $recordedAt,
                ]);
                DB::table('order_payment_events')->insert([
                    'payment_attempt_id' => $id,
                    'provider' => 'offline',
                    'event_id' => 'receipt:'.$id,
                    'status' => 'paid',
                    'created_at' => $recordedAt,
                ]);

                return $attempts->find($id);
            }, 3);
        } catch (UniqueConstraintViolationException) {
            abort(409, 'This offline payment reference is already recorded.');
        }

        return $this->summary($attempt);
    }

    public function webhook(string $provider, Request $request): void
    {
        $gateway = $this->gateway($provider);
        abort_unless($gateway, 404);
        $update = $gateway->webhook($request);
        if ($update === null) {
            return;
        }

        $query = DB::table('order_payment_attempts')->where('provider', $provider);
        $reference = $update['reference'] ?? null;
        if (is_string($reference) && $reference !== '') {
            $attempt = $query->where('reference', $reference)->first();
        } else {
            $attempt = $this->associate($provider, $gateway, $update);
        }

        if ($attempt) {
            if ($update['status'] === 'capture_check') {
                $linkId = $update['link_id'] ?? $attempt->gateway_link_id;
                if (! $linkId || ($attempt->gateway_payment_id === $update['payment_id'] && in_array($attempt->status, self::CAPTURED, true))) {
                    return;
                }
                $verified = $gateway->verifyPayment($attempt->reference, $linkId, $update['payment_id']);
                $update = [...$verified, 'event_id' => $update['event_id'], 'occurred_at' => $update['occurred_at']];
            }
            $this->apply($attempt, $update);
        }
    }

    private function associate(string $provider, PaymentGateway $gateway, array &$update): ?object
    {
        $paymentId = $update['payment_id'] ?? null;
        $orderId = $update['gateway_order_id'] ?? null;
        if (! is_string($paymentId) || $paymentId === '' || ! is_string($orderId) || $orderId === '') {
            return null;
        }

        $query = DB::table('order_payment_attempts')->where('provider', $provider);
        $attempt = (clone $query)->where('gateway_payment_id', $paymentId)->first()
            ?? (clone $query)->where('gateway_order_id', $orderId)->first();
        if ($attempt) {
            return $attempt;
        }

        $link = $gateway->locatePayment($paymentId);
        $reference = $link['reference'] ?? null;
        if (! is_string($reference) || $reference === '') {
            return null;
        }

        $attempt = $query->where('reference', $reference)->first();
        if ($attempt) {
            abort_unless($orderId === $link['gateway_order_id'] && $update['currency'] === $link['currency']
                && $update['amount'] === $link['amount'] && is_string($link['link_id']) && $link['link_id'] !== '', 422, 'Payment association did not match the checkout link.');
            $update['link_id'] = $link['link_id'];
        }

        return $attempt;
    }

    private function apply(object $attempt, array $update): object
    {
        return DB::transaction(function () use ($attempt, $update): object {
            DB::table('admin_orders')->lockForUpdate()->find($attempt->order_id);
            $query = DB::table('order_payment_attempts')->where('id', $attempt->id);
            $current = (clone $query)->lockForUpdate()->first();
            $eventId = $update['event_id'] ?? null;
            $events = DB::table('order_payment_events');
            if ($eventId && (clone $events)->where('provider', $current->provider)->where('event_id', $eventId)->exists()) {
                return $current;
            }

            abort_unless($update['amount'] === (int) $current->amount && $update['currency'] === $current->currency, 422, 'Payment amount or currency did not match the order.');
            $isRefund = str_starts_with($update['status'], 'refund_');
            $refundChanged = $isRefund && $this->recordRefund($current, $update);
            $fields = array_filter(
                $this->changes($current, $update),
                fn (mixed $value, string $key): bool => $current->{$key} !== $value,
                ARRAY_FILTER_USE_BOTH,
            );
            if (isset($update['proof_verified_by']) && $current->proof_verified_at === null) {
                $fields['proof_verified_by'] = $update['proof_verified_by'];
                $fields['proof_verified_at'] = now('UTC');
            }
            if ($fields !== []) {
                $query->update([...$fields, 'updated_at' => now('UTC')]);
            }
            $status = $fields['status'] ?? $current->status;
            if ($eventId || $status !== $current->status) {
                $events->insert([
                    'payment_attempt_id' => $current->id,
                    'provider' => $current->provider,
                    'event_id' => $eventId ?? 'sync:'.Str::uuid()->toString(),
                    'status' => $eventId ? $update['status'] : $status,
                    'applied' => $fields !== [] || $refundChanged,
                    'created_at' => now('UTC'),
                    'occurred_at' => $this->gatewayTime($update['occurred_at'] ?? null),
                ]);
            }

            $order = DB::table('admin_orders')->find($current->order_id);
            if ($order->status === 'checkout_expired' && $update['status'] === 'paid') {
                DB::table('admin_orders')->where('id', $order->id)->update(['status' => 'payment_review']);
            }
            if ($order->status === 'pending_payment' && $update['status'] === 'paid' && ($this->summaries([$order->id])->get($order->id)['status'] ?? null) === 'paid'
                && ! DB::table('order_payment_attempts')->where('order_id', $order->id)->where('refunded_amount', '>', 0)->exists()) {
                DB::table('admin_orders')->where('id', $order->id)->update(['status' => 'placed']);
                DB::table('admin_order_status_changes')->insert([
                    'order_id' => $order->id, 'user_id' => null, 'status' => 'placed', 'created_at' => now('UTC'),
                ]);
                $customer = Customer::find($order->customer_id);
                if ($customer) {
                    app(BusinessAlertService::class)->orderPlaced($customer, $order->id);
                }
            }

            return (object) array_replace((array) $current, $fields);
        }, 3);
    }

    private function changes(object $attempt, array $update): array
    {
        $status = $update['status'];
        $orderId = $update['gateway_order_id'] ?? $attempt->gateway_order_id;
        $linkId = $update['link_id'] ?? $attempt->gateway_link_id;
        if (isset($update['reference'])) {
            abort_unless($update['reference'] === $attempt->reference && is_string($linkId) && $linkId !== '', 422, 'Payment link did not match the order.');
        }
        abort_if($attempt->gateway_link_id !== null && $attempt->gateway_link_id !== $linkId, 422, 'Payment link did not match the order.');
        abort_if($attempt->gateway_order_id !== null && $attempt->gateway_order_id !== $orderId, 422, 'Gateway order did not match.');
        $identity = ['gateway_link_id' => $linkId, 'gateway_order_id' => $orderId];

        if ($status === 'paid' || str_starts_with($status, 'refund_')) {
            $paymentId = $update['payment_id'];
            $refund = in_array($status, ['paid', 'refund_processed'], true) ? $update['refunded_amount'] : (int) $attempt->refunded_amount;
            abort_unless(is_string($paymentId) && $paymentId !== '' && ($attempt->gateway_payment_id === null || $attempt->gateway_payment_id === $paymentId)
                && is_int($refund) && $refund >= 0 && $refund <= (int) $attempt->amount, 422, 'Payment or refund details did not match the order.');
            $refunded = max((int) $attempt->refunded_amount, $refund);
            $confirmedAt = $this->gatewayTime($update['confirmed_at'] ?? null);
            $confirmation = [];
            if ($confirmedAt && $attempt->confirmation_time_source !== 'gateway') {
                $confirmation = ['confirmed_at' => $confirmedAt, 'confirmation_time_source' => 'gateway'];
            } elseif ($attempt->confirmed_at === null && $status === 'paid') {
                $confirmation = ['confirmed_at' => now('UTC'), 'confirmation_time_source' => 'recorded'];
            }

            return [
                ...$identity,
                ...$confirmation,
                'status' => $refunded === (int) $attempt->amount ? 'refunded' : ($refunded > 0 ? 'partially_refunded' : 'paid'),
                'gateway_payment_id' => $paymentId,
                'method' => $update['method'] ?? $attempt->method,
                'refunded_amount' => $refunded,
            ];
        }

        if (in_array($attempt->status, [...self::CAPTURED, ...self::CLOSED], true)) {
            return [];
        }
        if (in_array($status, ['processing', 'failed'], true)) {
            return $this->activityChanges($attempt, $update, $identity);
        }
        $url = $update['checkout_url'] ?? $attempt->checkout_url;
        abort_if($status === 'pending' && ! $url, 502, 'The gateway did not return a usable checkout URL.');
        if ($status === 'pending' && in_array($attempt->status, ['processing', 'failed', 'review'], true)) {
            $status = $attempt->status;
        }

        return [...$identity, 'status' => $status, 'checkout_url' => $url];
    }

    private function gatewayTime(mixed $seconds): ?string
    {
        if (! is_int($seconds) || $seconds <= 0 || $seconds > now('UTC')->addMinutes(5)->timestamp) {
            return null;
        }

        return Carbon::createFromTimestampUTC($seconds)->toDateTimeString();
    }

    private function activityChanges(object $attempt, array $update, array $identity): array
    {
        $status = $update['status'];
        $paymentId = $update['payment_id'];
        $timestamp = $update['occurred_at'];
        abort_unless(is_string($paymentId) && $paymentId !== '' && is_int($timestamp) && $timestamp > 0, 422, 'Invalid payment activity.');
        if ($attempt->status === 'review' || $timestamp < (int) $attempt->activity_at
            || ($attempt->status === 'failed' && $attempt->activity_payment_id === $paymentId && $status === 'processing' && $timestamp === (int) $attempt->activity_at)
            || ($attempt->status === 'processing' && $attempt->activity_payment_id !== $paymentId && $status === 'failed')) {
            return [];
        }

        return [...$identity, 'status' => $status, 'activity_payment_id' => $paymentId, 'activity_at' => $timestamp];
    }

    private function recordRefund(object $attempt, array $update): bool
    {
        $id = $update['refund_id'];
        $amount = $update['refund_amount'];
        $status = substr($update['status'], strlen('refund_'));
        abort_unless(is_string($id) && $id !== '' && strlen($id) <= 100 && is_int($amount)
            && $amount > 0 && $amount <= (int) $attempt->amount, 422, 'Invalid refund details.');
        $key = ['provider' => $attempt->provider, 'gateway_refund_id' => $id];
        $query = DB::table('order_payment_refunds');
        $previous = (clone $query)->where($key)->first();
        if ($previous) {
            abort_unless((int) $previous->payment_attempt_id === (int) $attempt->id && (int) $previous->amount === $amount, 422, 'Refund reference did not match.');
            if ($previous->status === $status || $previous->status === 'processed' || ($previous->status === 'failed' && $status === 'pending')) {
                return false;
            }

            $query->where($key)->update(['status' => $status, 'updated_at' => now('UTC')]);
        } else {
            $query->insert([...$key, 'payment_attempt_id' => $attempt->id, 'amount' => $amount, 'status' => $status, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
        }

        return true;
    }

    private function summary(object $attempt): array
    {
        $checkoutUrl = in_array($attempt->status, ['pending', 'failed'], true) ? $attempt->checkout_url : null;

        return [
            'provider' => $attempt->provider,
            'tracking_id' => $attempt->reference,
            'mode' => $attempt->mode,
            'method' => $attempt->method,
            'status' => $attempt->status,
            'amount' => (int) $attempt->amount,
            'currency' => $attempt->currency,
            'checkout_url' => $checkoutUrl,
            'share_url' => $checkoutUrl ? rtrim(config('app.url'), '/').URL::signedRoute('orders.open-payment', ['reference' => $attempt->reference], absolute: false) : null,
            ...$this->linkTracking($attempt),
            'payment_reference' => $attempt->gateway_payment_id,
            'refunded_amount' => (int) $attempt->refunded_amount,
        ];
    }

    /** @return array{opened_at: ?string, advance_percent: ?int} */
    private function linkTracking(object $attempt): array
    {
        $openedAt = $attempt->opened_at ?? null;
        $advancePercent = $attempt->advance_percent ?? null;

        return [
            'opened_at' => $openedAt === null ? null : Carbon::parse($openedAt, 'UTC')->toISOString(),
            'advance_percent' => $advancePercent === null ? null : (int) $advancePercent,
        ];
    }

    public function openLink(string $reference, OrderTrackingService $tracking, bool $recordVisit): string
    {
        $attempt = DB::table('order_payment_attempts')->where('reference', $reference)->where('mode', 'online')->first();
        abort_unless($attempt, 404);

        return DB::transaction(function () use ($attempt, $tracking, $recordVisit): string {
            DB::table('admin_orders')->lockForUpdate()->find($attempt->order_id);
            $query = DB::table('order_payment_attempts')->where('id', $attempt->id);
            $current = (clone $query)->lockForUpdate()->first();
            if (! in_array($current->status, ['pending', 'failed'], true) || ! $current->checkout_url
                || (int) $current->amount > $this->remaining($current->order_id)) {
                return $tracking->link($current->order_id);
            }

            if ($recordVisit && $current->opened_at === null) {
                $query->update(['opened_at' => now('UTC')]);
            }

            return $current->checkout_url;
        }, 3);
    }

    private function advanceMatches(object $attempt, ?int $percent): bool
    {
        return $percent === ($attempt->advance_percent === null ? null : (int) $attempt->advance_percent);
    }

    private function validateAdvance(int $orderId, int $balance, int $amount, ?int $percent): void
    {
        if ($percent === null) {
            return;
        }

        $total = $this->orderTotals([$orderId])->get($orderId, 0);
        $target = intdiv($total, 100) * $percent + intdiv(($total % 100) * $percent + 99, 100);
        abort_unless($amount === $target - ($total - $balance), 422, 'The advance amount no longer matches the order. Refresh and try again.');
    }

    private function remaining(int $orderId): int
    {
        $total = $this->orderTotals([$orderId])->get($orderId, 0);
        $collected = DB::table('order_payment_attempts')->where('order_id', $orderId)->whereIn('status', self::CAPTURED)->sum('amount');

        return max(0, $total - (int) $collected);
    }

    private function orderTotals(array $orderIds): Collection
    {
        $totals = collect();
        foreach (DB::table('admin_order_items')->whereIn('order_id', $orderIds)->get(['order_id', 'unit_price', 'quantity']) as $line) {
            $amount = $totals->get($line->order_id, 0);
            [$rupees, $paise] = explode('.', (string) $line->unit_price.'.');
            $unit = (int) $rupees * 100 + (int) str_pad($paise, 2, '0');
            $quantity = (int) $line->quantity;
            abort_if($unit > 0 && $quantity > intdiv(PHP_INT_MAX - $amount, $unit), 422, 'This order amount is too large.');
            $totals->put($line->order_id, $amount + $unit * $quantity);
        }

        return $totals;
    }

    private function gateway(string $provider): ?PaymentGateway
    {
        $driver = config('payments.drivers')[$provider] ?? null;

        return $driver ? app($driver) : null;
    }
}
