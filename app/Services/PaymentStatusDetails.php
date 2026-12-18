<?php

namespace App\Services;

class PaymentStatusDetails
{
    public static function forPayment(array $payment): array
    {
        $status = $payment['status'] ?? 'unpaid';
        $active = $payment['attempt_status'] ?? null;
        $balance = $payment['balance_due'] ?? $payment['amount'] ?? 0;
        $refunds = collect($payment['refunds'] ?? []);
        $refundStatus = $refunds->contains('status', 'pending') ? 'refund_pending'
            : ($refunds->contains('status', 'failed') ? 'refund_failed' : null);
        $display = $status === 'review' ? 'review' : ($refundStatus ?? ($active === 'processing' ? 'processing' : $status));
        [$label, $message, $next] = match ($display) {
            'unpaid' => ['Payment not started', 'No payment has been confirmed for this order.', 'Choose a payment method when you are ready.'],
            'creating' => ['Confirming payment link', 'The payment link setup has not been confirmed yet. A timeout does not mean the payment failed.', 'Check the status first. Retry uses the same payment reference.'],
            'pending' => ['Awaiting payment confirmation', 'The payment link is ready, but payment has not been confirmed.', 'If your account was debited, check the status before paying again.'],
            'processing' => ['Payment processing', 'Your payment was authorised and is awaiting confirmation. It is not marked paid yet.', 'Do not pay again. Check the status or contact support with your tracking reference.'],
            'failed' => ['Payment attempt failed', 'The provider reported a failed attempt. A late confirmation can still arrive.', 'Check the status first, especially if money was debited. You can then retry the same link.'],
            'paid' => ['Payment received', 'The payment has been confirmed.', 'No further payment is needed. You can track your delivery.'],
            'partially_paid' => ['Part payment received', 'A payment has been confirmed; the remaining balance is shown separately.', 'Pay only the outstanding balance.'],
            'expired' => ['Payment link expired', 'This payment link can no longer be used.', 'Check the latest status before requesting a new link for the remaining balance.'],
            'cancelled' => ['Payment link cancelled', 'The payment link was cancelled. This does not cancel your order.', 'Contact support if money was debited; otherwise request a new link when ready.'],
            'review' => ['Payment needs review', 'The payment records need reconciliation before more money can be collected.', 'Do not pay again. Contact support with the order and payment tracking references.'],
            'partially_refunded' => ['Partial refund processed', 'Part of the confirmed payment has been refunded. Bank posting time can vary.', 'Check the refunded amount and original payment method.'],
            'refunded' => ['Refund processed', 'The provider reports that the full confirmed amount has been refunded. Bank posting time can vary.', 'Check the original payment method; contact support if the credit is missing.'],
            'refund_pending' => ['Refund processing', 'A refund has been requested but has not been confirmed as processed.', 'Wait for the refund update. Do not make another payment.'],
            'refund_processed' => ['Refund processed', 'The provider confirmed that this refund was processed.', 'Check the original payment method for the refund credit.'],
            'refund_failed' => ['Refund needs attention', 'The provider reported a failed refund. That refund is not confirmed as returned.', 'Contact support with the refund tracking reference. The sales team must review it.'],
            default => ['Payment status unavailable', 'We could not determine a safe next payment action.', 'Check the status or contact support before paying again.'],
        };
        $canPay = $balance > 0 && $refundStatus === null && ($payment['refunded_amount'] ?? 0) === 0
            && in_array($status, ['unpaid', 'creating', 'pending', 'failed', 'partially_paid', 'expired', 'cancelled'], true)
            && ! in_array($active, ['processing', 'review'], true);

        return ['code' => $display, 'label' => $label, 'message' => $message, 'next_action' => $next, 'can_pay' => $canPay];
    }
}
