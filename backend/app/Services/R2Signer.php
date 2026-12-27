<?php

namespace App\Services;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

/**
 * Manual AWS Signature Version 4 signer for Cloudflare R2 (S3-compatible).
 *
 * Pure and unit-testable: no framework, network, or env access. Callers pass
 * credentials/config in; the same inputs (including an injected clock) always
 * produce the same URL/headers. The secret is only used as an HMAC key and
 * never appears in any returned value.
 *
 * R2 specifics: region is "auto", service is "s3", and the default host is
 * {account_id}.r2.cloudflarestorage.com with path-style addressing
 * (/{bucket}/{key}).
 */
class R2Signer
{
    private string $host;

    private string $scheme;

    private string $basePath;

    public function __construct(
        private readonly string $accessKeyId,
        private readonly string $secretAccessKey,
        private readonly string $bucket,
        ?string $accountId = null,
        ?string $endpoint = null,
        private readonly string $region = 'auto',
    ) {
        if ($endpoint !== null && trim($endpoint) !== '') {
            $parts = parse_url(trim($endpoint));
            if ($parts === false || empty($parts['host'])) {
                throw new InvalidArgumentException('Invalid R2 endpoint.');
            }
            $this->scheme = $parts['scheme'] ?? 'https';
            $this->host = $parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
            $this->basePath = rtrim($parts['path'] ?? '', '/');
        } elseif ($accountId !== null && trim($accountId) !== '') {
            $this->scheme = 'https';
            $this->host = trim($accountId).'.r2.cloudflarestorage.com';
            $this->basePath = '';
        } else {
            throw new InvalidArgumentException('R2 signer needs an account id or an endpoint.');
        }
    }

    /**
     * Build a signer from environment values, or null when R2 is not
     * configured. Reads: R2_ACCESS_KEY_ID, R2_SECRET_ACCESS_KEY, R2_BUCKET,
     * R2_ACCOUNT_ID, R2_ENDPOINT (optional), R2_REGION (optional, "auto").
     */
    public static function fromEnv(): ?self
    {
        $accessKey = self::env('R2_ACCESS_KEY_ID');
        $secret = self::env('R2_SECRET_ACCESS_KEY');
        $bucket = self::env('R2_BUCKET');
        $accountId = self::env('R2_ACCOUNT_ID');
        $endpoint = self::env('R2_ENDPOINT');

        if ($accessKey === null || $secret === null || $bucket === null
            || ($accountId === null && $endpoint === null)) {
            return null;
        }

        return new self(
            $accessKey,
            $secret,
            $bucket,
            $accountId,
            $endpoint,
            self::env('R2_REGION') ?? 'auto',
        );
    }

    public static function isConfigured(): bool
    {
        return self::fromEnv() !== null;
    }

    /**
     * Presigned PUT URL. Content-Type is part of the signature, so the client
     * must send exactly that header or R2 rejects the upload.
     *
     * @return array{url: string, headers: array<string, string>, expires_in: int}
     */
    public function presignPut(string $key, string $contentType, int $expirySeconds = 600, ?DateTimeImmutable $now = null): array
    {
        $url = $this->presign('PUT', $key, $expirySeconds, ['content-type' => $contentType], $now);

        return [
            'url' => $url,
            'headers' => ['Content-Type' => $contentType],
            'expires_in' => $expirySeconds,
        ];
    }

    /** Presigned GET URL (private downloads). */
    public function presignGet(string $key, int $expirySeconds = 600, ?DateTimeImmutable $now = null): string
    {
        return $this->presign('GET', $key, $expirySeconds, [], $now);
    }

    /**
     * Header-signed HEAD request for verifying an object exists without
     * exposing a presigned URL.
     *
     * @return array{url: string, headers: array<string, string>}
     */
    public function signedHead(string $key, ?DateTimeImmutable $now = null): array
    {
        $now = $this->clock($now);
        $amzDate = $now->format('Ymd\THis\Z');
        $dateStamp = $now->format('Ymd');
        $canonicalUri = $this->canonicalUri($key);
        $payloadHash = hash('sha256', '');

        $canonicalHeaders = "host:{$this->host}\n"
            ."x-amz-content-sha256:{$payloadHash}\n"
            ."x-amz-date:{$amzDate}\n";
        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';

        $canonicalRequest = implode("\n", [
            'HEAD',
            $canonicalUri,
            '',
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $signature = $this->signature($canonicalRequest, $amzDate, $dateStamp);
        $credential = "{$this->accessKeyId}/{$dateStamp}/{$this->region}/s3/aws4_request";

        return [
            'url' => "{$this->scheme}://{$this->host}{$canonicalUri}",
            'headers' => [
                'Authorization' => "AWS4-HMAC-SHA256 Credential={$credential}, SignedHeaders={$signedHeaders}, Signature={$signature}",
                'x-amz-content-sha256' => $payloadHash,
                'x-amz-date' => $amzDate,
            ],
        ];
    }

    /**
     * @param  array<string, string>  $extraSignedHeaders  Lowercase header name => value.
     */
    public function presign(string $method, string $key, int $expirySeconds = 600, array $extraSignedHeaders = [], ?DateTimeImmutable $now = null): string
    {
        $expirySeconds = max(1, min($expirySeconds, 604800)); // SigV4 max: 7 days.
        $now = $this->clock($now);
        $amzDate = $now->format('Ymd\THis\Z');
        $dateStamp = $now->format('Ymd');
        $canonicalUri = $this->canonicalUri($key);

        $headers = array_merge(['host' => $this->host], $extraSignedHeaders);
        ksort($headers);
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name.':'.trim($value)."\n";
        }

        $query = [
            'X-Amz-Algorithm' => 'AWS4-HMAC-SHA256',
            'X-Amz-Credential' => "{$this->accessKeyId}/{$dateStamp}/{$this->region}/s3/aws4_request",
            'X-Amz-Date' => $amzDate,
            'X-Amz-Expires' => (string) $expirySeconds,
            'X-Amz-SignedHeaders' => $signedHeaders,
        ];
        ksort($query);
        $canonicalQuery = implode('&', array_map(
            fn (string $k, string $v): string => self::uriEncode($k).'='.self::uriEncode($v),
            array_keys($query),
            array_values($query),
        ));

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            'UNSIGNED-PAYLOAD',
        ]);

        $signature = $this->signature($canonicalRequest, $amzDate, $dateStamp);

        return "{$this->scheme}://{$this->host}{$canonicalUri}?{$canonicalQuery}&X-Amz-Signature={$signature}";
    }

    private function signature(string $canonicalRequest, string $amzDate, string $dateStamp): string
    {
        $scope = "{$dateStamp}/{$this->region}/s3/aws4_request";
        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $kDate = hash_hmac('sha256', $dateStamp, 'AWS4'.$this->secretAccessKey, true);
        $kRegion = hash_hmac('sha256', $this->region, $kDate, true);
        $kService = hash_hmac('sha256', 's3', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);

        return hash_hmac('sha256', $stringToSign, $kSigning);
    }

    private function canonicalUri(string $key): string
    {
        $path = $this->basePath.'/'.trim($this->bucket, '/').'/'.ltrim($key, '/');

        // Encode each segment; "/" separators stay literal.
        return implode('/', array_map(
            fn (string $segment): string => self::uriEncode($segment),
            explode('/', $path),
        ));
    }

    private static function uriEncode(string $value): string
    {
        // RFC 3986 unreserved characters stay literal (rawurlencode does this,
        // except it also leaves ~ unencoded, which SigV4 wants).
        return rawurlencode($value);
    }

    private function clock(?DateTimeImmutable $now): DateTimeImmutable
    {
        return ($now ?? new DateTimeImmutable('now'))->setTimezone(new DateTimeZone('UTC'));
    }

    private static function env(string $name): ?string
    {
        // Prefer cached config (production config:cache); fall back to env
        // for tests / uncached local runs.
        $map = [
            'R2_ACCESS_KEY_ID' => 'services.r2.access_key_id',
            'R2_SECRET_ACCESS_KEY' => 'services.r2.secret_access_key',
            'R2_BUCKET' => 'services.r2.bucket',
            'R2_ACCOUNT_ID' => 'services.r2.account_id',
            'R2_ENDPOINT' => 'services.r2.endpoint',
            'R2_REGION' => 'services.r2.region',
        ];
        if (function_exists('config') && isset($map[$name])) {
            try { $v = config($map[$name]); if ($v !== null && $v !== '') return (string) $v; } catch (\Throwable) {}
        }
        $value = function_exists('env') ? env($name) : getenv($name);
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
