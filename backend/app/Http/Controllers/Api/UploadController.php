<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Services\R2Signer;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Direct-to-R2 uploads via short-lived presigned PUT URLs.
 *
 * The server chooses the object key ({purpose}/{user_id}/{uuid}.{ext}),
 * the content type is part of the signature, and the attachment row
 * starts 'pending' until /verify confirms the object exists (signed
 * HEAD). When R2 env is unset the endpoints return a typed
 * 501 storage_not_configured instead of failing obscurely.
 */
class UploadController extends Controller
{
    /** @var array<string, array{max_bytes: int, types: list<string>}> */
    private const PURPOSES = [
        'avatar' => [
            'max_bytes' => 2 * 1024 * 1024,
            'types' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        ],
        'question_image' => [
            'max_bytes' => 5 * 1024 * 1024,
            'types' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif'],
        ],
        'payment_receipt' => [
            'max_bytes' => 5 * 1024 * 1024,
            'types' => ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'],
        ],
        'branding' => [
            'max_bytes' => 5 * 1024 * 1024,
            'types' => ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/x-icon', 'image/vnd.microsoft.icon'],
        ],
        'support' => [
            'max_bytes' => 10 * 1024 * 1024,
            'types' => [
                'image/jpeg', 'image/png', 'image/webp', 'image/gif',
                'application/pdf',
                'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm',
                'video/mp4', 'video/webm', 'video/quicktime',
            ],
        ],
    ];

    /** @var array<string, string> */
    private const EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
        'image/gif' => 'gif',
        'application/pdf' => 'pdf',
        'audio/mpeg' => 'mp3',
        'audio/mp4' => 'm4a',
        'audio/ogg' => 'ogg',
        'audio/wav' => 'wav',
        'audio/x-wav' => 'wav',
        'audio/webm' => 'webm',
        'video/mp4' => 'mp4',
        'video/webm' => 'webm',
        'video/quicktime' => 'mov',
    ];

    /** POST /uploads/presign */
    public function presign(Request $request): JsonResponse
    {
        $validated = $request->validate([
            // payment_proof accepted as an alias of payment_receipt.
            'purpose' => ['required', Rule::in([...array_keys(self::PURPOSES), 'payment_proof'])],
            'content_type' => ['required', 'string', 'max:128'],
            'size_bytes' => ['required', 'integer', 'min:1'],
            'original_name' => ['nullable', 'string', 'max:255'],
        ]);

        $purpose = $validated['purpose'] === 'payment_proof' ? 'payment_receipt' : $validated['purpose'];

        // Purpose authorization (S-17): question/branding uploads are staff.
        $user = $request->user();
        if ($purpose === 'question_image' && ! $user->hasPermission('manage_questions')) {
            throw new ApiException('forbidden', 403, 'You do not have permission to do this.', 'এটি করার অনুমতি আপনার নেই।');
        }
        if ($purpose === 'branding' && ! $user->hasPermission('manage_content')) {
            throw new ApiException('forbidden', 403, 'You do not have permission to do this.', 'এটি করার অনুমতি আপনার নেই।');
        }
        // Quota: pending cap + total verified bytes per user.
        $pending = Attachment::query()->where('user_id', $user->id)->where('status', 'pending')->count();
        if ($pending >= 20) {
            throw new ApiException('upload_quota_exceeded', 422, 'Too many pending uploads. Verify or delete some first.', 'অনেকগুলো অসমাপ্ত আপলোড আছে। আগে কিছু যাচাই বা মুছুন।');
        }
        $usedBytes = (int) Attachment::query()->where('user_id', $user->id)
            ->where('status', 'verified')->sum('size_bytes');
        if ($usedBytes + (int) $validated['size_bytes'] > 200 * 1024 * 1024) {
            throw new ApiException('upload_quota_exceeded', 422, 'Upload storage quota exceeded.', 'আপলোড সংরক্ষণের সীমা শেষ হয়েছে।');
        }
        $contentType = strtolower(trim($validated['content_type']));
        $sizeBytes = (int) $validated['size_bytes'];
        $rules = self::PURPOSES[$purpose];

        if (! in_array($contentType, $rules['types'], true)) {
            throw ValidationException::withMessages([
                'content_type' => 'This file type is not allowed for this upload.',
            ]);
        }
        if ($sizeBytes > $rules['max_bytes']) {
            throw ValidationException::withMessages([
                'size_bytes' => 'File is too large. Maximum is '.round($rules['max_bytes'] / 1024 / 1024, 1).' MB.',
            ]);
        }

        $signer = R2Signer::fromEnv();
        if ($signer === null) {
            throw self::storageNotConfigured();
        }

        $extension = self::EXTENSIONS[$contentType] ?? 'bin';
        $key = $purpose.'/'.$request->user()->id.'/'.Str::uuid().'.'.$extension;

        $attachment = Attachment::create([
            'user_id' => $request->user()->id,
            'purpose' => $purpose,
            'r2_key' => $key,
            'content_type' => $contentType,
            'size_bytes' => $sizeBytes,
            'status' => 'pending',
            'original_name' => isset($validated['original_name'])
                ? mb_substr(preg_replace('/[\x00-\x1F\x7F]/u', '', basename($validated['original_name'])), 0, 255)
                : null,
        ]);

        // Short window + signed content-length (V-5).
        $presigned = $signer->presignPut($key, $contentType, 300, null, $sizeBytes);

        return response()->json([
            'attachment' => $this->serializeAttachment($attachment),
            'upload' => [
                'url' => $presigned['url'],
                'method' => 'PUT',
                'headers' => $presigned['headers'],
                'expires_in' => $presigned['expires_in'],
            ],
            'upload_url' => $presigned['url'],
        ], 201);
    }

    /**
     * POST /uploads/{id}/verify — owner only (404 otherwise).
     * Fail-closed (V-5): exact size/type, magic bytes, and an ETag are
     * all required; any sniff error leaves the attachment unverified.
     * On success the object is copied to a fresh key (rotation) so the
     * presigned PUT the uploader holds can never overwrite the verified
     * object, and the ETag is recorded for later integrity checks.
     * R2_SKIP_VERIFY=true skips storage checks (local/testing only).
     */
    public function verify(Request $request, int $id): JsonResponse
    {
        $attachment = Attachment::query()
            ->where('user_id', $request->user()->id)
            ->find($id);

        if ($attachment === null) {
            throw new ApiException('attachment_not_found', 404, 'Attachment not found.', 'সংযুক্তিটি পাওয়া যায়নি।');
        }

        $skipVerify = ! app()->environment('production')
            && (filter_var(config('services.r2.skip_verify', false), FILTER_VALIDATE_BOOLEAN)
                || filter_var(env('R2_SKIP_VERIFY', false), FILTER_VALIDATE_BOOLEAN));

        if ($attachment->status === 'verified') {
            // Re-verify is an integrity check, not a free pass (V-5).
            if (! $skipVerify && $attachment->etag !== null) {
                $signer = R2Signer::fromEnv() ?? throw self::storageNotConfigured();
                $this->assertObjectIntact($attachment, $signer);
            }

            return response()->json(['attachment' => $this->serializeAttachment($attachment)]);
        }
        if ($attachment->status === 'rejected') {
            throw self::uploadNotVerified();
        }

        if (! $skipVerify) {
            $signer = R2Signer::fromEnv();
            if ($signer === null) {
                throw self::storageNotConfigured();
            }

            $head = $this->headObject($signer, $attachment->r2_key);
            if ($head === null) {
                throw self::uploadNotVerified();
            }
            // Exact size/type/ETag must be present and match (fail closed).
            if ($head['size'] === null || $head['size'] !== (int) $attachment->size_bytes
                || $head['type'] === '' || $head['type'] !== strtolower((string) $attachment->content_type)
                || $head['etag'] === null || $head['etag'] === '') {
                $attachment->forceFill(['status' => 'rejected'])->save();
                throw self::uploadNotVerified();
            }
            // Magic-byte sniff: errors are failures, never passes (V-5).
            try {
                $getUrl = $signer->presignGet($attachment->r2_key, 120);
                $range = Http::timeout(10)->withHeaders(['Range' => 'bytes=0-15'])->get($getUrl);
            } catch (ConnectionException) {
                throw self::uploadNotVerified();
            }
            if (! $range->successful()
                || ! self::magicMatches((string) $attachment->content_type, $range->body())) {
                if ($range->successful()) {
                    $attachment->forceFill(['status' => 'rejected'])->save();
                }
                throw self::uploadNotVerified();
            }

            // Key rotation: copy to a key the uploader never saw, then
            // confirm the copy's identity before marking verified.
            $extension = self::EXTENSIONS[strtolower((string) $attachment->content_type)] ?? 'bin';
            $newKey = $attachment->purpose.'/'.$attachment->user_id.'/'.Str::uuid().'.'.$extension;
            $copy = $signer->signedCopy($attachment->r2_key, $newKey);
            try {
                $copyResponse = Http::timeout(15)->withHeaders($copy['headers'])->put($copy['url']);
            } catch (ConnectionException) {
                throw self::uploadNotVerified();
            }
            if (! $copyResponse->successful()) {
                throw self::uploadNotVerified();
            }
            $destHead = $this->headObject($signer, $newKey);
            // W-4: the copy must BE the sniffed object. Comparing only
            // size/etag-presence let a PUT overwriting the original key
            // (same size/type) between sniff and copy swap the verified
            // bytes, with the swapped ETag recorded as trusted. Require
            // dest ETag === source ETag, fail closed on any mismatch.
            if ($destHead === null || $destHead['etag'] === null
                || ! hash_equals((string) $head['etag'], $destHead['etag'])
                || $destHead['size'] !== (int) $attachment->size_bytes
                || $destHead['type'] !== strtolower((string) $attachment->content_type)) {
                $this->deleteObjectQuietly($signer, $newKey);
                $attachment->forceFill(['status' => 'rejected'])->save();
                \App\Support\AuditLogger::log($request, 'attachment.integrity_failed', Attachment::class, $attachment->id,
                    ['stage' => 'verify_copy_etag_mismatch']);
                throw self::uploadNotVerified();
            }
            $originalKey = $attachment->r2_key;
            $attachment->forceFill([
                'status' => 'verified',
                'r2_key' => $newKey,
                'etag' => $destHead['etag'],
            ])->save();
            // Remove the original key: the uploader's presigned PUT for
            // it must not leave a second, unverified copy addressable.
            $this->deleteObjectQuietly($signer, $originalKey);

            return response()->json(['attachment' => $this->serializeAttachment($attachment->refresh())]);
        }

        $attachment->forceFill(['status' => 'verified'])->save();

        return response()->json(['attachment' => $this->serializeAttachment($attachment->refresh())]);
    }

    /** @return array{size: int|null, type: string, etag: string|null}|null */
    private function headObject(R2Signer $signer, string $key): ?array
    {
        $head = $signer->signedHead($key);
        try {
            $response = Http::timeout(10)->withHeaders($head['headers'])->head($head['url']);
        } catch (ConnectionException) {
            return null;
        }
        if (! $response->successful()) {
            return null;
        }
        $size = $response->header('Content-Length');
        $etag = $response->header('ETag');

        return [
            'size' => $size !== null && $size !== '' ? (int) $size : null,
            'type' => strtolower(trim(explode(';', (string) $response->header('Content-Type'))[0])),
            'etag' => $etag !== null ? trim($etag, '"') : null,
        ];
    }

    /** Best-effort object delete; failure never un-verifies (W-4). */
    private function deleteObjectQuietly(R2Signer $signer, string $key): void
    {
        try {
            $delete = $signer->signedDelete($key);
            Http::timeout(10)->withHeaders($delete['headers'])->delete($delete['url']);
        } catch (ConnectionException) {
            // Orphaned key is unreferenced; prune/ops can sweep it.
        }
    }

    /** Verified object must still be the verified bytes (V-5). */
    private function assertObjectIntact(Attachment $attachment, R2Signer $signer): void
    {
        $head = $this->headObject($signer, $attachment->r2_key);
        if ($head === null || $head['etag'] === null
            || ! hash_equals((string) $attachment->etag, $head['etag'])
            || $head['size'] !== (int) $attachment->size_bytes) {
            $attachment->forceFill(['status' => 'rejected'])->save();
            \App\Support\AuditLogger::log(request(), 'attachment.integrity_failed', Attachment::class, $attachment->id, []);
            throw new ApiException('attachment_integrity_failed', 422, 'This file failed its integrity check and cannot be used.', 'এই ফাইলটি যাচাইয়ে ব্যর্থ হয়েছে, ব্যবহার করা যাবে না।');
        }
    }

    /** GET /uploads — own attachments (staff see all with manage_content). */
    public function index(Request $request): JsonResponse
    {
        $query = Attachment::query()->orderByDesc('id');
        if (! $request->user()->hasPermission('manage_content')) {
            $query->where('user_id', $request->user()->id);
        }
        $page = $query->paginate(max(1, min((int) $request->query('per_page', 20), 50)));

        return response()->json([
            'data' => collect($page->items())->map(fn (Attachment $a) => $this->serializeAttachment($a))->all(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(), 'total' => $page->total()],
        ]);
    }

    /** GET /uploads/{id}/download-url — owner, or staff scoped by purpose (V-7). */
    public function downloadUrl(Request $request, int $id): JsonResponse
    {
        $attachment = Attachment::query()->find($id);
        $user = $request->user();
        // Purpose <-> permission map: view_orders reads receipts only,
        // manage_support reads support files only, etc. Verified only.
        $purposePermissions = [
            'payment_receipt' => ['view_orders', 'approve_payments'],
            'support' => ['manage_support'],
            'question_image' => ['manage_questions', 'manage_content'],
            'branding' => ['manage_content'],
            'avatar' => ['manage_content', 'manage_students'],
        ];
        $staffAllowed = false;
        foreach ($purposePermissions[$attachment?->purpose] ?? [] as $key) {
            if ($user->hasPermission($key)) {
                $staffAllowed = true;
                break;
            }
        }
        $allowed = $attachment !== null
            && $attachment->status === 'verified'
            && ((int) $attachment->user_id === (int) $user->id || $staffAllowed);
        if (! $allowed) {
            throw new ApiException('attachment_not_found', 404, 'Attachment not found.', 'সংযুক্তিটি পাওয়া যায়নি।');
        }
        $signer = R2Signer::fromEnv();
        if ($signer === null) {
            throw self::storageNotConfigured();
        }
        // ETag integrity re-check before handing out a URL (V-5).
        $skipVerify = ! app()->environment('production')
            && (filter_var(config('services.r2.skip_verify', false), FILTER_VALIDATE_BOOLEAN)
                || filter_var(env('R2_SKIP_VERIFY', false), FILTER_VALIDATE_BOOLEAN));
        if (! $skipVerify && $attachment->etag !== null) {
            $this->assertObjectIntact($attachment, $signer);
        }

        return response()->json([
            'url' => $signer->presignGet($attachment->r2_key, 300),
            'expires_in' => 300,
            'attachment' => $this->serializeAttachment($attachment),
        ]);
    }

    /** DELETE /uploads/{id} — owner or staff; linked attachments kept. */
    public function destroy(Request $request, int $id): JsonResponse
    {
        $attachment = Attachment::query()->find($id);
        $allowed = $attachment !== null
            && ((int) $attachment->user_id === (int) $request->user()->id
                || $request->user()->hasPermission('manage_content'));
        if (! $allowed) {
            throw new ApiException('attachment_not_found', 404, 'Attachment not found.', 'সংযুক্তিটি পাওয়া যায়নি।');
        }
        if (! empty($attachment->linked_to) || $attachment->used_at !== null) {
            throw new ApiException('attachment_in_use', 422, 'This attachment is linked and cannot be deleted.', 'এই সংযুক্তিটি ব্যবহৃত হচ্ছে, মুছা যাবে না।');
        }
        $attachment->delete();
        \App\Support\AuditLogger::log($request, 'attachment.deleted', Attachment::class, $id, []);

        return response()->json(['status' => 'ok', 'deleted' => true,
            'message_en' => 'Attachment deleted.', 'message_bn' => 'সংযুক্তি মুছে ফেলা হয়েছে।']);
    }

    private static function magicMatches(string $contentType, string $bytes): bool
    {
        if ($bytes === '') {
            return false;
        }
        return match ($contentType) {
            'image/jpeg' => str_starts_with($bytes, "\xFF\xD8\xFF"),
            'image/png' => str_starts_with($bytes, "\x89PNG"),
            'image/gif' => str_starts_with($bytes, 'GIF8'),
            'image/webp' => str_starts_with($bytes, 'RIFF') && substr($bytes, 8, 4) === 'WEBP',
            'application/pdf' => str_starts_with($bytes, '%PDF'),
            'audio/mpeg' => str_starts_with($bytes, 'ID3') || str_starts_with($bytes, "\xFF\xFB"),
            'audio/ogg' => str_starts_with($bytes, 'OggS'),
            'audio/wav', 'audio/x-wav' => str_starts_with($bytes, 'RIFF'),
            default => true, // mp4/webm/icon containers vary; HEAD checks apply
        };
    }

    private static function storageNotConfigured(): ApiException
    {
        return new ApiException(
            'storage_not_configured',
            501,
            'File storage is not configured yet.',
            'ফাইল সংরক্ষণ এখনো চালু হয়নি।',
        );
    }

    private static function uploadNotVerified(): ApiException
    {
        return new ApiException(
            'upload_not_verified',
            422,
            'We could not find the uploaded file. Please upload it again.',
            'আপলোড করা ফাইলটি পাওয়া যায়নি। অনুগ্রহ করে আবার আপলোড করুন।',
        );
    }

    /** @return array<string, mixed> */
    private function serializeAttachment(Attachment $attachment): array
    {
        return [
            'id' => (int) $attachment->id,
            'purpose' => $attachment->purpose,
            'content_type' => $attachment->content_type,
            'size_bytes' => (int) $attachment->size_bytes,
            'status' => $attachment->status,
            'original_name' => $attachment->original_name,
            'linked_to' => $attachment->linked_to ?? null,
            'used_at' => $attachment->used_at?->toIso8601String(),
            // Verified avatar only; private purposes never serialize a
            // URL here — receipts carry their signed URL on the payment
            // (PaymentReceiptSerializer) or via /uploads/{id}/download-url.
            'url' => $attachment->displayUrl(),
            'created_at' => $attachment->created_at?->toIso8601String(),
        ];
    }
}
