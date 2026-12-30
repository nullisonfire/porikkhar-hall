<?php

namespace App\Support;

use App\Models\Attachment;
use App\Models\Payment;
use App\Models\User;

/**
 * Receipt metadata for a payment, with a short-lived signed GET URL.
 *
 * Fail-closed authorization, mirroring UploadController::downloadUrl's
 * purpose map for payment_receipt: only the payment/attachment owner,
 * or staff holding view_orders / approve_payments (root holds all),
 * ever receive the receipt object or its URL. Any other viewer — or no
 * viewer at all — gets null, so reusing a payment serializer in a new
 * context cannot leak a private receipt by accident. Unverified or
 * cross-purpose attachments also serialize as null.
 *
 * Signing is a local HMAC (no network), so minting one URL per row in
 * a list is cheap; expiry matches the download-url endpoint (300s).
 * Note the list path does not re-run the download endpoint's ETag
 * integrity HEAD per row — key rotation at verify time means the
 * uploader never learns the verified key, so the signed URL cannot be
 * pointed at swapped bytes by the uploader.
 */
class PaymentReceiptSerializer
{
    public const URL_EXPIRY_SECONDS = 300;

    /** @return array<string, mixed>|null */
    public static function forPayment(Payment $payment, ?User $viewer): ?array
    {
        if ($viewer === null || $payment->attachment_id === null) {
            return null;
        }
        $attachment = $payment->relationLoaded('attachment')
            ? $payment->attachment
            : Attachment::query()->find($payment->attachment_id);
        if ($attachment === null
            || $attachment->purpose !== 'payment_receipt'
            || $attachment->status !== 'verified') {
            return null;
        }
        $isOwner = (int) $viewer->id === (int) $payment->user_id
            || (int) $viewer->id === (int) $attachment->user_id;
        if (! $isOwner
            && ! $viewer->hasPermission('view_orders')
            && ! $viewer->hasPermission('approve_payments')) {
            return null;
        }
        $url = $attachment->presignedDownloadUrl(self::URL_EXPIRY_SECONDS);

        return [
            'id' => (int) $attachment->id,
            'original_name' => $attachment->original_name,
            'content_type' => $attachment->content_type,
            'size_bytes' => (int) $attachment->size_bytes,
            'status' => $attachment->status,
            'linked_to' => $attachment->linked_to ?? null,
            // Null only when R2 is unconfigured; metadata still shows
            // that a receipt is attached.
            'url' => $url,
            'download_url' => $url,
            'expires_in' => $url !== null ? self::URL_EXPIRY_SECONDS : null,
        ];
    }
}
