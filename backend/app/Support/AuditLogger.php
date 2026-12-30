<?php

namespace App\Support;

use App\Models\AuditLog;
use Illuminate\Http\Request;
use Throwable;

/**
 * Best-effort admin audit trail. No-ops if the AuditLog model/table is not
 * present yet, and never breaks the request it is auditing. Only attributes
 * that actually exist as columns are written.
 */
class AuditLogger
{
    /** @param array<string, mixed> $meta */
    public static function log(Request $request, string $action, ?string $subjectType = null, mixed $subjectId = null, array $meta = []): void
    {
        try {
            self::write($request, $action, $subjectType, $subjectId, $meta);
        } catch (Throwable $e) {
            // Fail-open for ordinary actions, but never silently: count +
            // log so health/monitoring surfaces audit gaps (S-45).
            try {
                \Illuminate\Support\Facades\Cache::increment('ops.audit_failures');
                \Illuminate\Support\Facades\Log::error('Audit log write failed', ['action' => $action, 'error' => $e->getMessage()]);
            } catch (Throwable) {
            }
        }
    }

    /**
     * Fail-closed variant for sensitive mutations: call inside the same
     * DB transaction as the mutation so an audit failure rolls it back.
     *
     * @param  array<string, mixed>  $meta
     */
    public static function logStrict(Request $request, string $action, ?string $subjectType = null, mixed $subjectId = null, array $meta = []): void
    {
        self::write($request, $action, $subjectType, $subjectId, $meta);
    }

    /** @param array<string, mixed> $meta */
    private static function write(Request $request, string $action, ?string $subjectType = null, mixed $subjectId = null, array $meta = []): void
    {
        if (! class_exists(AuditLog::class)) {
            return;
        }

        {
            $candidates = [
                'user_id' => $request->user()?->id,
                'actor_id' => $request->user()?->id,
                'admin_id' => $request->user()?->id,
                'action' => $action,
                'subject_type' => $subjectType,
                'auditable_type' => $subjectType,
                'subject_id' => $subjectId,
                'auditable_id' => $subjectId,
                'meta' => $meta,
                'metadata' => $meta,
                'context' => $meta,
                'ip_address' => $request->ip(),
                'user_agent' => substr((string) $request->userAgent(), 0, 512),
            ];

            $log = new AuditLog;
            $table = $log->getTable();
            $attributes = [];
            foreach ($candidates as $key => $value) {
                // Prefer the first alias that exists for each concept.
                if (\Illuminate\Support\Facades\Schema::hasColumn($table, $key)) {
                    $cast = $log->getCasts()[$key] ?? null;
                    $attributes[$key] = is_array($value)
                        && ! in_array($cast, ['array', 'json', 'object', 'collection'], true)
                        ? json_encode($value)
                        : $value;
                }
            }
            // Avoid writing duplicate aliases for the same concept.
            foreach ([['user_id', 'actor_id', 'admin_id'], ['subject_type', 'auditable_type'], ['subject_id', 'auditable_id'], ['meta', 'metadata', 'context']] as $group) {
                $kept = false;
                foreach ($group as $key) {
                    if (array_key_exists($key, $attributes)) {
                        if ($kept) {
                            unset($attributes[$key]);
                        }
                        $kept = true;
                    }
                }
            }

            // Dedupe identical auth.login rows inside one minute (QA:
            // duplicate rows same minute from double-submit / parallel
            // bootstrap retries). Scoped narrowly to auth.login for
            // the same actor+subject; every other action always logs.
            if ($action === 'auth.login' && $attributes !== []
                && \Illuminate\Support\Facades\Schema::hasColumn($table, 'created_at')) {
                $dupe = AuditLog::query()
                    ->where('action', 'auth.login')
                    ->when(isset($attributes['user_id']), fn ($q) => $q->where('user_id', $attributes['user_id']))
                    ->when(isset($attributes['subject_id']), fn ($q) => $q->where('subject_id', $attributes['subject_id']))
                    ->where('created_at', '>=', now()->subSeconds(60))
                    ->exists();
                if ($dupe) {
                    return;
                }
            }

            if ($attributes !== []) {
                // Hash chain (tamper evidence): each entry binds the
                // previous entry's hash + its own content.
                if (\Illuminate\Support\Facades\Schema::hasColumn($table, 'entry_hash')) {
                    $prev = AuditLog::query()->orderByDesc('id')->lockForUpdate()->value('entry_hash');
                    $attributes['prev_hash'] = $prev;
                    $attributes['entry_hash'] = hash('sha256', implode('|', [
                        (string) $prev,
                        (string) ($attributes['user_id'] ?? ''),
                        $action,
                        (string) $subjectType,
                        (string) $subjectId,
                        json_encode($meta),
                        (string) $request->ip(),
                    ]));
                }
                $log->forceFill($attributes)->save();
            }
        }
    }
}
