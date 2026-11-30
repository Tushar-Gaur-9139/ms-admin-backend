<?php

return [
    'customer_email' => env('ORDER_CUSTOMER_EMAIL', false),
    'admin_emails' => env('ALERT_ADMIN_EMAILS', ''),
    'sales_emails' => env('ALERT_SALES_EMAILS', ''),
    'admin_whatsapp' => env('ALERT_ADMIN_WHATSAPP', ''),
    'sales_whatsapp' => env('ALERT_SALES_WHATSAPP', ''),
    'twilio' => [
        'account_sid' => env('ALERT_TWILIO_ACCOUNT_SID'),
        'auth_token' => env('ALERT_TWILIO_AUTH_TOKEN'),
        'sender' => env('ALERT_TWILIO_WHATSAPP_FROM'),
        'stock_template' => env('ALERT_TWILIO_STOCK_TEMPLATE'),
        'order_template' => env('ALERT_TWILIO_ORDER_TEMPLATE'),
    ],
];
