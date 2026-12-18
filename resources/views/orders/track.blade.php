<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <title>Track order #{{ $order->id }} | M.S. Enterprises</title>
    <style>
        body { background:#f4f5f0; color:#20251b; font:1rem/1.5 system-ui,sans-serif; margin:0; }
        main { box-sizing:border-box; max-width:36rem; width:calc(100% - 24px); margin:2rem auto; padding:clamp(1rem, 5vw, 2rem); background:#fff; border:1px solid #dce1d4; border-radius:24px; box-shadow:0 14px 42px #28371c12; }
        h1 { margin:.4rem 0; font-size:1.8rem; }
        ol { padding-left:1.5rem; }
        li { padding:.65rem; border-top:1px solid #dce1d4; }
        li[aria-current] { background:#edf1e6; font-weight:bold; }
        time { display:block; color:#525b4a; font-weight:normal; font-size:.9rem; }
        table { width:100%; border-collapse:collapse; }
        th, td { padding:.6rem; border-top:1px solid #dce1d4; text-align:left; }
        th:last-child, td:last-child { text-align:right; }
        .pay { display:inline-block; color:#fff; background:#42572a; padding:.65rem 1rem; border-radius:10px; text-decoration:none; font-weight:650; }
    </style>
</head>
<body>
    <main>
        <strong>M.S. Enterprises</strong>
        <h1>Order #{{ $order->id }}</h1>
        <p>Current status <strong>{{ ucfirst(str_replace('_', ' ', $order->status)) }}</strong></p>
        @if ($order->tracking_number)
            <p>Courier tracking number <strong>{{ $order->tracking_number }}</strong></p>
        @endif
        @include('orders.payment-status')
        <ol aria-label="Order timeline">
            @foreach ($stages as $stage)
                <li @if ($stage === $order->status) aria-current="step" @endif>
                    {{ ucfirst($stage) }}
                    @if ($event = $timeline->get($stage))
                        <time datetime="{{ $event->created_at }}">{{ \Illuminate\Support\Carbon::parse($event->created_at)->setTimezone('Asia/Kolkata')->format('d M Y, g:i:s A') }} IST</time>
                    @else
                        <span> · Pending</span>
                    @endif
                </li>
            @endforeach
        </ol>
        <h2>Order items</h2>
        <p>{{ $items->count() }} {{ \Illuminate\Support\Str::plural('part', $items->count()) }} · {{ $items->sum('quantity') }} {{ \Illuminate\Support\Str::plural('piece', $items->sum('quantity')) }}</p>
        <table aria-label="Ordered parts">
            <thead><tr><th scope="col">Part</th><th scope="col">Quantity</th></tr></thead>
            <tbody>
                @foreach ($items as $item)
                    <tr>
                        <td>{{ $item->name }} @if ($item->sku)<br><small>SKU {{ $item->sku }}</small>@endif</td>
                        <td>{{ $item->quantity }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </main>
    <script>
        const paymentStatus = document.getElementById('order-payment-status')
        let refreshing = false
        async function refreshPaymentStatus() {
            if (refreshing || document.hidden) return
            refreshing = true
            try {
                const response = await fetch(location.href, {
                    headers: { 'X-Order-Payment-Status': '1' },
                    cache: 'no-store',
                })
                if (response.status === 403) {
                    clearInterval(paymentRefreshTimer)
                    document.removeEventListener('visibilitychange', refreshPaymentStatus)
                    paymentStatus.textContent = 'This tracking link has expired.'
                    return
                }
                if (!response.ok) return
                const page = new DOMParser().parseFromString(await response.text(), 'text/html')
                const update = page.getElementById('order-payment-status')
                if (update && update.innerHTML !== paymentStatus.innerHTML) {
                    paymentStatus.replaceChildren(...update.childNodes)
                }
            } catch {
                // Keep the last confirmed status while the connection is unavailable.
            } finally {
                refreshing = false
            }
        }
        const paymentRefreshTimer = setInterval(refreshPaymentStatus, 5000)
        document.addEventListener('visibilitychange', refreshPaymentStatus)
    </script>
</body>
</html>
