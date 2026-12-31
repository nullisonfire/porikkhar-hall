<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Session-to-device binding (anti session-hijack).
 *
 * At login the session payload is stamped with auth_ua_hash (sha256 of
 * the normalized user-agent), auth_bound_ip and auth_device_label.
 * SessionBindingGate compares every authenticated request against the
 * stamp; the sessions table columns (ua_hash/bound_ip/device_label)
 * mirror the stamp for session lists and forensics — Laravel rewrites
 * ip_address/user_agent per request, so they cannot hold the binding.
 */
class SessionBinding
{
    public static function uaHash(?string $userAgent): string
    {
        $normalized = preg_replace('/\s+/', ' ', trim((string) $userAgent)) ?? '';

        return hash('sha256', $normalized === '' ? 'unknown' : $normalized);
    }

    /** Short human label like "Chrome on Android" for security pages. */
    public static function deviceLabel(?string $userAgent): string
    {
        $ua = (string) $userAgent;
        $browser = match (true) {
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'OPR/') || str_contains($ua, 'Opera') => 'Opera',
            str_contains($ua, 'Firefox/') => 'Firefox',
            str_contains($ua, 'Chrome/') || str_contains($ua, 'CriOS/') => 'Chrome',
            str_contains($ua, 'Safari/') => 'Safari',
            default => 'Browser',
        };
        $os = match (true) {
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'iPhone') || str_contains($ua, 'iPad') || str_contains($ua, 'iOS') => 'iOS',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Macintosh') || str_contains($ua, 'Mac OS') => 'macOS',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Unknown OS',
        };

        return substr("{$browser} on {$os}", 0, 120);
    }

    public const DEVICE_COOKIE = 'ph_device';

    /**
     * Stamp the current session with this request's UA/IP/device.
     *
     * With $withDevice (real credential/Google login only) also mint a
     * separate httpOnly device cookie: only its HMAC hash lives in the
     * session payload, so copying the session cookie alone (the
     * Edge->Brave case) lacks the second secret and is rejected even
     * from the same IP with an identical/spoofed UA. The gate never
     * mints one for a presenter of an existing real session: legacy
     * sessions without a device hash are forced to log in again
     * (SessionBindingGate), where this runs with fresh credentials.
     * Cookie attributes mirror the session cookie (path/domain/
     * secure/SameSite from config/session.php) so the pair is always
     * stored and sent together.
     */
    public static function bind(Request $request, bool $withDevice = false): void
    {
        if (! $request->hasSession()) {
            return;
        }
        $request->session()->put('auth_ua_hash', self::uaHash($request->userAgent()));
        $request->session()->put('auth_bound_ip', (string) $request->ip());
        $request->session()->put('auth_device_label', self::deviceLabel($request->userAgent()));
        if ($withDevice) {
            $secret = Str::random(48);
            $request->session()->put('auth_device_hash', self::deviceHash($secret));
            Cookie::queue(
                self::DEVICE_COOKIE,
                $secret,
                60 * 24 * 30,
                (string) (config('session.path') ?: '/'),
                config('session.domain') ?: null,
                (bool) (config('session.secure') ?? $request->isSecure()),
                true,
                false,
                (string) (config('session.same_site') ?: 'lax'),
            );
        }
    }

    public static function deviceHash(string $secret): string
    {
        return hash_hmac('sha256', $secret, (string) config('app.key'));
    }

    /** True when the session carries no device hash, or the cookie matches it. */
    public static function deviceMatches(Request $request): bool
    {
        return self::deviceState($request) !== 'mismatch';
    }

    /**
     * Device-cookie state for the gate's two-signal decision:
     *  - 'unbound':  session has no device hash (legacy/pre-binding)
     *  - 'match':    presented cookie matches the bound hash
     *  - 'absent':   bound, but no cookie presented (browser dropped it,
     *                or a copied session in a fresh browser)
     *  - 'mismatch': a different device cookie was presented
     */
    public static function deviceState(Request $request): string
    {
        if (! $request->hasSession()) {
            return 'unbound';
        }
        $bound = $request->session()->get('auth_device_hash');
        if (! is_string($bound) || $bound === '') {
            return 'unbound';
        }
        $presented = $request->cookie(self::DEVICE_COOKIE);
        if (! is_string($presented) || $presented === '') {
            return 'absent';
        }

        return hash_equals($bound, self::deviceHash($presented)) ? 'match' : 'mismatch';
    }

    /**
     * Mirror the payload stamp into the sessions row columns. Update
     * only: on the login request the row does not exist yet (the
     * session handler inserts it at terminate), so the mirror lands
     * from the next request on. Never throws.
     */
    public static function syncRow(Request $request): void
    {
        try {
            if (! $request->hasSession() || $request->user() === null) {
                return;
            }
            $uaHash = $request->session()->get('auth_ua_hash');
            if (! is_string($uaHash) || $uaHash === '' || ! Schema::hasColumn('sessions', 'ua_hash')) {
                return;
            }
            $update = [
                'ua_hash' => $uaHash,
                'bound_ip' => $request->session()->get('auth_bound_ip'),
                'device_label' => $request->session()->get('auth_device_label'),
            ];
            if (Schema::hasColumn('sessions', 'device_hash')) {
                // Mirror for distinct-device counting (max-device gate).
                $update['device_hash'] = $request->session()->get('auth_device_hash');
            }
            DB::table('sessions')->where('id', $request->session()->getId())->update($update);
        } catch (Throwable) {
        }
    }

    /**
     * IP tolerance check. strict: exact match. subnet24: same IPv4 /24
     * (or IPv6 /64) counts as the same network, for mobile carriers
     * that rotate addresses inside a block.
     */
    public static function ipMatches(string $boundIp, string $currentIp, string $tolerance): bool
    {
        if (hash_equals($boundIp, $currentIp)) {
            return true;
        }
        if ($tolerance !== 'subnet24') {
            return false;
        }
        $bound = @inet_pton($boundIp);
        $current = @inet_pton($currentIp);
        if ($bound === false || $current === false || strlen($bound) !== strlen($current)) {
            return false;
        }
        $prefixBytes = strlen($bound) === 4 ? 3 : 8; // /24 IPv4, /64 IPv6

        return substr($bound, 0, $prefixBytes) === substr($current, 0, $prefixBytes);
    }
}
