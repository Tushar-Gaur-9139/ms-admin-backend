<?php

namespace App\Jobs;

use App\Services\OrderTrackingService;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Mail\Message;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

class SendBusinessAlert implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $backoff = 60;

    /** @param list<string> $variables */
    public function __construct(
        public string $recipient,
        public string $subject,
        public string $message,
        public ?string $template = null,
        public array $variables = [],
        public ?int $orderId = null,
        public bool $customerConfirmation = false,
    ) {}

    public function handle(): void
    {
        if ($this->template === null) {
            $this->sendEmail();

            return;
        }

        $twilio = config('business_alerts.twilio');
        if (! $twilio['account_sid'] || ! $twilio['auth_token'] || ! $twilio['sender']) {
            throw new RuntimeException('WhatsApp sender configuration is incomplete.');
        }

        $variables = [];
        foreach ($this->variables as $index => $value) {
            $variables[$index + 1] = str_replace(["\r", "\n", "\t"], ' ', $value);
        }

        $response = Http::asForm()->withBasicAuth($twilio['account_sid'], $twilio['auth_token'])
            ->timeout(15)
            ->post('https://api.twilio.com/2010-04-01/Accounts/'.$twilio['account_sid'].'/Messages.json', [
                'From' => 'whatsapp:'.$twilio['sender'],
                'To' => 'whatsapp:'.$this->recipient,
                'ContentSid' => $this->template,
                'ContentVariables' => json_encode((object) $variables, JSON_THROW_ON_ERROR),
            ]);

        if (! $response->successful()) {
            throw new RuntimeException('WhatsApp provider returned HTTP '.$response->status().'.');
        }
    }

    private function sendEmail(): void
    {
        $addressMessage = fn (Message $message) => $message->to($this->recipient)->subject($this->subject);
        if (! isset($this->orderId)) {
            Mail::raw($this->message, $addressMessage);

            return;
        }

        $order = DB::table('admin_orders')->where('id', $this->orderId)->first();
        $items = DB::table('admin_order_items')->where('order_id', $this->orderId)->orderBy('id')->get();
        if (! $order || $items->isEmpty()) {
            throw new RuntimeException('The saved order is unavailable for email delivery.');
        }

        $nextStep = $this->customerConfirmation
            ? 'Keep this email for your records and quote the order number if you contact us.'
            : 'Open Order Details in the admin portal to review and process this order.';
        $trackingLink = $this->customerConfirmation ? app(OrderTrackingService::class)->link($this->orderId) : null;
        $plainText = $items->map(fn (object $item): string => sprintf(
            '%s%s — %d × ₹%s',
            $item->name,
            $item->sku ? ' ('.$item->sku.')' : '',
            $item->quantity,
            number_format((float) $item->unit_price, 2),
        ))->implode("\n");

        Mail::send(
            ['html' => 'emails.order-placed', 'raw' => implode("\n\n", array_filter([$this->message, $plainText, $nextStep, $trackingLink]))],
            [
                'order' => $order,
                'items' => $items,
                'heading' => $this->customerConfirmation ? 'Your order is confirmed' : 'New order ready to process',
                'intro' => $this->message,
                'nextStep' => $nextStep,
                'trackingLink' => $trackingLink,
            ],
            $addressMessage,
        );
    }
}
