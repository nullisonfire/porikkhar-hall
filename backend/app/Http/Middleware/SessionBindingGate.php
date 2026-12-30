<?php

namespace App\Http\Middleware;

use App\Models\Notification;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Services\SettingsService;
use App\Support\ApiError;
use App\Support\AuditLogger;
use App\Support\SecurityRecorder;
use App\Support\SessionBinding;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Session-hijack gate: an authenticated session is bound at login to
 * its user-agent hash + IP (see SessionBinding). A request presenting
 * the session from a different browser (security.ua_binding, default
 * on) or a different IP (security.ip_change_logout, default on;
 * security.ip_tolerance strict|subnet24, default strict) is refused
 * with a typed 401 `session_hijack_detected`.
 *
 * "Destroy this session, original untouched": a copied cookie carries
 * the SAME session id as the original, so deleting the server row
 * would log the real owner out too (and let an attacker DoS them).
 * Instead the offending client is cut off — 401 + expired session
 * cookie in the response — while the stored session payload/row is
 * left byte-identical for the original device, which keeps working.
 * The attempt is recorded as a critical security event + audit row +
 * in-app notification to the owner (deduplicated for 10 minutes so a
 * replay loop cannot spam them).
 *
 * Two-signal rule: UA/IP drift alone never rejects when the device
 * cookie matches (IP rotation / browser updates on the real device);
 * drift without a matching device cookie is the copied-session case.
 * Legacy/programmatic sessions without a stamp (pre-binding logins,
 * remember-me recaller, tests) bind on first sight. Login/register/
 * Google/logout are exempt so a user can always re-authenticate or
 * sign out; step-up (ConfirmPassword) is unaffected.
 */
class SessionBindingGate
{
    /** @var list<string> */
    private array $except = [
        'api/auth/login', 'api/auth/register', 'api/auth/logout',
        'api/auth/google/*',
        // Public bootstrap/catalogue reads must never nuke a session:
        // the SPA fires /site + /csrf-cookie in parallel with /auth/me
        // on reload, and a binding rejection here expired the session
        // cookie before /me could answer (reload = signed out).
        'api/health', 'api/csrf-cookie', 'api/site', 'api/catalog/*',
        'api/policies/*', 'api/announcements',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        try {
            $user = $request->user();
            if ($user === null || ! $request->hasSession() || $request->is($this->except)) {
                return $next($request);
            }

            $session = $request->session();
            $boundUaHash = $session->get('auth_ua_hash');
            $boundIp = $session->get('auth_bound_ip');
            if (! is_string($boundUaHash) || $boundUaHash === '' || ! is_string($boundIp) || $boundIp === '') {
                // First sight of an unstamped session: bind, don't block.
                SessionBinding::bind($request);
                $response = $next($request);
                SessionBinding::syncRow($request);

                return $response;
            }

            $settings = app(SettingsService::class);
            $deviceBinding = $settings->bool('security.device_binding', true);
            $uaBinding = $settings->bool('security.ua_binding', true);
            $ipLogout = $settings->bool('security.ip_change_logout', true);
            $tolerance = (string) $settings->get('security.ip_tolerance', 'strict');

            $uaMismatch = $uaBinding
                && ! hash_equals($boundUaHash, SessionBinding::uaHash($request->userAgent()));
            $ipMismatch = $ipLogout
                && ! SessionBinding::ipMatches($boundIp, (string) $request->ip(), $tolerance);
            $device = $deviceBinding ? SessionBinding::deviceState($request) : 'unbound';

            // Two-signal rule (QA false positives): a single drifting
            // signal must not sign a real user out. Mobile/carrier IP
            // rotation, Cloudflare edge-IP changes and browser UA
            // updates all happen on the SAME device — when the device
            // cookie matches, that is proof enough: allow and re-stamp
            // the drifted UA/IP. A copied session has no matching
            // device cookie, so UA/IP drift there still rejects.
            //  - different device cookie presented  -> reject
            //  - device cookie absent + UA/IP drift -> reject (copied)
            //  - device cookie absent, UA+IP match  -> browser dropped
            //    the cookie; re-mint instead of rejecting
            //  - legacy unbound session + drift     -> reject (old rule),
            //    and mint a device cookie when it does match so the
            //    session upgrades to the two-signal rule
            $reason = null;
            if ($device === 'mismatch') {
                $reason = 'device_cookie_mismatch';
            } elseif ($device === 'match') {
                if ($uaMismatch || $ipMismatch) {
                    SessionBinding::bind($request); // re-stamp drift, keep device hash
                }
            } elseif ($uaMismatch) {
                $reason = 'user_agent_changed';
            } elseif ($ipMismatch) {
                $reason = 'ip_changed';
            } elseif ($device === 'absent' || $device === 'unbound') {
                SessionBinding::bind($request, withDevice: $deviceBinding);
            }

            if ($reason !== null) {
                return $this->reject($request, $user, $reason, $boundIp);
            }
        } catch (Throwable) {
            // Fail open on infrastructure errors (settings/session store
            // unavailable) rather than locking every user out; the
            // mismatch path above never throws into here.
        }

        $response = $next($request);
        SessionBinding::syncRow($request);

        return $response;
    }

    private function reject(Request $request, User $user, string $reason, string $boundIp): Response
    {
        $meta = [
            'reason' => $reason,
            'bound_ip' => $boundIp,
            'current_ip' => (string) $request->ip(),
            'device_label' => $request->session()->get('auth_device_label'),
            'presented_device_label' => SessionBinding::deviceLabel($request->userAgent()),
            'session_fingerprint' => substr(hash_hmac('sha256', $request->session()->getId(), (string) config('app.key')), 0, 32),
        ];

        if (! $this->recentlyRecorded($user, $request)) {
            SecurityRecorder::event($request, 'session_hijack_detected', 'critical', (int) $user->id, $meta);
            AuditLogger::log($request, 'security.session_hijack_detected', User::class, $user->id, $meta);
            $this->notifyOwner($user, $meta);
        }

        $response = ApiError::response(
            'session_hijack_detected',
            401,
            'This session was signed out because it was used from a different device or network. Please log in again.',
            'ভিন্ন ডিভাইস বা নেটওয়ার্ক থেকে ব্যবহার হওয়ায় এই সেশন বন্ধ করা হয়েছে। অনুগ্রহ করে আবার লগ ইন করুন।',
            ['reason' => $reason],
            $request,
        );
        // Cut off THIS client: expire its session cookie. The stored
        // session is deliberately not invalidated (see class docblock).
        $response->headers->setCookie(Cookie::forget((string) config('session.cookie')));

        return $response;
    }

    /** Dedupe event+audit+notification for repeated replays (10 min). */
    private function recentlyRecorded(User $user, Request $request): bool
    {
        try {
            if (! Schema::hasTable('security_events')) {
                return false;
            }

            return SecurityEvent::query()
                ->where('user_id', $user->id)
                ->where('type', 'session_hijack_detected')
                ->where('ip_address', (string) $request->ip())
                ->where('user_agent', substr((string) $request->userAgent(), 0, 512) ?: null)
                ->where('created_at', '>=', now()->subMinutes(10))
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /** @param array<string, mixed> $meta */
    private function notifyOwner(User $user, array $meta): void
    {
        try {
            if (! Schema::hasTable('notifications')) {
                return;
            }
            $attributes = [
                'user_id' => $user->id,
                'type' => 'session_hijack_detected',
                'title_en' => 'Suspicious session blocked',
                'title_bn' => 'সন্দেহজনক সেশন বন্ধ করা হয়েছে',
                'body' => 'A session for your account was used from a different device or network and was signed out. If this was not you, change your password.',
                'data' => $meta,
            ];
            // body_en/body_bn exist on newer schemas; fill when present.
            if (Schema::hasColumn('notifications', 'body_en')) {
                $attributes['body_en'] = $attributes['body'];
                $attributes['body_bn'] = 'আপনার অ্যাকাউন্টের একটি সেশন ভিন্ন ডিভাইস বা নেটওয়ার্ক থেকে ব্যবহার হওয়ায় বন্ধ করা হয়েছে। এটি আপনি না হলে পাসওয়ার্ড বদল করুন।';
            }
            Notification::create($attributes);
        } catch (Throwable) {
        }
    }
}
