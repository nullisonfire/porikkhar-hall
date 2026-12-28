<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Models\Backup;
use App\Services\BackupService;
use App\Services\R2Signer;
use App\Services\SettingsService;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

/**
 * Operations: health detail, cache control, backups, failed jobs,
 * deep analytics. Permissions: manage_security (health/cache/jobs),
 * manage_backups, view_analytics (route-gated).
 */
class OpsController extends Controller
{
    use ControlPlaneHelpers;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly BackupService $backups,
    ) {}

    /** GET /admin/ops/health — detailed checks (never secrets). */
    public function healthDetail(): JsonResponse
    {
        $checks = [];
        $check = function (string $name, callable $fn) use (&$checks): void {
            $start = microtime(true);
            try {
                $detail = $fn();
                $checks[$name] = ['status' => 'ok', 'detail' => $detail, 'latency_ms' => round((microtime(true) - $start) * 1000, 1)];
            } catch (Throwable $e) {
                $checks[$name] = ['status' => 'error', 'detail' => substr($e->getMessage(), 0, 200), 'latency_ms' => round((microtime(true) - $start) * 1000, 1)];
            }
        };

        $check('database', function (): string {
            DB::select('SELECT 1');

            return DB::connection()->getDriverName();
        });
        $check('cache', function (): string {
            Cache::put('ph.health.probe', 'ok', 10);

            return Cache::get('ph.health.probe') === 'ok' ? (string) config('cache.default') : 'probe failed';
        });
        $check('storage', function (): string {
            $path = storage_path('app');
            if (! is_writable($path)) {
                throw new \RuntimeException('storage/app not writable');
            }

            return 'writable';
        });
        $check('queue', function (): string {
            $pending = Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0;
            $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;

            return config('queue.default').": {$pending} pending, {$failed} failed";
        });

        $overall = collect($checks)->every(fn ($c) => $c['status'] === 'ok') ? 'ok' : 'degraded';

        return response()->json([
            'status' => $overall,
            'checks' => $checks,
            'integrations' => [
                'mail_mailer' => config('mail.default'),
                'r2_configured' => R2Signer::isConfigured(),
                'google_configured' => ! empty(config('services.google.client_id')),
                'chat_relay_configured' => ! empty(config('services.chat.relay_url')),
                'gemini_configured' => ! empty(config('services.gemini.api_key')),
                'turnstile_configured' => ! empty(config('services.turnstile.secret')),
            ],
            'versions' => [
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'cache_version' => $this->settings->int('cache.version', 1),
            ],
            'maintenance' => $this->settings->maintenance(),
            'scheduler_last_run_at' => $this->settings->get('ops.scheduler_last_run_at'),
            'session_driver' => config('session.driver'),
            'audit_failures' => (int) Cache::get('ops.audit_failures', 0),
            'queue_heartbeat_at' => Cache::get('ph.queue.heartbeat_at'),
            'server_now' => now()->toIso8601String(),
        ]);
    }

    /** GET /admin/ops/cache */
    public function cacheStatus(): JsonResponse
    {
        return response()->json(['cache' => [
            'driver' => config('cache.default'),
            'version' => $this->settings->int('cache.version', 1),
            'settings_cached' => Cache::has('ph.settings.v1'),
            'flags_cached' => Cache::has('ph.flags.v1'),
        ]]);
    }

    /** POST /admin/ops/cache/clear {scope: all|settings|catalog|flags} */
    public function cacheClear(Request $request): JsonResponse
    {
        $v = $request->validate(['scope' => ['sometimes', 'in:all,settings,catalog,flags']]);
        $scope = $v['scope'] ?? 'all';
        if ($scope === 'all') {
            Cache::flush();
        } else {
            $this->settings->forget();
            Cache::forget('ph.catalog.tree.v1');
            Cache::forget('ph.ip_rules.v1');
            Cache::forget('ph.policies.required.v1');
        }
        $version = $this->settings->int('cache.version', 1) + 1;
        $this->settings->set('cache.version', $version);
        AuditLogger::log($request, 'cache.cleared', null, null, ['scope' => $scope, 'version' => $version]);

        return $this->ok('Cache cleared.', 'ক্যাশ পরিষ্কার করা হয়েছে।', [
            'cache' => ['driver' => config('cache.default'), 'version' => $version, 'scope' => $scope],
        ]);
    }

    // ---- Backups (manage_backups) -------------------------------------------

    public function backupsIndex(Request $request): JsonResponse
    {
        $p = Backup::query()->orderByDesc('id')->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (Backup $b) => $this->serializeBackup($b))->all(),
            'meta' => $this->meta($p),
            'retention_count' => $this->settings->int('backups.retention_count', 14),
        ]);
    }

    public function backupsStore(Request $request): JsonResponse
    {
        $backup = $this->backups->create((int) $request->user()->id);
        AuditLogger::log($request, 'backup.created', Backup::class, $backup->id, [
            'status' => $backup->status, 'size_bytes' => $backup->size_bytes,
        ]);

        return $this->ok(
            $backup->status === 'completed' ? 'Backup created.' : 'Backup record created; see status/note.',
            $backup->status === 'completed' ? 'ব্যাকআপ তৈরি হয়েছে।' : 'ব্যাকআপ রেকর্ড তৈরি হয়েছে; অবস্থা দেখুন।',
            ['backup' => $this->serializeBackup($backup)],
            201,
        );
    }

    public function backupsShow(int $id): JsonResponse
    {
        $backup = Backup::query()->find($id) ?? $this->notFound('Backup not found.', 'ব্যাকআপ পাওয়া যায়নি।');

        return response()->json(['backup' => $this->serializeBackup($backup)]);
    }

    /** GET /admin/backups/{id}/download — presigned R2 URL or local file. */
    public function backupsDownload(Request $request, int $id): JsonResponse|BinaryFileResponse|\Illuminate\Http\Response
    {
        $backup = Backup::query()->find($id) ?? $this->notFound('Backup not found.', 'ব্যাকআপ পাওয়া যায়নি।');
        if ($backup->status !== 'completed' || $backup->storage_path === null) {
            throw new ApiException(
                'backup_not_available', 422,
                'This backup has no downloadable dump (see its status/note).',
                'এই ব্যাকআপের ডাউনলোডযোগ্য ডাম্প নেই (অবস্থা দেখুন)।',
                ['status' => $backup->status],
            );
        }
        AuditLogger::log($request, 'backup.downloaded', Backup::class, $backup->id, []);

        if (str_starts_with($backup->storage_path, 'r2:')) {
            $signer = R2Signer::fromEnv();
            if ($signer === null) {
                throw new ApiException('storage_not_configured', 501, 'File storage is not configured yet.', 'ফাইল সংরক্ষণ এখনো চালু হয়নি।');
            }

            return response()->json([
                'download_url' => $signer->presignGet(substr($backup->storage_path, 3), 300),
                'expires_in' => 300,
                'filename' => $backup->filename,
            ]);
        }

        $path = Storage::disk('local')->path($backup->storage_path);
        if (! is_file($path)) {
            throw new ApiException('backup_not_available', 422, 'Backup file is missing from storage.', 'ব্যাকআপ ফাইলটি পাওয়া যাচ্ছে না।');
        }
        if (str_ends_with($backup->storage_path, '.enc')) {
            $plain = BackupService::decryptContents((string) file_get_contents($path));

            return response($plain, 200, [
                'Content-Type' => 'application/sql',
                'Content-Disposition' => 'attachment; filename="'.str_replace('.enc', '', $backup->filename).'"',
                'X-Content-Type-Options' => 'nosniff',
                'Cache-Control' => 'no-store, private',
            ]);
        }

        return response()->download($path, $backup->filename ?? basename($path), [
            'Content-Type' => 'application/sql',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    private function serializeBackup(Backup $b): array
    {
        return [
            'id' => (int) $b->id, 'status' => $b->status, 'driver' => $b->driver,
            'filename' => $b->filename,
            'storage' => $b->storage_path === null ? null
                : (str_starts_with($b->storage_path, 'r2:') ? 'r2' : 'local'),
            'size_bytes' => $b->size_bytes !== null ? (int) $b->size_bytes : null,
            'checksum' => $b->checksum, 'note' => $b->note,
            'created_by' => $b->created_by !== null ? (int) $b->created_by : null,
            'completed_at' => $b->completed_at?->toIso8601String(),
            'created_at' => $b->created_at?->toIso8601String(),
        ];
    }

    // ---- Failed jobs -----------------------------------------------------------

    public function failedJobsIndex(Request $request): JsonResponse
    {
        if (! Schema::hasTable('failed_jobs')) {
            return response()->json(['data' => [], 'meta' => ['current_page' => 1, 'last_page' => 1, 'per_page' => 20, 'total' => 0]]);
        }
        $p = DB::table('failed_jobs')->orderByDesc('id')
            ->paginate($this->perPage($request), ['id', 'uuid', 'connection', 'queue', 'failed_at']);

        return response()->json([
            'data' => collect($p->items())->map(fn ($j) => [
                'id' => $j->uuid, 'uuid' => $j->uuid, 'numeric_id' => (int) $j->id, 'connection' => $j->connection,
                'queue' => $j->queue, 'failed_at' => $j->failed_at,
            ])->all(),
            'meta' => $this->meta($p),
            'pending_jobs' => Schema::hasTable('jobs') ? DB::table('jobs')->count() : 0,
        ]);
    }

    public function failedJobsRetry(Request $request, string $uuid): JsonResponse
    {
        Artisan::call('queue:retry', ['id' => [$uuid]]);
        AuditLogger::log($request, 'queue.failed_job_retried', null, null, ['uuid' => $uuid]);

        return $this->ok('Failed job queued for retry.', 'ব্যর্থ জব আবার চেষ্টার জন্য রাখা হয়েছে।');
    }

    public function failedJobsForget(Request $request, string $uuid): JsonResponse
    {
        Artisan::call('queue:forget', ['id' => $uuid]);
        AuditLogger::log($request, 'queue.failed_job_forgotten', null, null, ['uuid' => $uuid]);

        return $this->ok('Failed job removed.', 'ব্যর্থ জব সরানো হয়েছে।');
    }

    // ---- Danger zone: scoped platform reset (root only) --------------------

    /**
     * POST /admin/platform/reset {confirmation:"RESET", scopes:[...]}
     * Root-only, typed confirmation + step-up. Scoped data reset only:
     * users (incl. final root), catalog, questions, plans, settings,
     * policies and audit logs are never touched.
     */
    public function platformReset(Request $request): JsonResponse
    {
        if (! $request->user()->isRoot()) {
            throw new \App\Exceptions\ApiException('forbidden', 403,
                'Only root can reset platform data.', 'শুধু রুট প্ল্যাটফর্মের ডেটা রিসেট করতে পারে।');
        }
        $v = $request->validate([
            'confirmation' => ['required', 'string'],
            'scopes' => ['required', 'array', 'min:1'],
            'scopes.*' => ['string', \Illuminate\Validation\Rule::in([
                'attempts', 'orders_payments', 'subscriptions', 'support',
                'contact_messages', 'notifications', 'security_events',
                'client_errors', 'cache',
            ])],
            'current_password' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        if ($v['confirmation'] !== 'RESET') {
            throw new \App\Exceptions\ApiException('confirmation_mismatch', 422,
                'Type RESET to confirm.', 'নিশ্চিত করতে RESET লিখুন।');
        }
        \App\Support\ConfirmPassword::assert($request);

        $deleted = [];
        DB::transaction(function () use ($request, $v, &$deleted): void {
            foreach (array_unique($v['scopes']) as $scope) {
                $deleted[$scope] = match ($scope) {
                    'attempts' => tap(DB::table('exam_attempts')->count(), function () {
                        DB::table('attempt_questions')->delete();
                        DB::table('exam_attempts')->delete();
                    }),
                    'orders_payments' => tap(DB::table('orders')->count(), function () {
                        DB::table('payment_claims')->delete();
                        DB::table('payments')->delete();
                        DB::table('voucher_redemptions')->delete();
                        DB::table('orders')->delete();
                    }),
                    'subscriptions' => DB::table('subscriptions')->delete(),
                    'support' => tap(DB::table('support_conversations')->count(), function () {
                        DB::table('support_messages')->delete();
                        DB::table('support_conversations')->delete();
                    }),
                    'contact_messages' => DB::table('contact_messages')->delete(),
                    'notifications' => DB::table('notifications')->delete(),
                    'security_events' => tap(DB::table('security_events')->count(), function () {
                        DB::table('security_events')->delete();
                        DB::table('login_attempts')->delete();
                    }),
                    'client_errors' => DB::table('client_errors')->delete(),
                    'cache' => 0,
                    default => 0,
                };
            }
            if (in_array('cache', $v['scopes'], true)) {
                \Illuminate\Support\Facades\Cache::flush();
            }
            AuditLogger::logStrict($request, 'platform.reset', null, null, [
                'scopes' => array_values(array_unique($v['scopes'])),
                'deleted' => $deleted,
            ]);
        });

        return $this->ok('Platform data reset complete.', 'প্ল্যাটফর্মের ডেটা রিসেট সম্পন্ন হয়েছে।', ['deleted' => $deleted]);
    }

    // ---- Deep analytics (view_analytics) -----------------------------------------

    /** GET /admin/analytics/deep?days=30 | ?from=&to= */
    public function analyticsDeep(Request $request): JsonResponse
    {
        $v = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:366'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        $to = isset($v['to']) ? now()->parse($v['to'])->endOfDay() : now();
        $from = isset($v['from'])
            ? now()->parse($v['from'])->startOfDay()
            : $to->copy()->subDays(((int) ($v['days'] ?? 30)) - 1)->startOfDay();
        if ($from->greaterThan($to) || $from->diffInDays($to) > 366) {
            throw new ApiException('validation_failed', 422, 'Date range must be within 366 days.', 'তারিখের পরিসর ৩৬৬ দিনের মধ্যে হতে হবে।');
        }

        $series = function (string $table, string $dateColumn, string $aggregate, array $extraWhere = []) use ($from, $to): array {
            $query = DB::table($table)->whereBetween($dateColumn, [$from, $to]);
            foreach ($extraWhere as [$column, $operator, $value]) {
                $query->where($column, $operator, $value);
            }

            return $query->groupByRaw("DATE({$dateColumn})")
                ->selectRaw("DATE({$dateColumn}) as day, {$aggregate} as value")
                ->orderBy('day')->get()
                ->map(fn ($r) => ['day' => (string) $r->day, 'value' => is_numeric($r->value) ? (float) $r->value : 0])
                ->all();
        };

        $revenueTotal = (float) DB::table('payments')->where('status', 'approved')
            ->whereBetween('created_at', [$from, $to])->sum('amount');
        $revenueByMethod = DB::table('payments')->where('status', 'approved')
            ->whereBetween('created_at', [$from, $to])->groupBy('method')
            ->selectRaw('method, COUNT(*) as payments, COALESCE(SUM(amount),0) as revenue')
            ->orderByDesc('revenue')->get()
            ->map(fn ($r) => ['method' => $r->method, 'payments' => (int) $r->payments, 'revenue' => (float) $r->revenue])->all();
        $revenueByPlan = DB::table('orders')->join('subscription_plans', 'subscription_plans.id', '=', 'orders.plan_id')
            ->where('orders.status', 'approved')->whereBetween('orders.created_at', [$from, $to])
            ->groupBy('subscription_plans.id', 'subscription_plans.name_en', 'subscription_plans.name_bn')
            ->selectRaw('subscription_plans.id as plan_id, subscription_plans.name_en, subscription_plans.name_bn, COUNT(*) as orders, COALESCE(SUM(orders.total_amount),0) as revenue')
            ->orderByDesc('revenue')->limit(50)->get()
            ->map(fn ($r) => ['plan_id' => (int) $r->plan_id, 'name_en' => $r->name_en, 'name_bn' => $r->name_bn, 'orders' => (int) $r->orders, 'revenue' => (float) $r->revenue])->all();

        $attemptsByLevel = DB::table('exam_attempts')
            ->join('exams', 'exams.id', '=', 'exam_attempts.exam_id')
            ->leftJoin('levels', 'levels.id', '=', 'exams.level_id')
            ->leftJoin('tracks', 'tracks.id', '=', 'levels.track_id')
            ->whereBetween('exam_attempts.started_at', [$from, $to])
            ->groupBy('levels.id', 'levels.name_en', 'tracks.id', 'tracks.name_en')
            ->selectRaw('levels.id as level_id, levels.name_en as level_name, tracks.id as track_id, tracks.name_en as track_name, COUNT(*) as attempts, SUM(CASE WHEN exam_attempts.status=\'graded\' THEN 1 ELSE 0 END) as graded, AVG(CASE WHEN exam_attempts.max_score>0 THEN exam_attempts.score*100.0/exam_attempts.max_score END) as avg_percent')
            ->orderByDesc('attempts')->limit(100)->get()
            ->map(fn ($r) => [
                'level_id' => $r->level_id !== null ? (int) $r->level_id : null, 'level_name' => $r->level_name,
                'track_id' => $r->track_id !== null ? (int) $r->track_id : null, 'track_name' => $r->track_name,
                'attempts' => (int) $r->attempts, 'graded' => (int) $r->graded,
                'avg_percent' => $r->avg_percent !== null ? round((float) $r->avg_percent, 2) : null,
            ])->all();

        $questionStats = DB::table('attempt_questions')
            ->join('exam_attempts', 'exam_attempts.id', '=', 'attempt_questions.attempt_id')
            ->join('questions', 'questions.id', '=', 'attempt_questions.question_id')
            ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
            ->where('exam_attempts.status', 'graded')
            ->whereBetween('exam_attempts.submitted_at', [$from, $to])
            ->groupBy('subjects.id', 'subjects.name_en', 'subjects.name_bn')
            ->selectRaw('subjects.id as subject_id, subjects.name_en, subjects.name_bn, COUNT(*) as answered, SUM(CASE WHEN attempt_questions.is_correct=1 THEN 1 ELSE 0 END) as correct')
            ->orderByDesc('answered')->limit(50)->get()
            ->map(fn ($r) => [
                'subject_id' => (int) $r->subject_id, 'name_en' => $r->name_en, 'name_bn' => $r->name_bn,
                'answered' => (int) $r->answered, 'correct' => (int) $r->correct,
                'accuracy_percent' => $r->answered > 0 ? round($r->correct * 100.0 / $r->answered, 2) : null,
            ])->all();

        return response()->json(['analytics' => [
            'range' => ['from' => $from->toIso8601String(), 'to' => $to->toIso8601String()],
            'revenue' => [
                'total' => $revenueTotal,
                'by_method' => $revenueByMethod,
                'by_plan' => $revenueByPlan,
                'series' => $series('payments', 'created_at', 'COALESCE(SUM(amount),0)', [['status', '=', 'approved']]),
            ],
            'signups' => [
                'total' => DB::table('users')->whereBetween('created_at', [$from, $to])->count(),
                'series' => $series('users', 'created_at', 'COUNT(*)'),
            ],
            'attempts' => [
                'total' => DB::table('exam_attempts')->whereBetween('started_at', [$from, $to])->count(),
                'graded' => DB::table('exam_attempts')->where('status', 'graded')->whereBetween('started_at', [$from, $to])->count(),
                'series' => $series('exam_attempts', 'started_at', 'COUNT(*)'),
                'by_level' => $attemptsByLevel,
            ],
            'subscriptions' => [
                'active' => DB::table('subscriptions')->where('status', 'active')->where('expires_at', '>', now())->count(),
                'new_in_range' => DB::table('subscriptions')->whereBetween('created_at', [$from, $to])->count(),
                'cancelled_in_range' => DB::table('subscriptions')->where('status', 'cancelled')->whereBetween('updated_at', [$from, $to])->count(),
            ],
            'orders' => [
                'total' => DB::table('orders')->whereBetween('created_at', [$from, $to])->count(),
                'approved' => DB::table('orders')->where('status', 'approved')->whereBetween('created_at', [$from, $to])->count(),
                'pending' => DB::table('orders')->whereIn('status', ['pending', 'payment_submitted'])->count(),
            ],
            'question_stats_by_subject' => $questionStats,
        ]]);
    }
}
