<?php

namespace App\Support;

use App\Models\LoginAttempt;
use App\Models\SecurityEvent;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Throwable;

/** Best-effort security telemetry: login attempts + security events. Never throws. */
class SecurityRecorder
{
    /** @param array<string, mixed> $meta */
    public static function event(Request $request, string $type, string $severity = 'info', ?int $userId = null, array $meta = []): void
    {
        try {
            if (! Schema::hasTable('security_events')) {
                return;
            }
            SecurityEvent::create([
                'user_id' => $userId ?? $request->user()?->id,
                'type' => $type,
                'severity' => $severity,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 512) ?: null,
                'meta' => $meta === [] ? null : $meta,
            ]);
        } catch (Throwable) {
        }
    }

    public static function loginAttempt(Request $request, string $email, bool $success, ?int $userId = null, ?string $reason = null): void
    {
        try {
            if (! Schema::hasTable('login_attempts')) {
                return;
            }
            LoginAttempt::create([
                'user_id' => $userId,
                'email' => mb_strtolower(trim($email)),
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 512) ?: null,
                'success' => $success,
                'reason' => $reason,
            ]);
            if (! $success) {
                self::event($request, 'login_failed', 'warning', $userId, ['email' => mb_strtolower(trim($email)), 'reason' => $reason]);
            }
        } catch (Throwable) {
        }
    }

    /** CIDR / exact-IP match for IPv4 and IPv6. */
    public static function ipMatches(string $ip, string $ipOrCidr): bool
    {
        $ipOrCidr = trim($ipOrCidr);
        if (! str_contains($ipOrCidr, '/')) {
            return hash_equals($ipOrCidr, $ip);
        }
        [$network, $prefix] = explode('/', $ipOrCidr, 2);
        $prefix = (int) $prefix;
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton(trim($network));
        if ($ipBin === false || $netBin === false || strlen($ipBin) !== strlen($netBin)) {
            return false;
        }
        $maxPrefix = strlen($ipBin) * 8;
        if ($prefix < 0 || $prefix > $maxPrefix) {
            return false;
        }
        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        if ($fullBytes > 0 && substr($ipBin, 0, $fullBytes) !== substr($netBin, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }
        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;

        return (ord($ipBin[$fullBytes]) & $mask) === (ord($netBin[$fullBytes]) & $mask);
    }

    public static function validIpOrCidr(string $value): bool
    {
        $value = trim($value);
        if (str_contains($value, '/')) {
            [$network, $prefix] = explode('/', $value, 2);
            if (filter_var(trim($network), FILTER_VALIDATE_IP) === false || ! ctype_digit(trim($prefix))) {
                return false;
            }
            $max = str_contains($network, ':') ? 128 : 32;

            return (int) $prefix <= $max;
        }

        return filter_var($value, FILTER_VALIDATE_IP) !== false;
    }
}
