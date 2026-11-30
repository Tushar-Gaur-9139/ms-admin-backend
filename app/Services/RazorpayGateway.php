<?php

namespace App\Services;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

class RazorpayGateway implements PaymentGateway
{
    public function configured(): bool
    {
        return (bool) (config('payments.razorpay.key_id') && config('payments.razorpay.key_secret') && config('payments.razorpay.webhook_secret'));
    }

    public function checkout(string $reference, int $amount, string $currency, string $description, ?string $linkId = null, ?string $returnUrl = null): array
    {
        try {
            $http = $this->client();
            if ($linkId !== null) {
                $link = $this->fetchLink($http, $linkId);
            } else {
                $lookup = $http->get('payment_links', ['reference_id' => $reference]);
                abort_unless($lookup->successful() && is_array($lookup->json('payment_links')), 502, 'Could not check the payment link. Try again.');
                $link = collect($lookup->json('payment_links'))->firstWhere('reference_id', $reference);
            }

            if ($link === null) {
                $response = $http->post('payment_links', [
                    'amount' => $amount,
                    'currency' => $currency,
                    'reference_id' => $reference,
                    'description' => $description,
                    'accept_partial' => false,
                    'expire_by' => now()->addDays(7)->timestamp,
                    'notify' => ['sms' => false, 'email' => false],
                    'reminder_enable' => false,
                    ...($returnUrl ? ['callback_url' => $returnUrl, 'callback_method' => 'get'] : []),
                ]);
                abort_unless($response->successful(), 502, 'Could not create the payment link. Retry to recover the same reference.');
                $link = $response->json();
            } elseif ($linkId === null && ($link['status'] ?? null) === 'paid') {
                $link = $this->fetchLink($http, (string) ($link['id'] ?? ''));
            }

            abort_unless(is_array($link) && ($link['reference_id'] ?? null) === $reference, 502, 'Payment gateway returned an unexpected reference.');
            $payment = [];
            if (($link['status'] ?? null) === 'paid') {
                $paymentId = data_get($link, 'payments.0.payment_id');
                abort_unless(is_string($paymentId) && preg_match('/^pay_[a-zA-Z0-9]+$/D', $paymentId), 502, 'The captured payment could not be verified. Try again.');
                $response = $http->get('payments/'.$paymentId);
                abort_unless($response->successful() && is_array($response->json()), 502, 'The captured payment could not be verified. Try again.');
                $payment = $response->json();
            }

            return $this->updateFromLink($link, $payment);
        } catch (ConnectionException) {
            abort(502, 'Payment gateway connection timed out. Retry to recover the same reference.');
        }
    }

    public function callbackPaymentId(Request $request, string $reference, string $linkId): string
    {
        $secret = config('payments.razorpay.key_secret');
        abort_unless(is_string($secret) && $secret !== '', 503);
        $paymentId = $request->query('razorpay_payment_id');
        $signature = $request->query('razorpay_signature');
        abort_unless(
            is_string($paymentId) && preg_match('/^pay_[a-zA-Z0-9]{1,95}$/D', $paymentId)
            && is_string($signature)
            && $request->query('razorpay_payment_link_id') === $linkId
            && $request->query('razorpay_payment_link_reference_id') === $reference
            && $request->query('razorpay_payment_link_status') === 'paid',
            403,
        );
        $signed = implode('|', [$linkId, $reference, 'paid', $paymentId]);
        abort_unless(hash_equals(hash_hmac('sha256', $signed, $secret), $signature), 403);

        return $paymentId;
    }

    private function fetchLink(PendingRequest $http, string $linkId): array
    {
        abort_unless(preg_match('/^plink_[a-zA-Z0-9]+$/D', $linkId), 502, 'The gateway returned an invalid payment link identifier.');
        $response = $http->get('payment_links/'.$linkId);
        abort_unless($response->successful() && is_array($response->json()) && $response->json('id') === $linkId, 502, 'The payment link could not be verified. Try again.');

        return $response->json();
    }

    public function verifyPayment(string $reference, string $linkId, string $paymentId): array
    {
        abort_unless(preg_match('/^pay_[a-zA-Z0-9]{1,95}$/D', $paymentId), 422, 'Enter a valid Razorpay Payment ID.');
        try {
            $http = $this->client();
            $result = $http->get('payments/'.$paymentId);
            abort_if(in_array($result->status(), [400, 404], true), 422, 'Razorpay could not find that Payment ID.');
            abort_unless($result->successful() && is_array($result->json()), 502, 'Could not verify payment with Razorpay. Try again.');
            $payment = $result->json();
            abort_unless(($payment['id'] ?? null) === $paymentId && ($payment['captured'] ?? null) === true, 409, 'This payment has not been captured yet.');
            $link = $this->fetchLink($http, $linkId);
            abort_unless(($link['reference_id'] ?? null) === $reference && ($link['status'] ?? null) === 'paid'
                && collect($link['payments'] ?? [])->contains('payment_id', $paymentId), 422, 'This payment does not belong to the selected installment.');

            return $this->updateFromLink($link, $payment);
        } catch (ConnectionException) {
            abort(502, 'Razorpay verification timed out. Try again.');
        }
    }

    public function webhook(Request $request): ?array
    {
        $secret = config('payments.razorpay.webhook_secret');
        abort_unless(is_string($secret) && $secret !== '', 503);
        $signature = (string) $request->header('X-Razorpay-Signature');
        abort_unless(hash_equals(hash_hmac('sha256', $request->getContent(), $secret), $signature), 403, 'Invalid webhook signature.');

        $payload = json_decode($request->getContent(), true);
        abort_unless(is_array($payload), 422, 'Invalid webhook payload.');
        $event = $payload['event'] ?? null;
        $refundStatus = match ($event) {
            'refund.created' => 'refund_pending',
            'refund.failed' => 'refund_failed',
            'refund.processed' => 'refund_processed',
            default => null,
        };
        $activity = match ($event) {
            'payment.authorized' => 'processing',
            'payment.failed' => 'failed',
            'payment.captured' => 'capture_check',
            default => null,
        };
        if ($refundStatus === null && $activity === null && ! in_array($event, ['payment_link.paid', 'payment_link.expired', 'payment_link.cancelled', 'payment_link.partially_paid'], true)) {
            return null;
        }

        $eventId = $request->header('X-Razorpay-Event-Id');
        abort_unless(is_string($eventId) && $eventId !== '' && strlen($eventId) <= 150, 422, 'Missing or invalid webhook event ID.');
        $payment = data_get($payload, 'payload.payment.entity', []);
        abort_unless(is_array($payment), 422);

        if ($refundStatus !== null) {
            if (($payment['captured'] ?? false) !== true) {
                return null;
            }

            $refund = data_get($payload, 'payload.refund.entity', []);
            abort_unless(is_array($refund) && ($refund['payment_id'] ?? null) === ($payment['id'] ?? null)
                && ($refund['currency'] ?? null) === ($payment['currency'] ?? null), 422, 'Refund did not match the gateway payment.');

            return [
                'event_id' => $eventId,
                'payment_id' => $payment['id'] ?? null,
                'gateway_order_id' => $payment['order_id'] ?? null,
                'amount' => $payment['amount'] ?? null,
                'currency' => $payment['currency'] ?? null,
                'refunded_amount' => $payment['amount_refunded'] ?? null,
                'refund_id' => $refund['id'] ?? null,
                'refund_amount' => $refund['amount'] ?? null,
                'occurred_at' => $payload['created_at'] ?? null,
                'status' => $refundStatus,
            ];
        }
        if ($activity !== null) {
            abort_unless(($payment['status'] ?? null) === substr($event, strlen('payment.'))
                && is_int($payload['created_at'] ?? null), 422, 'Invalid payment activity.');
            abort_if($activity === 'capture_check' && ($payment['captured'] ?? false) !== true, 422, 'Payment has not been captured.');

            return [
                'event_id' => $eventId,
                'gateway_order_id' => $payment['order_id'] ?? null,
                'payment_id' => $payment['id'] ?? null,
                'amount' => $payment['amount'] ?? null,
                'currency' => $payment['currency'] ?? null,
                'occurred_at' => $payload['created_at'],
                'status' => $activity,
            ];
        }

        $link = data_get($payload, 'payload.payment_link.entity');
        abort_unless(is_array($link) && $event === 'payment_link.'.($link['status'] ?? ''), 422, 'Unexpected payment link event.');

        return ['event_id' => $eventId, 'occurred_at' => $payload['created_at'] ?? null, ...$this->updateFromLink($link, $payment)];
    }

    public function locatePayment(string $paymentId): ?array
    {
        abort_unless(preg_match('/^pay_[a-zA-Z0-9]+$/D', $paymentId), 422, 'Invalid gateway payment identifier.');
        try {
            $response = $this->client()->timeout(3)->connectTimeout(2)->get('payment_links', ['payment_id' => $paymentId]);
            abort_unless($response->successful() && is_array($response->json('payment_links')), 502, 'Could not associate the payment with a checkout link.');
            $links = $response->json('payment_links');
            abort_if(count($links) > 1, 422, 'Payment matched more than one checkout link.');

            $link = $links[0] ?? null;

            return $link ? [
                'reference' => $link['reference_id'] ?? null,
                'link_id' => $link['id'] ?? null,
                'gateway_order_id' => $link['order_id'] ?? null,
                'amount' => $link['amount'] ?? null,
                'currency' => $link['currency'] ?? null,
            ] : null;
        } catch (ConnectionException) {
            abort(502, 'Could not associate the payment with a checkout link. Try again.');
        }
    }

    private function client(): PendingRequest
    {
        abort_unless($this->configured(), 503, 'Razorpay is not configured.');

        return Http::baseUrl('https://api.razorpay.com/v1')->acceptJson()->connectTimeout(4)->timeout(10)
            ->withBasicAuth(config('payments.razorpay.key_id'), config('payments.razorpay.key_secret'));
    }

    private function updateFromLink(array $link, array $payment): array
    {
        $status = match ($link['status'] ?? null) {
            'created' => 'pending',
            'paid' => 'paid',
            'expired' => 'expired',
            'cancelled' => 'cancelled',
            default => 'review',
        };
        if ($status === 'paid') {
            abort_unless(
                ($payment['captured'] ?? false) === true
                    && in_array($payment['status'] ?? null, ['captured', 'refunded'], true)
                    && ! empty($payment['id'])
                    && ! empty($link['order_id'])
                    && $link['order_id'] === ($payment['order_id'] ?? null)
                    && ($link['amount_paid'] ?? null) === ($link['amount'] ?? null)
                    && ($payment['amount'] ?? null) === ($link['amount'] ?? null)
                    && ($payment['currency'] ?? null) === ($link['currency'] ?? null),
                422,
                'Captured payment did not match the payment link.',
            );
        }

        $url = $link['short_url'] ?? null;
        if (! is_string($url) || parse_url($url, PHP_URL_SCHEME) !== 'https' || ! in_array(parse_url($url, PHP_URL_HOST), ['rzp.io', 'razorpay.me', 'razorpay.com'], true)) {
            $url = null;
        }

        return [
            'reference' => $link['reference_id'] ?? null,
            'link_id' => $link['id'] ?? null,
            'gateway_order_id' => ($link['order_id'] ?? '') ?: null,
            'payment_id' => $status === 'paid' ? $payment['id'] : null,
            'method' => is_string($payment['method'] ?? null) && preg_match('/^[a-z0-9_]{1,32}$/D', $payment['method']) ? $payment['method'] : null,
            'checkout_url' => $url,
            'amount' => $link['amount'] ?? null,
            'currency' => $link['currency'] ?? null,
            'refunded_amount' => $status === 'paid' ? ($payment['amount_refunded'] ?? 0) : 0,
            'confirmed_at' => $status === 'paid' ? ($link['updated_at'] ?? null) : null,
            'status' => $status,
        ];
    }
}
