<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Http\Middleware\IpRestrictionGate;
use App\Models\HijackReport;
use App\Models\IpRestriction;
use App\Models\LoginAttempt;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\AuditLogger;
use App\Support\SecurityRecorder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Security center (manage_security) + student security page endpoints.
 * Session ids are never returned raw — only HMAC fingerprints (S-27).
 */
class SecurityController extends Controller
{
    use ControlPlaneHelpers;

    public static function sessionFingerprint(string $sessionId): string
    {
        return substr(hash_hmac('sha256', $sessionId, (string) config('app.key')), 0, 32);
    }

    // ---- Admin overview / events / attempts --------------------------------

    /**
     * The ONE "active session" definition, shared by the overview
     * count and the sessions tab so they can never disagree:
     * authenticated (guest rows from /csrf-cookie etc. excluded),
     * active within the session lifetime, and root sessions visible
     * to root only (X-2).
     */
    private function activeSessionsQuery(Request $request): \Illuminate\Database\Query\Builder
    {
        return DB::table('sessions')
            ->leftJoin('users', 'users.id', '=', 'sessions.user_id')
            ->whereNotNull('sessions.user_id')
            ->where('sessions.last_activity', '>=', now()->subMinutes((int) config('session.lifetime', 120))->timestamp)
            ->when(! $request->user()->isRoot(), fn ($q) => $q->where('users.role', '!=', 'root'));
    }

    public function overview(Request $request): JsonResponse
    {
        $since = now()->subDays(7);

        return response()->json(['security' => [
            'login_attempts_7d' => LoginAttempt::query()->where('created_at', '>=', $since)->count(),
            'login_failures_7d' => LoginAttempt::query()->where('created_at', '>=', $since)->where('success', false)->count(),
            'security_events_7d' => SecurityEvent::query()->where('created_at', '>=', $since)->count(),
            'critical_events_7d' => SecurityEvent::query()->where('created_at', '>=', $since)->where('severity', 'critical')->count(),
            'ip_restrictions_active' => IpRestriction::query()->where('is_active', true)->count(),
            'hijack_reports_open' => HijackReport::query()->whereIn('status', ['open', 'reviewing'])->count(),
            'active_sessions' => $this->activeSessionsQuery($request)->count('sessions.id'),
            'restricted_users' => User::query()->where('status', '!=', 'active')->count(),
            'recent_events' => SecurityEvent::query()->orderByDesc('id')->limit(10)->get()
                ->map(fn (SecurityEvent $e) => $this->serializeEvent($e))->all(),
        ]]);
    }

    public function eventsIndex(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['nullable', 'string', 'max:64'],
            'severity' => ['nullable', Rule::in(['info', 'warning', 'critical'])],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'ip_address' => ['nullable', 'string', 'max:45'],
        ]);
        $query = SecurityEvent::query()->with('user:id,name,email')
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->when($request->filled('severity'), fn ($q) => $q->where('severity', $request->query('severity')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', (int) $request->query('user_id')))
            ->when($request->filled('ip_address'), fn ($q) => $q->where('ip_address', $request->query('ip_address')));
        $query = $this->applyDateRange($query, $request);
        $p = $this->applySort($query, $request, ['created_at', 'severity'])->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (SecurityEvent $e) => $this->serializeEvent($e))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    /**
     * Stable event codes with bn/en labels, so clients never render raw
     * codes. Unknown codes fall back to a humanized label; the `type`
     * code itself is the stable contract for localization.
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const EVENT_LABELS = [
        'session_hijack_detected' => ['Suspicious session blocked', 'সন্দেহজনক সেশন বন্ধ করা হয়েছে'],
        'login_failed' => ['Failed login attempt', 'ব্যর্থ লগ ইন চেষ্টা'],
        'registered' => ['Account registered', 'অ্যাকাউন্ট নিবন্ধিত'],
        'password_reset' => ['Password reset', 'পাসওয়ার্ড রিসেট'],
        'password_changed' => ['Password changed', 'পাসওয়ার্ড বদলানো হয়েছে'],
        'hijack_reported' => ['Hijack report submitted', 'হাইজ্যাক রিপোর্ট জমা দেওয়া হয়েছে'],
        'account_blocked_hijack' => ['Account blocked after hijack report', 'হাইজ্যাক রিপোর্টের পর অ্যাকাউন্ট বন্ধ'],
        'session_revoked_by_admin' => ['Session signed out by admin', 'অ্যাডমিন সেশন বন্ধ করেছেন'],
        'sessions_revoked_by_admin' => ['All sessions signed out by admin', 'অ্যাডমিন সব সেশন বন্ধ করেছেন'],
        'sessions_revoked_global' => ['All sessions signed out (emergency)', 'সব সেশন বন্ধ (জরুরি)'],
        'ip_restriction_created' => ['IP restriction created', 'IP সীমাবদ্ধতা তৈরি'],
        'permission_denied' => ['Permission denied', 'অনুমতি প্রত্যাখ্যাত'],
        'ip_blocked' => ['Blocked IP attempt', 'বন্ধ IP থেকে চেষ্টা'],
        'payment_sender_mismatch' => ['Payment sender mismatch', 'পেমেন্ট প্রেরকের অমিল'],
        'device_limit_reached' => ['Device limit reached at login', 'লগ ইনে ডিভাইস সীমায় পৌঁছেছে'],
        'device_limit_session_revoked' => ['Device signed out to free a seat', 'আসন খালি করতে ডিভাইস লগ আউট'],
        'device_limit_login_completed' => ['Login completed after freeing a device', 'ডিভাইস খালি করে লগ ইন সম্পন্ন'],
    ];

    private function serializeEvent(SecurityEvent $e): array
    {
        // Unknown codes: humanized label both locales, never raw snake_case.
        $human = \Illuminate\Support\Str::headline(str_replace('_', ' ', (string) $e->type));
        [$labelEn, $labelBn] = self::EVENT_LABELS[$e->type] ?? [$human, $human];

        return [
            'id' => (int) $e->id, 'type' => $e->type, 'code' => $e->type,
            'title_en' => $labelEn, 'title_bn' => $labelBn,
            'label_en' => $labelEn, 'label_bn' => $labelBn,
            'severity' => $e->severity,
            'user_id' => $e->user_id !== null ? (int) $e->user_id : null,
            'user' => $e->relationLoaded('user') && $e->user
                ? ['id' => (int) $e->user->id, 'name' => $e->user->name, 'email' => $e->user->email] : null,
            'ip_address' => $e->ip_address, 'user_agent' => $e->user_agent,
            'meta' => $e->meta,
            'acknowledged_at' => $e->acknowledged_at?->toIso8601String(),
            'created_at' => $e->created_at?->toIso8601String(),
        ];
    }

    public function loginAttemptsIndex(Request $request): JsonResponse
    {
        $request->validate([
            'success' => ['nullable', 'boolean'],
            'email' => ['nullable', 'string', 'max:190'],
            'ip_address' => ['nullable', 'string', 'max:45'],
            'user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $query = LoginAttempt::query()
            ->when($request->filled('success'), fn ($q) => $q->where('success', $request->boolean('success')))
            ->when($request->filled('email'), fn ($q) => $q->whereRaw("email LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('email'))]))
            ->when($request->filled('ip_address'), fn ($q) => $q->where('ip_address', $request->query('ip_address')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', (int) $request->query('user_id')));
        $query = $this->applyDateRange($query, $request);
        $p = $this->applySort($query, $request, ['created_at'])->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (LoginAttempt $a) => [
                'id' => (int) $a->id, 'user_id' => $a->user_id !== null ? (int) $a->user_id : null,
                'email' => $a->email, 'ip_address' => $a->ip_address,
                'user_agent' => $a->user_agent, 'success' => (bool) $a->success,
                'reason' => $a->reason, 'created_at' => $a->created_at?->toIso8601String(),
            ])->all(),
            'meta' => $this->meta($p),
        ]);
    }

    // ---- IP restrictions ------------------------------------------------------

    public function ipIndex(Request $request): JsonResponse
    {
        $p = IpRestriction::query()->orderByDesc('id')->paginate($this->perPage($request, 100));

        return response()->json([
            'data' => collect($p->items())->map(fn (IpRestriction $r) => $this->serializeIp($r))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function ipStore(Request $request): JsonResponse
    {
        $v = $request->validate([
            'type' => ['required', Rule::in(['block', 'allow'])],
            'ip_or_cidr' => ['required', 'string', 'max:64'],
            'reason' => ['nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        if (! SecurityRecorder::validIpOrCidr($v['ip_or_cidr'])) {
            throw new ApiException('validation_failed', 422, 'Provide a valid IP address or CIDR range.', 'সঠিক IP বা CIDR দিন।');
        }
        $rule = IpRestriction::create(array_merge($v, ['created_by' => $request->user()->id]));
        IpRestrictionGate::forgetCache();
        AuditLogger::log($request, 'ip_restriction.created', IpRestriction::class, $rule->id, [
            'type' => $rule->type, 'ip_or_cidr' => $rule->ip_or_cidr,
        ]);
        SecurityRecorder::event($request, 'ip_restriction_created', 'warning', null, ['ip_or_cidr' => $rule->ip_or_cidr, 'type' => $rule->type]);

        return $this->ok('IP restriction created.', 'IP সীমাবদ্ধতা তৈরি হয়েছে।', ['ip_restriction' => $this->serializeIp($rule)], 201);
    }

    public function ipUpdate(Request $request, int $id): JsonResponse
    {
        $rule = IpRestriction::query()->find($id) ?? $this->notFound('IP restriction not found.', 'IP সীমাবদ্ধতা পাওয়া যায়নি।');
        $v = $request->validate([
            'type' => ['sometimes', Rule::in(['block', 'allow'])],
            'ip_or_cidr' => ['sometimes', 'string', 'max:64'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
        ]);
        if (isset($v['ip_or_cidr']) && ! SecurityRecorder::validIpOrCidr($v['ip_or_cidr'])) {
            throw new ApiException('validation_failed', 422, 'Provide a valid IP address or CIDR range.', 'সঠিক IP বা CIDR দিন।');
        }
        $rule->forceFill($v)->save();
        IpRestrictionGate::forgetCache();
        AuditLogger::log($request, 'ip_restriction.updated', IpRestriction::class, $rule->id, ['fields' => array_keys($v)]);

        return $this->ok('IP restriction updated.', 'IP সীমাবদ্ধতা হালনাগাদ হয়েছে।', ['ip_restriction' => $this->serializeIp($rule->refresh())]);
    }

    public function ipDestroy(Request $request, int $id): JsonResponse
    {
        $rule = IpRestriction::query()->find($id) ?? $this->notFound('IP restriction not found.', 'IP সীমাবদ্ধতা পাওয়া যায়নি।');
        $rule->delete();
        IpRestrictionGate::forgetCache();
        AuditLogger::log($request, 'ip_restriction.deleted', IpRestriction::class, $id, ['ip_or_cidr' => $rule->ip_or_cidr]);

        return $this->ok('IP restriction deleted.', 'IP সীমাবদ্ধতা মুছে ফেলা হয়েছে।', ['deleted' => true]);
    }

    private function serializeIp(IpRestriction $r): array
    {
        return [
            'id' => (int) $r->id, 'type' => $r->type, 'ip_or_cidr' => $r->ip_or_cidr,
            'reason' => $r->reason, 'is_active' => (bool) $r->is_active,
            'expires_at' => $r->expires_at?->toIso8601String(),
            'created_by' => $r->created_by !== null ? (int) $r->created_by : null,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    // ---- Hijack reports ---------------------------------------------------------

    public function hijackIndex(Request $request): JsonResponse
    {
        $request->validate(['status' => ['nullable', Rule::in(['open', 'reviewing', 'resolved', 'dismissed'])]]);
        $p = HijackReport::query()->with(['reporter:id,name,email', 'reportedUser:id,name,email'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (HijackReport $r) => $this->serializeHijack($r))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function hijackShow(int $id): JsonResponse
    {
        $report = HijackReport::query()->with(['reporter:id,name,email', 'reportedUser:id,name,email'])->find($id)
            ?? $this->notFound('Report not found.', 'রিপোর্ট পাওয়া যায়নি।');

        return response()->json(['hijack_report' => $this->serializeHijack($report)]);
    }

    /** POST /admin/security/hijack-reports/{id}/resolve {action: resolve|dismiss|block, note?} */
    public function hijackResolve(Request $request, int $id): JsonResponse
    {
        $v = $request->validate([
            'action' => ['required', Rule::in(['resolve', 'dismiss', 'block', 'reviewing'])],
            'resolution_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $report = HijackReport::query()->find($id) ?? $this->notFound('Report not found.', 'রিপোর্ট পাওয়া যায়নি।');

        if ($v['action'] === 'block') {
            $target = $report->reported_user_id !== null ? User::query()->find($report->reported_user_id) : null;
            if ($target === null) {
                throw new ApiException('validation_failed', 422, 'This report has no linked account to block.', 'এই রিপোর্টে ব্লক করার অ্যাকাউন্ট নেই।');
            }
            if ($target->isRoot() && ! $request->user()->isRoot()) {
                throw new ApiException('forbidden', 403, 'Only root can block a root account.', 'শুধু রুটই রুট অ্যাকাউন্ট ব্লক করতে পারে।');
            }
            $target->forceFill(['status' => 'suspended', 'ban_reason' => 'Account security review'])->save();
            DB::table('sessions')->where('user_id', $target->id)->delete();
            SecurityRecorder::event($request, 'account_blocked_hijack', 'critical', (int) $target->id, ['report_id' => $report->id]);
        }

        $report->forceFill([
            'status' => match ($v['action']) {
                'dismiss' => 'dismissed',
                'reviewing' => 'reviewing',
                default => 'resolved',
            },
            'resolution_note' => $v['resolution_note'] ?? $report->resolution_note,
            'resolved_by' => $request->user()->id,
            'resolved_at' => $v['action'] === 'reviewing' ? null : now(),
        ])->save();
        AuditLogger::log($request, 'hijack_report.'.$v['action'], HijackReport::class, $report->id, []);

        return $this->ok('Report updated.', 'রিপোর্ট হালনাগাদ হয়েছে।', ['hijack_report' => $this->serializeHijack($report->refresh())]);
    }

    private function serializeHijack(HijackReport $r): array
    {
        return [
            'id' => (int) $r->id,
            'reporter_id' => $r->reporter_id !== null ? (int) $r->reporter_id : null,
            'reported_user_id' => $r->reported_user_id !== null ? (int) $r->reported_user_id : null,
            'reporter' => $r->relationLoaded('reporter') && $r->reporter
                ? ['id' => (int) $r->reporter->id, 'name' => $r->reporter->name, 'email' => $r->reporter->email] : null,
            'reported_user' => $r->relationLoaded('reportedUser') && $r->reportedUser
                ? ['id' => (int) $r->reportedUser->id, 'name' => $r->reportedUser->name, 'email' => $r->reportedUser->email] : null,
            'email' => $r->email, 'description' => $r->description, 'status' => $r->status,
            'resolution_note' => $r->resolution_note,
            'resolved_by' => $r->resolved_by !== null ? (int) $r->resolved_by : null,
            'resolved_at' => $r->resolved_at?->toIso8601String(),
            'ip_address' => $r->ip_address,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }

    // ---- Admin sessions -----------------------------------------------------------

    /** GET /admin/security/sessions?q=&user_id= — fingerprints only. */
    public function sessionsIndex(Request $request): JsonResponse
    {
        $request->validate(['user_id' => ['nullable', 'integer', 'min:1'], 'q' => ['nullable', 'string', 'max:120']]);
        // Same activeSessionsQuery as the overview count: the tab
        // total and the overview number are one definition.
        $query = $this->activeSessionsQuery($request)
            ->when($request->filled('user_id'), fn ($q) => $q->where('sessions.user_id', (int) $request->query('user_id')))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw("users.email LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("users.name LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("sessions.ip_address LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])))
            ->orderByDesc('sessions.last_activity')
            ->select(array_merge(
                ['sessions.id', 'sessions.user_id', 'sessions.ip_address', 'sessions.user_agent', 'sessions.last_activity', 'users.name as user_name', 'users.email as user_email', 'users.role as user_role'],
                // array_merge, not + : numeric-key union dropped these.
                \Illuminate\Support\Facades\Schema::hasColumn('sessions', 'device_label')
                    ? ['sessions.device_label', 'sessions.bound_ip'] : [],
            ));
        $p = $query->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn ($s) => [
                'fingerprint' => self::sessionFingerprint((string) $s->id),
                'user_id' => (int) $s->user_id,
                'user' => ['id' => (int) $s->user_id, 'name' => $s->user_name, 'email' => $s->user_email, 'role' => $s->user_role],
                'ip_address' => $s->ip_address, 'user_agent' => $s->user_agent,
                'bound_ip' => $s->bound_ip ?? null, 'device_label' => $s->device_label ?? null,
                'last_activity' => date('c', (int) $s->last_activity),
            ])->all(),
            'meta' => $this->meta($p),
        ]);
    }

    /** DELETE /admin/security/sessions/{fingerprint} */
    public function sessionRevoke(Request $request, string $fingerprint): JsonResponse
    {
        $rows = DB::table('sessions')->whereNotNull('user_id')->get(['id', 'user_id']);
        $match = $rows->first(fn ($s) => hash_equals(self::sessionFingerprint((string) $s->id), $fingerprint));
        if ($match === null) {
            $this->notFound('Session not found.', 'সেশন পাওয়া যায়নি।');
        }
        // X-2: root sessions are root-only to revoke, matching
        // revokeUserSessions (manage_security alone is not enough).
        $targetRole = User::query()->whereKey($match->user_id)->value('role');
        if ($targetRole === 'root' && ! $request->user()->isRoot()) {
            throw new ApiException('forbidden', 403, 'Only root can sign out a root account.', 'শুধু রুটই রুট অ্যাকাউন্ট সাইন আউট করতে পারে।');
        }
        DB::table('sessions')->where('id', $match->id)->delete();
        AuditLogger::log($request, 'security.session_revoked', User::class, (int) $match->user_id, ['target_role' => $targetRole]);
        SecurityRecorder::event($request, 'session_revoked_by_admin', 'warning', (int) $match->user_id, ['target_role' => $targetRole]);

        return $this->ok('Session signed out.', 'সেশন বন্ধ করা হয়েছে।');
    }

    /** POST /admin/security/users/{id}/revoke-sessions — force logout one user. */
    public function revokeUserSessions(Request $request, int $id): JsonResponse
    {
        $target = User::query()->find($id) ?? $this->notFound('User not found.', 'ব্যবহারকারী পাওয়া যায়নি।');
        if ($target->isRoot() && ! $request->user()->isRoot()) {
            throw new ApiException('forbidden', 403, 'Only root can sign out a root account.', 'শুধু রুটই রুট অ্যাকাউন্ট সাইন আউট করতে পারে।');
        }
        $deleted = DB::table('sessions')->where('user_id', $target->id)->delete();
        AuditLogger::log($request, 'security.sessions_revoked_all', User::class, $target->id, ['revoked' => $deleted]);
        SecurityRecorder::event($request, 'sessions_revoked_by_admin', 'warning', (int) $target->id, ['revoked' => $deleted]);

        return $this->ok('All sessions for this user were signed out.', 'এই ব্যবহারকারীর সব সেশন বন্ধ করা হয়েছে।', ['revoked_sessions' => $deleted]);
    }

    /**
     * POST /admin/security/sessions/revoke-all {confirm: true}
     * Global emergency sign-out; root only, keeps the caller's session.
     */
    public function revokeAllSessions(Request $request): JsonResponse
    {
        $request->validate(['confirm' => ['required', 'accepted']]);
        if (! $request->user()->isRoot()) {
            throw new ApiException('forbidden', 403, 'Only root can sign out everyone.', 'শুধু রুটই সবাইকে সাইন আউট করতে পারে।');
        }
        $deleted = DB::table('sessions')
            ->where('id', '!=', $request->session()->getId())
            ->whereNotNull('user_id')
            ->delete();
        AuditLogger::log($request, 'security.sessions_revoked_global', null, null, ['revoked' => $deleted]);
        SecurityRecorder::event($request, 'sessions_revoked_global', 'critical', null, ['revoked' => $deleted]);

        return $this->ok('All other sessions were signed out.', 'অন্য সব সেশন বন্ধ করা হয়েছে।', ['revoked_sessions' => $deleted]);
    }

    // ---- Student security page ------------------------------------------------------

    /** GET /security/overview — own sessions, attempts, incidents, reports. */
    public function studentOverview(Request $request): JsonResponse
    {
        $user = $request->user();
        $current = $request->session()->getId();
        $sessionColumns = ['id', 'ip_address', 'user_agent', 'last_activity'];
        if (\Illuminate\Support\Facades\Schema::hasColumn('sessions', 'device_label')) {
            $sessionColumns = array_merge($sessionColumns, ['device_label', 'bound_ip']);
        }
        $sessions = DB::table('sessions')->where('user_id', $user->id)
            ->orderByDesc('last_activity')->limit(50)
            ->get($sessionColumns)
            ->map(fn ($s) => [
                'fingerprint' => self::sessionFingerprint((string) $s->id),
                'ip_address' => $s->ip_address, 'user_agent' => $s->user_agent,
                'bound_ip' => $s->bound_ip ?? null, 'device_label' => $s->device_label ?? null,
                'last_activity' => date('c', (int) $s->last_activity),
                'is_current' => $s->id === $current,
            ])->all();
        $incidents = SecurityEvent::query()->where('user_id', $user->id)
            ->orderByDesc('id')->limit(20)->get()
            ->map(fn (SecurityEvent $e) => $this->serializeEvent($e))->all();
        $settings = app(\App\Services\SettingsService::class);

        return response()->json([
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'sessions' => $sessions,
            'login_attempts' => LoginAttempt::query()->where('user_id', $user->id)
                ->orderByDesc('id')->limit(20)->get()
                ->map(fn (LoginAttempt $a) => [
                    'id' => (int) $a->id, 'ip_address' => $a->ip_address,
                    'user_agent' => $a->user_agent, 'success' => (bool) $a->success,
                    'created_at' => $a->created_at?->toIso8601String(),
                ])->all(),
            'incidents' => $incidents,
            'security_events' => $incidents,
            'session_binding' => [
                'ua_binding' => $settings->bool('security.ua_binding', true),
                'device_binding' => $settings->bool('security.device_binding', true),
                'ip_change_logout' => $settings->bool('security.ip_change_logout', true),
                'ip_tolerance' => (string) $settings->get('security.ip_tolerance', 'strict'),
            ],
            'hijack_reports' => HijackReport::query()
                ->where(fn ($q) => $q->where('reporter_id', $user->id)->orWhere('reported_user_id', $user->id))
                ->orderByDesc('id')->limit(20)->get()
                ->map(fn (HijackReport $r) => $this->serializeHijack($r))->all(),
        ]);
    }

    /** GET /security/events — own security events, newest first. */
    public function studentEvents(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['nullable', 'string', 'max:64'],
            'severity' => ['nullable', Rule::in(['info', 'warning', 'critical'])],
        ]);
        $p = SecurityEvent::query()->where('user_id', $request->user()->id)
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->when($request->filled('severity'), fn ($q) => $q->where('severity', $request->query('severity')))
            ->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (SecurityEvent $e) => $this->serializeEvent($e))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    /** POST /security/hijack-reports — report own account compromised. */
    public function studentHijackReport(Request $request): JsonResponse
    {
        if (! $request->filled('description') && $request->filled('details')) {
            $request->merge(['description' => $request->input('details')]);
        }
        $v = $request->validate([
            'description' => ['required', 'string', 'min:3', 'max:5000'],
            'revoke_other_sessions' => ['sometimes', 'boolean'],
        ]);
        $user = $request->user();
        $report = HijackReport::create([
            'reporter_id' => $user->id,
            'reported_user_id' => $user->id,
            'email' => $user->email,
            'description' => trim($v['description']),
            'status' => 'open',
            'ip_address' => $request->ip(),
        ]);
        $revoked = 0;
        if ($v['revoke_other_sessions'] ?? true) {
            $revoked = DB::table('sessions')->where('user_id', $user->id)
                ->where('id', '!=', $request->session()->getId())->delete();
        }
        SecurityRecorder::event($request, 'hijack_reported', 'critical', (int) $user->id, ['report_id' => $report->id, 'revoked_sessions' => $revoked]);
        AuditLogger::log($request, 'hijack_report.created', HijackReport::class, $report->id, []);

        return $this->ok(
            'Report received. Other sessions were signed out; please change your password.',
            'রিপোর্ট পৌঁছেছে। অন্য সেশন বন্ধ করা হয়েছে; পাসওয়ার্ড বদল করুন।',
            ['hijack_report' => $this->serializeHijack($report), 'revoked_sessions' => $revoked],
            201,
        );
    }

    /** POST /security/incidents/{id}/acknowledge — own events only (404 else). */
    public function acknowledgeIncident(Request $request, int $id): JsonResponse
    {
        $event = SecurityEvent::query()->where('user_id', $request->user()->id)->find($id);
        if ($event === null) {
            $this->notFound('Incident not found.', 'ঘটনাটি পাওয়া যায়নি।');
        }
        $event->forceFill(['acknowledged_at' => now()])->save();

        return $this->ok('Incident acknowledged.', 'ঘটনাটি স্বীকার করা হয়েছে।', ['incident' => $this->serializeEvent($event->refresh())]);
    }

    /** GET /admin/client-errors (manage_security). */
    public function clientErrorsIndex(Request $request): JsonResponse
    {
        $p = DB::table('client_errors')->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn ($e) => [
                'id' => (int) $e->id, 'user_id' => $e->user_id !== null ? (int) $e->user_id : null,
                'message' => $e->message, 'url' => $e->url,
                'user_agent' => $e->user_agent, 'created_at' => $e->created_at,
            ])->all(),
            'meta' => $this->meta($p),
        ]);
    }
}
