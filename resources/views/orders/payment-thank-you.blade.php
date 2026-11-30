<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Payment receipt | M.S. Enterprises</title>
    <style>
        :root { color-scheme: light; font-family: system-ui,sans-serif; color:#20251b; background:#f4f5f0; }
        body { margin:0; padding:clamp(18px,6vw,72px) 14px; }
        main { box-sizing:border-box; width:min(100%, 520px); margin:auto; padding:clamp(20px,5vw,38px); background:#fff; border:1px solid #dce1d4; border-radius:24px; box-shadow:0 14px 42px #28371c12; }
        .brand { color:#526735; font-weight:750; margin:0 0 22px; }
        h1 { font-size:clamp(1.65rem,5vw,2.3rem); letter-spacing:-.04em; line-height:1.15; margin:0 0 12px; }
        p { line-height:1.55; margin:0 0 18px; }
        dl { margin:0 0 24px; padding:2px 14px; background:#f5f6f1; border:1px solid #dce1d4; border-radius:12px; }
        dl div { display:grid; grid-template-columns:minmax(0,1fr) minmax(0,1.2fr); gap:10px; padding:10px 0; }
        dl div + div { border-top:1px solid #dce1d4; }
        dt { color:#4b5543; }
        dd { margin:0; text-align:right; font-weight:650; overflow-wrap:anywhere; font-variant-numeric:tabular-nums; }
        .actions { display:flex; flex-wrap:wrap; gap:8px; }
        a { display:inline-block; background:#42572a; color:#fff; padding:10px 16px; border-radius:10px; text-decoration:none; font-weight:650; }
        a.secondary { background:#fff; color:#42572a; border:1px solid #8b9d77; }
        a:focus-visible { outline:2px solid #42572a; outline-offset:3px; }
    </style>
</head>
<body>
    <main>
        <p class="brand">M.S. Enterprises</p>
        @if ($payment['status'] === 'pending')
            <h1>Verifying your payment</h1>
            <p>We’re checking the payment with the gateway. You can check again or track your order.</p>
        @elseif (in_array($payment['status'], ['refunded', 'partially_refunded'], true))
            <h1>{{ $payment['status'] === 'refunded' ? 'Payment refunded' : 'Payment partially refunded' }}</h1>
            <p>View your order for the latest payment and refund details.</p>
        @else
            <h1>Thank you for your payment</h1>
            <p>{{ $payment['balance'] > 0 ? 'We received your installment.' : 'Your order payment is complete.' }}</p>
        @endif
        <dl>
            <div><dt>Order</dt><dd>#{{ $payment['order_id'] }}</dd></div>
            @if ($payment['payment_id'])
                <div><dt>Payment amount</dt><dd>₹{{ number_format($payment['amount'] / 100, 2) }}</dd></div>
                <div><dt>Payment ID</dt><dd>{{ $payment['payment_id'] }}</dd></div>
            @endif
            <div><dt>Balance due</dt><dd>₹{{ number_format($payment['balance'] / 100, 2) }}</dd></div>
            <div><dt>Tracking ID</dt><dd>{{ $payment['tracking_id'] }}</dd></div>
        </dl>
        <div class="actions">
            <a href="{{ $trackingUrl }}">Track your order</a>
            @if ($payment['status'] === 'pending')
                <a class="secondary" href="">Check again</a>
            @endif
        </div>
    </main>
</body>
</html>
