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
        if (! class_exists(AuditLog::class)) {
            return;
        }

        try {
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

            if ($attributes !== []) {
                $log->forceFill($attributes)->save();
            }
        } catch (Throwable) {
            // Auditing must never fail the audited action.
        }
    }
}
