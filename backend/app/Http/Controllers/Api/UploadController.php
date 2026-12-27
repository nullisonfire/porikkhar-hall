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
        'support' => [
            'max_bytes' => 10 * 1024 * 1024,
            'types' => [
                'image/jpeg', 'image/png', 'image/webp', 'image/gif',
                'application/pdf',
                'audio/mpeg', 'audio/mp4', 'audio/ogg', 'audio/wav', 'audio/x-wav', 'audio/webm',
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
            'original_name' => $validated['original_name'] ?? null,
        ]);

        $presigned = $signer->presignPut($key, $contentType, 600);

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
     * Confirms the object exists in R2 via a signed HEAD; on failure the
     * attachment stays pending. R2_SKIP_VERIFY=true skips the HEAD check
     * (local/testing only).
     */
    public function verify(Request $request, int $id): JsonResponse
    {
        $attachment = Attachment::query()
            ->where('user_id', $request->user()->id)
            ->find($id);

        if ($attachment === null) {
            throw new ApiException('attachment_not_found', 404, 'Attachment not found.', 'সংযুক্তিটি পাওয়া যায়নি।');
        }

        if ($attachment->status === 'verified') {
            return response()->json(['attachment' => $this->serializeAttachment($attachment)]);
        }

        $skipVerify = filter_var(config('services.r2.skip_verify', false), FILTER_VALIDATE_BOOLEAN) || filter_var(env('R2_SKIP_VERIFY', false), FILTER_VALIDATE_BOOLEAN);

        if (! $skipVerify) {
            $signer = R2Signer::fromEnv();
            if ($signer === null) {
                throw self::storageNotConfigured();
            }

            $head = $signer->signedHead($attachment->r2_key);
            try {
                $response = Http::timeout(10)->withHeaders($head['headers'])->head($head['url']);
            } catch (ConnectionException) {
                throw self::uploadNotVerified();
            }

            if (! $response->successful()) {
                throw self::uploadNotVerified();
            }
        }

        $attachment->forceFill(['status' => 'verified'])->save();

        return response()->json(['attachment' => $this->serializeAttachment($attachment->refresh())]);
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
            'created_at' => $attachment->created_at?->toIso8601String(),
        ];
    }
}
