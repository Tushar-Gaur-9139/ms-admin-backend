<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $heading }}</title>
</head>
<body style="margin:0;background:#f4f5f0;color:#20251b;font:15px/1.5 Arial,sans-serif">
    <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="background:#f4f5f0">
        <tr>
            <td align="center" style="padding:24px 12px">
                <table role="presentation" width="100%" cellspacing="0" cellpadding="0" style="max-width:620px;background:#ffffff;border:1px solid #dce1d4">
                    <tr>
                        <td style="padding:18px 24px;background:#26301f;color:#ffffff;font-size:17px;font-weight:bold">M.S. Enterprises</td>
                    </tr>
                    <tr>
                        <td style="padding:24px">
                            <h1 style="margin:0 0 8px;font-size:25px;line-height:1.25">{{ $heading }}</h1>
                            <p style="margin:0 0 20px">{{ $intro }}</p>
                            <p style="margin:0 0 12px"><strong>Order #{{ $order->id }}</strong><br>{{ $order->customer_name }}</p>
                            <table width="100%" cellspacing="0" cellpadding="0" style="border-collapse:collapse;font-size:14px">
                                <thead>
                                    <tr style="background:#ecf0e6">
                                        <th scope="col" align="left" style="padding:10px 8px">Part</th>
                                        <th scope="col" align="right" style="padding:10px 8px">Qty</th>
                                        <th scope="col" align="right" style="padding:10px 8px">Unit price</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @foreach ($items as $item)
                                        <tr>
                                            <td style="padding:10px 8px;border-bottom:1px solid #dce1d4;overflow-wrap:anywhere">
                                                {{ $item->name }}
                                                @if ($item->sku)
                                                    <br><span style="color:#525b4a">{{ $item->sku }}</span>
                                                @endif
                                            </td>
                                            <td align="right" style="padding:10px 8px;border-bottom:1px solid #dce1d4">{{ $item->quantity }}</td>
                                            <td align="right" style="padding:10px 8px;border-bottom:1px solid #dce1d4;white-space:nowrap">₹{{ number_format((float) $item->unit_price, 2) }}</td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                            <p style="margin:20px 0 0">{{ $nextStep }}</p>
                            @if ($trackingLink)
                                <p style="margin:16px 0 0"><a href="{{ $trackingLink }}" style="display:inline-block;background:#26301f;color:#fff;padding:10px 16px;text-decoration:none">Track your order</a></p>
                            @endif
                        </td>
                    </tr>
                </table>
            </td>
        </tr>
    </table>
</body>
</html>
