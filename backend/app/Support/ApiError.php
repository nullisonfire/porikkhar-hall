<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Single place that builds the typed API error envelope:
 * { "error": { "code", "message_en", "message_bn", "request_id", ... } }
 */
class ApiError
{
    /**
     * @param  array<string, mixed>  $extra  Extra keys merged into the error object
     *                                       (e.g. ['errors' => [...]] for validation).
     */
    public static function response(
        string $code,
        int $status,
        string $messageEn,
        string $messageBn,
        array $extra = [],
        ?Request $request = null,
    ): JsonResponse {
        $error = array_merge([
            'code' => $code,
            'message_en' => $messageEn,
            'message_bn' => $messageBn,
            'request_id' => self::requestId($request),
        ], $extra);

        $response = response()->json(['error' => $error], $status);
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->headers->set('Permissions-Policy', 'camera=(), microphone=(self), geolocation=()');
        $response->headers->set('Content-Security-Policy', "default-src 'none'; frame-ancestors 'none'; base-uri 'none'");
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Request-Id', $error['request_id']);
        if ($request !== null && $request->isSecure()) {
            $response->headers->set('Strict-Transport-Security', 'max-age=31536000; includeSubDomains');
        }

        return $response;
    }

    public static function fromException(ApiException $e, ?Request $request = null): JsonResponse
    {
        return self::response($e->errorCode, $e->status, $e->messageEn, $e->messageBn, $e->extra, $request);
    }

    /** Throw the typed error (abort-style). */
    public static function abort(string $code, int $status, string $en, string $bn, array $extra = []): never
    {
        throw new ApiException($code, $status, $en, $bn, $extra);
    }

    public static function requestId(?Request $request = null): string
    {
        $request ??= request();

        if ($request instanceof Request) {
            $id = $request->attributes->get('request_id');
            if (is_string($id) && $id !== '') {
                return $id;
            }
            $header = $request->headers->get('X-Request-Id');
            if (is_string($header) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $header)) {
                return $header;
            }
        }

        return (string) Str::uuid();
    }
}
