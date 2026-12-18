<?php

use App\Services\PaymentStatusDetails;

it('explains each payment state and only allows safe payment actions', function (string $status, bool $canPay): void {
    $details = PaymentStatusDetails::forPayment(['status' => $status, 'balance_due' => 1000]);
    expect($details['label'])->not->toBeEmpty();
    expect($details['message'])->not->toBeEmpty();
    expect($details['next_action'])->not->toBeEmpty();
    expect($details['can_pay'])->toBe($canPay);
})->with([
    ['unpaid', true], ['creating', true], ['pending', true], ['failed', true],
    ['partially_paid', true], ['expired', true], ['cancelled', true],
    ['processing', false], ['paid', false], ['review', false],
    ['partially_refunded', false], ['refunded', false], ['unexpected', false],
]);

it('highlights pending and failed refunds without asking for payment again', function (string $refundStatus): void {
    $details = PaymentStatusDetails::forPayment([
        'status' => 'partially_paid', 'balance_due' => 1000,
        'refunds' => [['status' => $refundStatus, 'amount' => 500]],
    ]);
    expect($details['code'])->toBe('refund_'.$refundStatus);
    expect($details['can_pay'])->toBeFalse();
})->with(['pending', 'failed']);

it('blocks another payment while an installment is processing or no balance remains', function (): void {
    expect(PaymentStatusDetails::forPayment(['status' => 'partially_paid', 'attempt_status' => 'processing', 'balance_due' => 1000]))
        ->toMatchArray(['code' => 'processing', 'can_pay' => false]);
    expect(PaymentStatusDetails::forPayment(['status' => 'pending', 'balance_due' => 0])['can_pay'])->toBeFalse();
});
