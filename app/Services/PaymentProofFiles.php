<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class PaymentProofFiles
{
    public function store(int $customerId, int $orderId, string $trackingId, int $staffId, UploadedFile $file): int
    {
        $attemptId = DB::table('order_payment_attempts as attempts')
            ->join('admin_orders as orders', 'orders.id', '=', 'attempts.order_id')
            ->where('orders.customer_id', $customerId)->where('orders.id', $orderId)
            ->where('attempts.reference', $trackingId)->value('attempts.id');
        abort_unless($attemptId, 404);
        $disk = Storage::disk('local');
        $path = $disk->putFile('order-payment-proofs', $file, 'private');
        abort_unless($path, 500, 'Could not store the payment proof. Try again.');
        $filename = Str::limit(basename(str_replace('\\', '/', $file->getClientOriginalName())), 150, '');

        try {
            return DB::table('order_payment_proof_files')->insertGetId([
                'payment_attempt_id' => $attemptId,
                'uploaded_by' => $staffId,
                'path' => $path,
                'filename' => $filename,
                'created_at' => now('UTC'),
            ]);
        } catch (Throwable $error) {
            $disk->delete($path);
            throw $error;
        }
    }

    public function download(int $customerId, int $orderId, int $fileId): StreamedResponse
    {
        $proof = DB::table('order_payment_proof_files as files')
            ->join('order_payment_attempts as attempts', 'attempts.id', '=', 'files.payment_attempt_id')
            ->join('admin_orders as orders', 'orders.id', '=', 'attempts.order_id')
            ->where('orders.customer_id', $customerId)->where('orders.id', $orderId)
            ->where('files.id', $fileId)->select(['files.path'])->first();
        $disk = Storage::disk('local');
        abort_unless($proof && $disk->exists($proof->path), 404);

        return $disk->download($proof->path, 'payment-proof-'.$fileId.'.'.pathinfo($proof->path, PATHINFO_EXTENSION), [
            'Content-Type' => 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }
}
