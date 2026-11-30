<?php

namespace App\Services;

use Illuminate\Http\Request;

interface PaymentGateway
{
    public function configured(): bool;

    /** Recover an existing reference before creating a checkout at the provider. */
    public function checkout(string $reference, int $amount, string $currency, string $description, ?string $linkId = null, ?string $returnUrl = null): array;

    /** Authenticate the provider's browser return and obtain its payment ID. */
    public function callbackPaymentId(Request $request, string $reference, string $linkId): string;

    /** Return a verified, provider-independent update, or null for an unrelated event. */
    public function webhook(Request $request): ?array;

    /** Resolve a payment to a checkout reference when the gateway order ID is not known locally. */
    public function locatePayment(string $paymentId): ?array;

    /** Verify a staff-submitted payment ID belongs to this checkout and was captured. */
    public function verifyPayment(string $reference, string $linkId, string $paymentId): array;
}
