<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\SecurityRecorder;
use App\Support\SessionBinding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Max-device enforcement (root Security settings
 * security.max_devices_enabled / security.max_devices, 1–20).
 *
 * Applies to students and admins; root is exempt so the operator can
 * never lock themselves out. A "device" is a distinct device-cookie
 * binding (sessions.device_hash); legacy sessions without one count
 * individually. Stale sessions (past the session lifetime) are pruned
 * before counting.
 *
 * When a login would exceed the limit no session is created. Instead
 * a short-lived (10 min), single-use pending-login token is issued,
 * bound to the user + user-agent + IP. The pending endpoints let the
 * user sign out one of their own devices and then continue; continue
 * re-counts seats server-side inside a transaction that locks the
 * user row and writes the new session row before committing, so
 * removing the frontend `disabled` attribute (or racing two pending
 * logins) cannot steal a seat that does not exist.
 */
class DeviceLimitService
{
    public const PENDING_TTL_MINUTES = 10;

    public function __construct(private readonly SettingsService $settings) {}

    public function enabled(): bool
    {
        return $this->settings->bool('security.max_devices_enabled', false);
    }

    public function maxDevices(): int
    {
        return max(1, min(20, $this->settings->int('security.max_devices', 2)));
    }

    public function appliesTo(User $user): bool
    {
        return $this->enabled() && ! $user->isRoot()
            && Schema::hasTable('sessions') && Schema::hasTable('pending_logins');
    }

    /**
     * Gate a freshly verified login. Returns null when a seat is free
     * (caller proceeds to create the session — ideally via
     * claimSeatAndLogin for race safety), or the pending-login payload
     * when the limit is reached.
     *
     * @return array<string, mixed>|null
     */
    public function gate(Request $request, User $user, string $method): ?array
    {
        if (! $this->appliesTo($user)) {
            return null;
        }
        $this->pruneStale($user);
        if ($this->seatAvailable($request, $user)) {
            return null;
        }

        return $this->issuePending($request, $user, $method);
    }

    /**
     * Atomically verify a seat and run $login (which must create +
     * save the session row) under the user-row lock, so two racing
     * logins cannot both take the last seat. Returns the pending
     * payload when blocked, null after a successful login.
     *
     * @param  callable(): void  $login
     * @return array<string, mixed>|null
     */
    public function claimSeatAndLogin(Request $request, User $user, string $method, callable $login): ?array
    {
        if (! $this->appliesTo($user)) {
            $login();

            return null;
        }

        return DB::transaction(function () use ($request, $user, $method, $login) {
            User::query()->whereKey($user->id)->lockForUpdate()->first();
            $this->pruneStale($user);
            if (! $this->seatAvailable($request, $user)) {
                return $this->issuePending($request, $user, $method);
            }
            $login();
            // Persist the session row inside the lock so the next
            // racer's recount sees this seat as taken.
            $request->session()->save();

            return null;
        });
    }

    /** @return array<string, mixed> pending payload for the modal */
    private function issuePending(Request $request, User $user, string $method): array
    {
        // Housekeeping: expired/used tokens for this user go away.
        DB::table('pending_logins')->where('user_id', $user->id)
            ->where(fn ($q) => $q->whereNotNull('used_at')->orWhere('expires_at', '<', now()))
            ->delete();
        $plain = Str::random(64);
        DB::table('pending_logins')->insert([
            'user_id' => $user->id,
            'token_hash' => hash('sha256', $plain),
            'method' => $method === 'google' ? 'google' : 'password',
            'ua_hash' => SessionBinding::uaHash($request->userAgent()),
            'ip_address' => $request->ip(),
            'expires_at' => now()->addMinutes(self::PENDING_TTL_MINUTES),
            'created_at' => now(), 'updated_at' => now(),
        ]);
        SecurityRecorder::event($request, 'device_limit_reached', 'warning', (int) $user->id, [
            'method' => $method, 'max_devices' => $this->maxDevices(),
            'active_devices' => $this->activeDeviceCount($request, $user),
        ]);
        SecurityRecorder::loginAttempt($request, $user->email, false, (int) $user->id, 'device_limit_reached');

        return $this->payload($request, $user, $plain);
    }

    /**
     * Modal payload: limit, counts, seat state, grouped device list.
     * Session ids are never exposed — only HMAC fingerprints.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request, User $user, ?string $plainToken = null): array
    {
        $groups = $this->deviceGroups($request, $user);
        $count = $this->countedGroups($request, $groups);
        $max = $this->maxDevices();

        return array_filter([
            'pending_token' => $plainToken,
            'max_devices' => $max,
            'active_devices' => $count,
            'seat_available' => ! $this->appliesTo($user) || $count < $max,
            'expires_in' => self::PENDING_TTL_MINUTES * 60,
            'sessions' => array_values(array_map(fn (array $g) => [
                'fingerprint' => $g['fingerprint'],
                'device_label' => $g['device_label'],
                'ip_address' => $g['ip_address'],
                'user_agent' => $g['user_agent'],
                'last_activity' => date('c', $g['last_activity']),
                'is_current' => $g['is_current'],
                'session_count' => $g['session_count'],
            ], $groups)),
        ], fn ($v) => $v !== null);
    }

    /**
     * Resolve + validate a pending token (exists, unused, unexpired,
     * same UA, same IP within tolerance). Throws typed 422 otherwise.
     */
    public function resolvePending(Request $request, string $plain, bool $lock = false): object
    {
        $query = DB::table('pending_logins')->where('token_hash', hash('sha256', $plain));
        if ($lock) {
            $query->lockForUpdate();
        }
        $row = Schema::hasTable('pending_logins') ? $query->first() : null;
        $tolerance = (string) $this->settings->get('security.ip_tolerance', 'strict');
        $valid = $row !== null
            && $row->used_at === null
            && now()->lessThan($row->expires_at)
            && hash_equals((string) $row->ua_hash, SessionBinding::uaHash($request->userAgent()))
            && SessionBinding::ipMatches((string) $row->ip_address, (string) $request->ip(), $tolerance);
        if (! $valid) {
            throw new ApiException(
                'pending_login_expired', 422,
                'This sign-in attempt has expired. Please log in again.',
                'এই লগ ইন প্রচেষ্টার মেয়াদ শেষ হয়ে গেছে। আবার লগ ইন করুন।',
            );
        }

        return $row;
    }

    /** Sign out one of the pending user's device groups. */
    public function logoutDevice(Request $request, string $plain, string $fingerprint): array
    {
        $row = $this->resolvePending($request, $plain);
        $user = User::query()->findOrFail($row->user_id);
        $this->pruneStale($user);
        $group = collect($this->deviceGroups($request, $user))
            ->first(fn (array $g) => hash_equals($g['fingerprint'], $fingerprint));
        if ($group === null) {
            throw new ApiException('not_found', 404, 'Session not found.', 'সেশন পাওয়া যায়নি।');
        }
        DB::table('sessions')->where('user_id', $user->id)
            ->whereIn('id', $group['session_ids'])->delete();
        SecurityRecorder::event($request, 'device_limit_session_revoked', 'warning', (int) $user->id, [
            'device_label' => $group['device_label'], 'sessions_revoked' => count($group['session_ids']),
        ]);

        return $this->payload($request, $user);
    }

    /**
     * Continue a pending login. Re-counts seats server-side under the
     * user-row lock; only then consumes the token (atomically) and
     * runs $login. Returns refreshed payload when still full (token
     * stays valid), null after successful login.
     *
     * @param  callable(User, string): void  $login
     * @return array<string, mixed>|null
     */
    public function continuePending(Request $request, string $plain, callable $login): ?array
    {
        return DB::transaction(function () use ($request, $plain, $login) {
            $row = $this->resolvePending($request, $plain, lock: true);
            $user = User::query()->whereKey($row->user_id)->lockForUpdate()->firstOrFail();
            $this->pruneStale($user);
            if ($this->appliesTo($user) && ! $this->seatAvailable($request, $user)) {
                // Frontend disabled-removal / race loser: still full.
                return $this->payload($request, $user);
            }
            $claimed = DB::table('pending_logins')->where('id', $row->id)
                ->whereNull('used_at')->update(['used_at' => now(), 'updated_at' => now()]);
            if ($claimed === 0) {
                throw new ApiException(
                    'pending_login_expired', 422,
                    'This sign-in attempt has expired. Please log in again.',
                    'এই লগ ইন প্রচেষ্টার মেয়াদ শেষ হয়ে গেছে। আবার লগ ইন করুন।',
                );
            }
            $login($user, (string) $row->method);
            $request->session()->save();
            SecurityRecorder::event($request, 'device_limit_login_completed', 'info', (int) $user->id, [
                'method' => (string) $row->method,
            ]);

            return null;
        });
    }

    public function seatAvailable(Request $request, User $user): bool
    {
        return $this->activeDeviceCount($request, $user) < $this->maxDevices();
    }

    /**
     * Distinct active devices, excluding the device presenting this
     * request (re-login on an already-counted device replaces its
     * seat instead of needing a new one).
     */
    public function activeDeviceCount(Request $request, User $user): int
    {
        return $this->countedGroups($request, $this->deviceGroups($request, $user));
    }

    /** @param list<array<string, mixed>> $groups */
    private function countedGroups(Request $request, array $groups): int
    {
        $currentHash = $this->currentDeviceHash($request);

        return collect($groups)->reject(
            fn (array $g) => $currentHash !== null && $g['device_hash'] !== null
                && hash_equals($g['device_hash'], $currentHash),
        )->count();
    }

    private function currentDeviceHash(Request $request): ?string
    {
        $cookie = $request->cookie(SessionBinding::DEVICE_COOKIE);

        return is_string($cookie) && $cookie !== '' ? SessionBinding::deviceHash($cookie) : null;
    }

    /**
     * Active sessions grouped by device binding, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function deviceGroups(Request $request, User $user): array
    {
        $columns = ['id', 'ip_address', 'user_agent', 'last_activity'];
        foreach (['device_label', 'bound_ip', 'device_hash'] as $column) {
            if (Schema::hasColumn('sessions', $column)) {
                $columns[] = $column;
            }
        }
        $rows = DB::table('sessions')->where('user_id', $user->id)
            ->where('last_activity', '>=', now()->subMinutes((int) config('session.lifetime', 120))->timestamp)
            ->orderByDesc('last_activity')->get($columns);
        $currentHash = $this->currentDeviceHash($request);
        $currentSession = $request->hasSession() ? $request->session()->getId() : null;

        $groups = [];
        foreach ($rows as $row) {
            $deviceHash = $row->device_hash ?? null;
            $key = $deviceHash !== null && $deviceHash !== '' ? 'dev:'.$deviceHash : 'sess:'.$row->id;
            if (! isset($groups[$key])) {
                $groups[$key] = [
                    'fingerprint' => substr(hash_hmac('sha256', $user->id.'|'.$key, (string) config('app.key')), 0, 32),
                    'device_hash' => $deviceHash,
                    'device_label' => $row->device_label ?? SessionBinding::deviceLabel($row->user_agent),
                    'ip_address' => $row->bound_ip ?? $row->ip_address,
                    'user_agent' => $row->user_agent,
                    'last_activity' => (int) $row->last_activity,
                    'is_current' => false,
                    'session_ids' => [],
                    'session_count' => 0,
                ];
            }
            $groups[$key]['session_ids'][] = $row->id;
            $groups[$key]['session_count']++;
            $groups[$key]['last_activity'] = max($groups[$key]['last_activity'], (int) $row->last_activity);
            if ($row->id === $currentSession
                || ($currentHash !== null && $deviceHash !== null && hash_equals($deviceHash, $currentHash))) {
                $groups[$key]['is_current'] = true;
            }
        }

        return array_values($groups);
    }

    private function pruneStale(User $user): void
    {
        DB::table('sessions')->where('user_id', $user->id)
            ->where('last_activity', '<', now()->subMinutes((int) config('session.lifetime', 120))->timestamp)
            ->delete();
    }
}
