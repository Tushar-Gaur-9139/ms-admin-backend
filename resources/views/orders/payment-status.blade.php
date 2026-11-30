<section id="order-payment-status" aria-label="Payment status" aria-live="polite">
    @if ($payment && $payment['status'] !== 'creating')
        <p>Payment <strong>{{ match ($payment['status']) {
            'review' => 'Needs review',
            'partially_paid' => 'Partially paid',
            'partially_refunded' => 'Partially refunded',
            default => ucfirst($payment['status']),
        } }}</strong></p>
        @if ($payment['attempt_status'] && $payment['attempt_status'] !== $payment['status'] && $payment['attempt_status'] !== 'creating')
            <p>Current installment <strong>{{ ucfirst($payment['attempt_status']) }}</strong></p>
        @endif
        <p>Payment mode <strong>{{ ucfirst($payment['mode']) }}</strong></p>
        <p>Paid <strong>₹{{ number_format($payment['paid_amount'] / 100, 2) }}</strong> · Balance due <strong>₹{{ number_format($payment['balance_due'] / 100, 2) }}</strong></p>
        @if ($payment['share_url'])
            <p><a class="pay" href="{{ $payment['share_url'] }}" rel="noreferrer">{{ $payment['attempt_status'] === 'failed' ? 'Retry payment' : 'Pay' }} ₹{{ number_format($payment['amount'] / 100, 2) }}</a></p>
        @endif
        @foreach ($payment['refunds'] as $refund)
            <p>Refund of ₹{{ number_format($refund['amount'] / 100, 2) }} <strong>{{ ucfirst($refund['status']) }}</strong></p>
        @endforeach
        @if ($payment['receipts']->isNotEmpty())
            <h2>Payment receipts</h2>
            <ul>
                @foreach ($payment['receipts'] as $receipt)
                    <li>
                        <strong>₹{{ number_format($receipt['amount'] / 100, 2) }}</strong>
                        · {{ ucfirst($receipt['mode']) }}
                        @if ($receipt['method']) · {{ strtoupper(str_replace('_', ' ', $receipt['method'])) }} @endif
                        <br><small>Tracking ID {{ $receipt['tracking_id'] }}</small>
                        @if ($receipt['confirmed_at'])
                            <time datetime="{{ $receipt['confirmed_at'] }}">{{ $receipt['confirmation_time_source'] === 'gateway' ? 'Gateway confirmed' : 'Payment recorded' }} {{ \Illuminate\Support\Carbon::parse($receipt['confirmed_at'])->setTimezone('Asia/Kolkata')->format('d M Y, g:i:s A') }} IST</time>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    @endif
</section>
