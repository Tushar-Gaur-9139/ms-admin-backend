<?php

namespace App\Services;

use App\Jobs\SendBusinessAlert;
use App\Models\Customer;
use App\Models\ItemDetail;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;

class BusinessAlertService
{
    public function lowStock(ItemDetail $item): void
    {
        $this->staff(
            'Low stock: '.$item->name,
            "{$item->name} has {$item->quantity} pieces remaining. Alert quantity: {$item->alert_quantity}.",
            'stock_template',
            [$item->name, (string) $item->quantity, (string) $item->alert_quantity],
        );
    }

    public function orderPlaced(Customer $customer, int $orderId): void
    {
        $customerName = $customer->business_name ?: $customer->name;
        $subject = 'Order #'.$orderId.' confirmed';
        if (config('business_alerts.customer_email') && filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
            $this->queue(new SendBusinessAlert(
                $customer->email,
                $subject,
                "Hi {$customerName}, your order #{$orderId} is confirmed.",
                orderId: $orderId,
                customerConfirmation: true,
            ));
        }

        $this->staff(
            'New order #'.$orderId,
            "Order #{$orderId} for {$customerName} is ready to process.",
            'order_template',
            [(string) $orderId, $customerName],
            includeSales: true,
            orderId: $orderId,
        );
    }

    public function orderStatusChanged(Customer $customer, int $orderId, string $status, string $trackingLink): void
    {
        $delivery = DB::table('admin_orders')->where('id', $orderId)->value('delivery_address');
        if ($delivery) {
            $customer = clone $customer;
            $customer->email = json_decode($delivery, true)['email'] ?? $customer->email;
        }
        if (config('business_alerts.customer_email') && filter_var($customer->email, FILTER_VALIDATE_EMAIL)) {
            $label = ucfirst($status);
            $this->queue(new SendBusinessAlert(
                $customer->email,
                'Order #'.$orderId.' update: '.$label,
                "Your order #{$orderId} is now {$status}.\n\nTrack your order: {$trackingLink}",
            ));
        }
    }

    /** @param list<string> $variables */
    private function staff(string $subject, string $message, string $template, array $variables, bool $includeSales = false, ?int $orderId = null): void
    {
        $emails = $this->recipients('emails', $includeSales);
        foreach ($emails as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $this->queue(new SendBusinessAlert($email, $subject, $message, orderId: $orderId));
            }
        }

        $contentSid = config('business_alerts.twilio.'.$template);
        if ($contentSid) {
            foreach ($this->recipients('whatsapp', $includeSales) as $number) {
                if (preg_match('/^\+[1-9]\d{7,14}$/D', $number)) {
                    $this->queue(new SendBusinessAlert($number, $subject, $message, $contentSid, $variables));
                }
            }
        }
    }

    /** @return list<string> */
    private function recipients(string $channel, bool $includeSales): array
    {
        $recipients = (string) config('business_alerts.admin_'.$channel);
        if ($includeSales) {
            $recipients .= ','.config('business_alerts.sales_'.$channel);
        }

        return array_values(array_unique(array_map(trim(...), explode(',', $recipients))));
    }

    private function queue(SendBusinessAlert $job): void
    {
        DB::afterCommit(fn () => rescue(fn () => Bus::dispatch($job)));
    }
}
