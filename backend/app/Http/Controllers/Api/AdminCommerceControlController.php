<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Models\ExamAttempt;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\User;
use App\Services\ExamService;
use App\Services\ScoringService;
use App\Support\AuditLogger;
use App\Support\CsvExporter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Subscriptions admin (manage_subscriptions), results admin
 * (view_results), payment refund (approve_payments), CSV exports
 * (per-type permission, formula-injection guarded, audit-logged).
 */
class AdminCommerceControlController extends Controller
{
    use ControlPlaneHelpers;

    // ---- Subscriptions -------------------------------------------------------

    public function subscriptionsIndex(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['active', 'expired', 'cancelled'])],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'plan_id' => ['nullable', 'integer', 'min:1'],
            'level_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
            'search' => ['nullable', 'string', 'max:120'],
            'expiring_days' => ['nullable', 'integer', 'min:1', 'max:365'],
        ]);
        $query = Subscription::query()->with(['user:id,name,email', 'plan:id,name_en,name_bn', 'level:id,name_en,name_bn'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', (int) $request->query('user_id')))
            ->when($request->filled('plan_id'), fn ($q) => $q->where('plan_id', (int) $request->query('plan_id')))
            ->when($request->filled('level_id'), function ($q) use ($request) {
                // Subscriptions covering this level: all/track/levels
                // scope or legacy level_id.
                $levelId = (int) $request->query('level_id');
                $trackId = \App\Models\Level::query()->whereKey($levelId)->value('track_id');
                $q->where(fn ($w) => $w->where('scope_type', 'all')
                    ->orWhere(fn ($w2) => $w2->whereNull('scope_type')->whereNull('level_id'))
                    ->orWhere('level_id', $levelId)
                    ->when($trackId !== null, fn ($w2) => $w2->orWhere(
                        fn ($w3) => $w3->where('scope_type', 'track')->where('track_id', (int) $trackId)))
                    ->orWhereIn('id', DB::table('subscription_levels')
                        ->where('level_id', $levelId)->select('subscription_id')));
            })
            ->when($request->filled('expiring_days'), fn ($q) => $q->where('status', 'active')
                ->whereBetween('expires_at', [now(), now()->addDays((int) $request->query('expiring_days'))]))
            ->when($request->filled('q') || $request->filled('search'), fn ($q) => $q->whereHas('user', fn ($w) => $w
                ->whereRaw("name LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('search') ?: $request->query('q'))])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('search') ?: $request->query('q'))])));
        $query = $this->applyDateRange($query, $request);
        $p = $this->applySort($query, $request, ['created_at', 'expires_at', 'starts_at'])->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (Subscription $s) => $this->serializeSubscription($s))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function subscriptionsShow(int $id): JsonResponse
    {
        $sub = Subscription::query()->with(['user:id,name,email', 'plan:id,name_en,name_bn', 'level:id,name_en,name_bn'])->find($id)
            ?? $this->notFound('Subscription not found.', 'সাবস্ক্রিপশন পাওয়া যায়নি।');

        return response()->json(['subscription' => $this->serializeSubscription($sub)]);
    }

    /** V-8: no self-dealing with manage_subscriptions. */
    private function assertNotSelfGrant(Request $request, int $targetUserId): void
    {
        if ((int) $request->user()->id === $targetUserId && ! $request->user()->isRoot()) {
            throw new ApiException('self_grant_forbidden', 403, 'You cannot grant or extend your own subscription.', 'নিজের সাবস্ক্রিপশন নিজে দেওয়া বা বাড়ানো যাবে না।');
        }
    }

    /** Non-root manual grants are capped per operation (V-8). */
    private function assertDurationCap(Request $request, int $days): void
    {
        if (! $request->user()->isRoot() && $days > 366) {
            throw new ApiException('forbidden', 403, 'Only root can grant more than 366 days at once.', 'শুধু রুট একবারে ৩৬৬ দিনের বেশি দিতে পারে।');
        }
    }

    /**
     * W-3 cumulative cap: the per-operation cap was repeatable
     * (grant 366d, extend +366 x5 => 5-year horizon). For non-root
     * grantors the RESULTING expiry may never pass now+366d, however
     * many operations or grantors are involved — reciprocal pairs
     * included. Root keeps the 5-year grantSubscription horizon.
     */
    private function assertNonRootHorizon(Request $request, \Illuminate\Support\Carbon $resultingExpiry): void
    {
        if (! $request->user()->isRoot() && $resultingExpiry->greaterThan(now()->addDays(366))) {
            throw new ApiException('subscription_horizon_cap', 403,
                'Non-root grants cannot extend a subscription beyond 366 days from now. Ask root for a longer grant.',
                'রুট ছাড়া এখন থেকে ৩৬৬ দিনের বেশি সাবস্ক্রিপশন দেওয়া যাবে না। দীর্ঘ মেয়াদের জন্য রুটকে বলুন।');
        }
    }

    /** POST /admin/subscriptions — manual grant. */
    public function subscriptionsStore(Request $request): JsonResponse
    {
        $v = $request->validate([
            'user_id' => ['required', 'integer', 'min:1', 'exists:users,id'],
            'plan_id' => ['nullable', 'integer', 'min:1', 'exists:subscription_plans,id'],
            'level_id' => ['nullable', 'integer', 'min:1', 'exists:levels,id'],
            'scope_type' => ['nullable', Rule::in(['all', 'track', 'levels'])],
            'track_id' => ['nullable', 'integer', 'min:1', 'exists:tracks,id'],
            'level_ids' => ['nullable', 'array', 'max:500'],
            'level_ids.*' => ['integer', 'min:1', 'exists:levels,id'],
            'duration_days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:2000'],
            'current_password' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);
        $this->assertNotSelfGrant($request, (int) $v['user_id']);
        \App\Support\ConfirmPassword::assert($request);
        $plan = ! empty($v['plan_id'])
            ? \App\Models\SubscriptionPlan::query()->find((int) $v['plan_id']) : null;
        $startsAt = isset($v['starts_at']) ? now()->parse($v['starts_at']) : now();
        // Custom scope wins; otherwise the plan's scope; else all.
        // Legacy level_id still selects a single level.
        $scope = \App\Support\PlanScope::normalize($v, null,
            $plan !== null ? \App\Support\PlanScope::fromModel($plan) : \App\Support\PlanScope::all(),
            legacyNullMeansAll: false);
        $levelId = $scope['level_id'];
        if (! empty($v['expires_at'])) {
            $expiresAt = now()->parse($v['expires_at']);
            $base = $startsAt->greaterThan(now()) ? $startsAt : now();
            if ($expiresAt->lessThanOrEqualTo($base)) {
                throw new ApiException('validation_failed', 422, 'Expiry must be in the future.', 'মেয়াদ ভবিষ্যতে হতে হবে।',
                    ['errors' => ['expires_at' => ['Expiry must be in the future.']]]);
            }
            $duration = max(1, (int) ceil($base->diffInSeconds($expiresAt) / 86400));
        } else {
            $duration = (int) ($v['duration_days'] ?? $plan?->duration_days ?? 30);
        }
        $this->assertDurationCap($request, $duration);
        if ($startsAt->greaterThan(now()->addDay()) && ! $request->user()->isRoot()) {
            throw new ApiException('forbidden', 403, 'Only root can schedule a future subscription start.', 'শুধু রুট ভবিষ্যতে শুরু হওয়া সাবস্ক্রিপশন দিতে পারে।');
        }
        // W-3: judge the cumulative resulting expiry, not this op.
        if ($startsAt->greaterThan(now())) {
            $this->assertNonRootHorizon($request, $startsAt->copy()->addDays($duration));
        } else {
            $existingExpiry = \App\Support\Entitlement::overlappingExpiry((int) $v['user_id'], $scope);
            $base = $existingExpiry !== null && $existingExpiry->greaterThan(now())
                ? $existingExpiry : now();
            $this->assertNonRootHorizon($request, $base->copy()->addDays($duration));
        }
        if ($startsAt->greaterThan(now())) {
            // Future-dated grant: explicit row, horizon-capped (5y).
            $sub = DB::transaction(function () use ($v, $scope, $startsAt, $duration) {
                $sub = Subscription::create(array_merge(\App\Support\PlanScope::columns($scope), [
                    'user_id' => (int) $v['user_id'],
                    'plan_id' => $v['plan_id'] ?? null,
                    'status' => 'active',
                    'starts_at' => $startsAt,
                    'expires_at' => $startsAt->copy()->addDays($duration)->min(now()->addYears(5)),
                    'source' => 'admin',
                    'note' => $v['note'] ?? null,
                ]));
                \App\Support\PlanScope::syncPivot($sub, $scope);

                return $sub;
            });
        } else {
            // Route through grantSubscription (V-8/S-36): user-row lock,
            // same-scope extension instead of stacking, 5y horizon.
            $sub = DB::transaction(fn () => \App\Services\OrderService::grantSubscription(
                (int) $v['user_id'],
                isset($v['plan_id']) ? (int) $v['plan_id'] : null,
                $levelId !== null ? (int) $levelId : null,
                $duration,
                'admin',
                $scope,
            ));
            if (! empty($v['note'])) {
                $sub->forceFill(['note' => $v['note']])->save();
            }
        }
        AuditLogger::log($request, 'subscription.granted', Subscription::class, $sub->id, [
            'user_id' => $sub->user_id, 'plan_id' => $sub->plan_id, 'duration_days' => $duration,
            'scope' => \App\Support\PlanScope::snapshot($scope),
            'expires_at' => $sub->refresh()->expires_at?->toIso8601String(),
        ]);

        return $this->ok('Subscription granted.', 'সাবস্ক্রিপশন দেওয়া হয়েছে।', ['subscription' => $this->serializeSubscription($sub->refresh())], 201);
    }

    /** POST /admin/subscriptions/{id}/extend {days} */
    public function subscriptionsExtend(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['days' => ['required', 'integer', 'min:1', 'max:3650'], 'note' => ['nullable', 'string', 'max:2000'],
            'current_password' => ['sometimes', 'nullable', 'string', 'max:255']]);
        $sub = Subscription::query()->find($id) ?? $this->notFound('Subscription not found.', 'সাবস্ক্রিপশন পাওয়া যায়নি।');
        $this->assertNotSelfGrant($request, (int) $sub->user_id);
        $this->assertDurationCap($request, (int) $v['days']);
        \App\Support\ConfirmPassword::assert($request);
        $base = $sub->expires_at !== null && $sub->expires_at->greaterThan(now()) ? $sub->expires_at : now();
        // W-3 cumulative horizon (repeat-extend was the bypass).
        $this->assertNonRootHorizon($request, $base->copy()->addDays((int) $v['days']));
        $sub->forceFill([
            'expires_at' => $base->copy()->addDays((int) $v['days'])->min(now()->addYears(5)),
            'status' => 'active',
            'note' => $v['note'] ?? $sub->note,
        ])->save();
        AuditLogger::log($request, 'subscription.extended', Subscription::class, $sub->id, ['days' => (int) $v['days'], 'expires_at' => $sub->expires_at->toIso8601String()]);

        return $this->ok('Subscription extended.', 'সাবস্ক্রিপশন বাড়ানো হয়েছে।', ['subscription' => $this->serializeSubscription($sub->refresh())]);
    }

    /** POST /admin/subscriptions/{id}/cancel {reason?} (revoke). */
    public function subscriptionsCancel(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['reason' => ['nullable', 'string', 'max:255']]);
        $sub = Subscription::query()->find($id) ?? $this->notFound('Subscription not found.', 'সাবস্ক্রিপশন পাওয়া যায়নি।');
        $sub->forceFill([
            'status' => 'cancelled',
            'cancelled_reason' => $v['reason'] ?? null,
            'expires_at' => $sub->expires_at !== null && $sub->expires_at->lessThan(now()) ? $sub->expires_at : now(),
        ])->save();
        AuditLogger::log($request, 'subscription.cancelled', Subscription::class, $sub->id, ['reason' => $v['reason'] ?? null]);

        return $this->ok('Subscription cancelled.', 'সাবস্ক্রিপশন বাতিল করা হয়েছে।', ['subscription' => $this->serializeSubscription($sub->refresh())]);
    }

    /** POST /admin/subscriptions/{id}/reactivate {days?} */
    public function subscriptionsReactivate(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['days' => ['nullable', 'integer', 'min:1', 'max:3650'],
            'current_password' => ['sometimes', 'nullable', 'string', 'max:255']]);
        $sub = Subscription::query()->find($id) ?? $this->notFound('Subscription not found.', 'সাবস্ক্রিপশন পাওয়া যায়নি।');
        $this->assertNotSelfGrant($request, (int) $sub->user_id);
        $days = (int) ($v['days'] ?? 30);
        $this->assertDurationCap($request, $days);
        $this->assertNonRootHorizon($request, now()->addDays($days));
        \App\Support\ConfirmPassword::assert($request);
        $sub->forceFill([
            'status' => 'active', 'cancelled_reason' => null,
            'starts_at' => $sub->starts_at !== null && $sub->starts_at->lessThan(now()) ? $sub->starts_at : now(),
            'expires_at' => now()->addDays($days)->min(now()->addYears(5)),
        ])->save();
        AuditLogger::log($request, 'subscription.reactivated', Subscription::class, $sub->id, ['days' => $days]);

        return $this->ok('Subscription reactivated.', 'সাবস্ক্রিপশন আবার চালু হয়েছে।', ['subscription' => $this->serializeSubscription($sub->refresh())]);
    }

    private function serializeSubscription(Subscription $s): array
    {
        return array_merge([
            'id' => (int) $s->id, 'user_id' => (int) $s->user_id,
            'user' => $s->relationLoaded('user') && $s->user
                ? ['id' => (int) $s->user->id, 'name' => $s->user->name, 'email' => $s->user->email] : null,
            'plan_id' => $s->plan_id !== null ? (int) $s->plan_id : null,
            'plan' => $s->relationLoaded('plan') && $s->plan
                ? ['id' => (int) $s->plan->id, 'name_en' => $s->plan->name_en, 'name_bn' => $s->plan->name_bn] : null,
            'level_id' => $s->level_id !== null ? (int) $s->level_id : null,
            'level' => $s->relationLoaded('level') && $s->level
                ? ['id' => (int) $s->level->id, 'name_en' => $s->level->name_en, 'name_bn' => $s->level->name_bn] : null,
            'status' => $s->status, 'source' => $s->source,
            'starts_at' => $s->starts_at?->toIso8601String(),
            'expires_at' => $s->expires_at?->toIso8601String(),
            'is_active' => $s->isActive(),
            'note' => $s->note, 'cancelled_reason' => $s->cancelled_reason,
            'created_at' => $s->created_at?->toIso8601String(),
        ], \App\Support\PlanScopeSerializer::scopeFields($s));
    }

    // ---- Results admin (view_results) -------------------------------------------

    public function resultsIndex(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['in_progress', 'submitted', 'graded', 'expired', 'abandoned', 'invalidated'])],
            'mode' => ['nullable', Rule::in(['practice', 'adhoc', 'scheduled', 'model_test'])],
            'exam_id' => ['nullable', 'integer', 'min:1'],
            'user_id' => ['nullable', 'integer', 'min:1'],
            'q' => ['nullable', 'string', 'max:120'],
            'search' => ['nullable', 'string', 'max:120'],
            'score_min' => ['nullable', 'numeric'],
            'score_max' => ['nullable', 'numeric'],
        ]);
        $query = $this->resultsQuery($request);
        $p = $this->applySort($query, $request, ['submitted_at', 'started_at', 'score', 'created_at'], 'submitted_at')
            ->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (ExamAttempt $a) => $this->serializeResult($a))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    private function resultsQuery(Request $request)
    {
        $query = ExamAttempt::query()->with(['user:id,name,email', 'exam:id,title_en,title_bn,mode'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('mode'), fn ($q) => $q->where('mode', $request->query('mode')))
            ->when($request->filled('exam_id'), fn ($q) => $q->where('exam_id', (int) $request->query('exam_id')))
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', (int) $request->query('user_id')))
            ->when($request->filled('score_min'), fn ($q) => $q->where('score', '>=', (float) $request->query('score_min')))
            ->when($request->filled('score_max'), fn ($q) => $q->where('score', '<=', (float) $request->query('score_max')))
            ->when($request->filled('q') || $request->filled('search'), fn ($q) => $q->where(fn ($w) => $w
                ->whereHas('user', fn ($u) => $u->whereRaw("name LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('search') ?: $request->query('q'))])
                    ->orWhereRaw("email LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('search') ?: $request->query('q'))]))
                ->orWhereHas('exam', fn ($e) => $e->whereRaw("title_en LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('search') ?: $request->query('q'))]))));

        return $this->applyDateRange($query, $request, 'started_at');
    }

    public function resultsShow(Request $request, int $id, ExamService $exams): JsonResponse
    {
        $attempt = ExamAttempt::query()->with(['user:id,name,email', 'exam:id,title_en,title_bn,mode'])->find($id)
            ?? $this->notFound('Result not found.', 'ফলাফল পাওয়া যায়নি।');
        AuditLogger::log($request, 'result.viewed', ExamAttempt::class, $attempt->id, []);

        return response()->json([
            'result' => $this->serializeResult($attempt),
            'attempt' => $exams->serializeAttempt($attempt),
        ]);
    }

    /** POST /admin/results/{id}/invalidate {reason} */
    public function resultsInvalidate(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:255'],
            'current_password' => ['sometimes', 'nullable', 'string', 'max:255']]);
        \App\Support\ConfirmPassword::assert($request);
        $attempt = ExamAttempt::query()->find($id) ?? $this->notFound('Result not found.', 'ফলাফল পাওয়া যায়নি।');
        if ($attempt->status === 'invalidated') {
            throw new ApiException('already_invalidated', 422, 'This result is already invalidated.', 'এই ফলাফল ইতিমধ্যে বাতিল করা হয়েছে।');
        }
        $attempt->forceFill([
            'status' => 'invalidated',
            'invalidated_by' => $request->user()->id,
            'invalidated_at' => now(),
            'invalidation_reason' => $v['reason'],
        ])->save();
        AuditLogger::log($request, 'result.invalidated', ExamAttempt::class, $attempt->id, ['reason' => $v['reason']]);

        return $this->ok('Result invalidated.', 'ফলাফল বাতিল করা হয়েছে।', ['result' => $this->serializeResult($attempt->refresh())]);
    }

    /** POST /admin/results/{id}/regrade — recompute from snapshots. */
    public function resultsRegrade(Request $request, int $id, ScoringService $scoring): JsonResponse
    {
        $attempt = ExamAttempt::query()->find($id) ?? $this->notFound('Result not found.', 'ফলাফল পাওয়া যায়নি।');
        if (! in_array($attempt->status, ['graded', 'invalidated'], true)) {
            throw new ApiException('attempt_not_graded', 422, 'Only a graded attempt can be regraded.', 'শুধু মূল্যায়ন করা প্রচেষ্টা আবার মূল্যায়ন করা যাবে।');
        }
        $attempt->forceFill(['status' => 'submitted'])->save();
        $summary = $scoring->grade($attempt->refresh());
        AuditLogger::log($request, 'result.regraded', ExamAttempt::class, $attempt->id, $summary);

        return $this->ok('Result regraded.', 'ফলাফল আবার মূল্যায়ন করা হয়েছে।', [
            'result' => $this->serializeResult($attempt->refresh()),
            'summary' => $summary,
        ]);
    }

    private function serializeResult(ExamAttempt $a): array
    {
        return [
            'id' => (int) $a->id, 'user_id' => (int) $a->user_id,
            'user' => $a->relationLoaded('user') && $a->user
                ? ['id' => (int) $a->user->id, 'name' => $a->user->name, 'email' => $a->user->email] : null,
            'exam_id' => $a->exam_id !== null ? (int) $a->exam_id : null,
            'exam' => $a->relationLoaded('exam') && $a->exam
                ? ['id' => (int) $a->exam->id, 'title_en' => $a->exam->title_en, 'title_bn' => $a->exam->title_bn, 'mode' => $a->exam->mode] : null,
            'mode' => $a->mode, 'status' => $a->status,
            'score' => $a->score !== null ? (float) $a->score : null,
            'max_score' => $a->max_score !== null ? (float) $a->max_score : null,
            'score_percent' => $a->max_score !== null && (float) $a->max_score > 0
                ? round((float) $a->score * 100.0 / (float) $a->max_score, 2) : null,
            'correct_count' => (int) $a->correct_count,
            'wrong_count' => (int) $a->wrong_count,
            'skipped_count' => (int) $a->skipped_count,
            'started_at' => $a->started_at?->toIso8601String(),
            'submitted_at' => $a->submitted_at?->toIso8601String(),
            'invalidated_by' => $a->invalidated_by !== null ? (int) $a->invalidated_by : null,
            'invalidated_at' => $a->invalidated_at?->toIso8601String(),
            'invalidation_reason' => $a->invalidation_reason,
        ];
    }

    // ---- Refund (S-38) -------------------------------------------------------------

    /** POST /admin/payments/{id}/refund {reason} — revoke granted access. */
    public function refundPayment(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['reason' => ['required', 'string', 'min:3', 'max:1000']]);
        $result = DB::transaction(function () use ($request, $id, $v): array {
            $payment = Payment::query()->lockForUpdate()->find($id)
                ?? $this->notFound('Payment not found.', 'পেমেন্ট পাওয়া যায়নি।');
            if ($payment->status !== 'approved') {
                throw new ApiException('payment_not_approved', 422, 'Only an approved payment can be refunded.', 'শুধু অনুমোদিত পেমেন্ট রিফান্ড করা যাবে।');
            }
            if ((int) $payment->user_id === (int) $request->user()->id) {
                throw new ApiException('self_approval_forbidden', 403, 'You cannot refund your own payment.', 'নিজের পেমেন্ট নিজে রিফান্ড করা যাবে না।');
            }
            $order = DB::table('orders')->where('id', $payment->order_id)->lockForUpdate()->first();
            $payment->forceFill(['status' => 'refunded', 'admin_note' => $v['reason']])->save();
            DB::table('orders')->where('id', $payment->order_id)->update(['status' => 'refunded', 'updated_at' => now()]);
            // Shorten by exactly what this order granted (snapshot
            // duration) instead of cancelling every active sub for the
            // plan+user, which also killed legitimately bought access.
            $revoked = 0;
            if ($order !== null) {
                $snapshot = json_decode((string) ($order->plan_snapshot ?? ''), true);
                $grantedDays = (int) ($snapshot['duration_days'] ?? 0);
                $subs = Subscription::query()
                    ->where('user_id', $order->user_id)
                    ->where('plan_id', $order->plan_id)
                    ->where('status', 'active')
                    ->lockForUpdate()->get();
                foreach ($subs as $sub) {
                    $newExpiry = $grantedDays > 0 && $sub->expires_at !== null
                        ? $sub->expires_at->copy()->subDays($grantedDays)
                        : now();
                    if ($newExpiry->lessThanOrEqualTo(now())) {
                        $sub->forceFill(['status' => 'cancelled',
                            'cancelled_reason' => 'Refund: '.$v['reason'],
                            'expires_at' => now()])->save();
                    } else {
                        $sub->forceFill(['expires_at' => $newExpiry])->save();
                    }
                    $revoked++;
                }
            }
            DB::table('payment_claims')
                ->where('payment_id', $payment->id)
                ->update(['status' => 'released', 'updated_at' => now()]);

            return ['payment' => $payment->refresh(), 'revoked' => $revoked];
        });
        AuditLogger::log($request, 'payment.refunded', Payment::class, $id, [
            'reason' => $v['reason'], 'subscriptions_revoked' => $result['revoked'],
            'amount' => (float) $result['payment']->amount,
        ]);

        return $this->ok('Payment refunded and access revoked.', 'পেমেন্ট রিফান্ড ও অ্যাক্সেস বাতিল করা হয়েছে।', [
            'payment_id' => $id, 'status' => 'refunded', 'subscriptions_revoked' => $result['revoked'],
        ]);
    }

    // ---- CSV exports -----------------------------------------------------------------

    /** @var array<string, string> export type => required permission */
    private const EXPORT_PERMISSIONS = [
        'users' => 'manage_students',
        'orders' => 'view_orders',
        'payments' => 'view_orders',
        'results' => 'view_results',
        'audit-logs' => 'view_audit_logs',
        'subscriptions' => 'manage_subscriptions',
        'contact-messages' => 'manage_content',
        'questions' => 'manage_questions',
    ];

    /** GET /admin/exports/{type} — streamed CSV, capped, audited. */
    public function export(Request $request, string $type): StreamedResponse
    {
        $permission = self::EXPORT_PERMISSIONS[$type] ?? null;
        if ($permission === null) {
            $this->notFound('Export not found.', 'এক্সপোর্ট পাওয়া যায়নি।');
        }
        $user = $request->user();
        if (! $user->isRoot() && ! $user->hasPermission($permission)) {
            throw new ApiException('forbidden', 403, 'You do not have permission to do this.', 'এটি করার অনুমতি আপনার নেই।');
        }
        $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'status' => ['nullable', 'string', 'max:32'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:5000'],
        ]);
        $limit = (int) ($request->query('limit', 5000));
        [$headers, $rows] = $this->exportData($request, $type, $limit);
        AuditLogger::log($request, 'export.created', null, null, ['type' => $type, 'rows' => count($rows)]);

        return CsvExporter::stream(
            'porikkhar-hall-'.$type.'-'.now()->format('Ymd-His').'.csv',
            $headers,
            $rows,
        );
    }

    /** @return array{0: list<string>, 1: list<list<mixed>>} */
    private function exportData(Request $request, string $type, int $limit): array
    {
        $q = $request->query('q');
        $status = $request->query('status');
        $range = function ($query, string $column = 'created_at') use ($request) {
            if ($request->filled('from')) {
                $query->where($column, '>=', $request->query('from'));
            }
            if ($request->filled('to')) {
                $query->where($column, '<=', $request->query('to'));
            }

            return $query;
        };

        switch ($type) {
            case 'users':
                $query = DB::table('users')
                    ->when($status, fn ($x) => $x->where('status', $status))
                    ->when($q, fn ($x) => $x->where(fn ($w) => $w->whereRaw("name LIKE ? ESCAPE '!'", [$this->likeTerm($q)])->orWhereRaw("email LIKE ? ESCAPE '!'", [$this->likeTerm($q)])));
                $rows = $range($query)->orderByDesc('id')->limit($limit)
                    ->get(['id', 'name', 'email', 'phone', 'role', 'status', 'locale', 'email_verified_at', 'created_at'])
                    ->map(fn ($r) => [$r->id, $r->name, $r->email, $r->phone, $r->role, $r->status, $r->locale, $r->email_verified_at, $r->created_at])->all();

                return [['id', 'name', 'email', 'phone', 'role', 'status', 'locale', 'email_verified_at', 'created_at'], $rows];
            case 'orders':
                $query = DB::table('orders')->join('users', 'users.id', '=', 'orders.user_id')
                    ->when($status, fn ($x) => $x->where('orders.status', $status))
                    ->when($q, fn ($x) => $x->where(fn ($w) => $w->whereRaw("orders.public_code LIKE ? ESCAPE '!'", [$this->likeTerm($q)])->orWhereRaw("users.email LIKE ? ESCAPE '!'", [$this->likeTerm($q)])));
                $rows = $range($query, 'orders.created_at')->orderByDesc('orders.id')->limit($limit)
                    ->get(['orders.id', 'orders.public_code', 'users.email', 'orders.plan_id', 'orders.amount', 'orders.discount_amount', 'orders.total_amount', 'orders.status', 'orders.created_at'])
                    ->map(fn ($r) => [$r->id, $r->public_code, $r->email, $r->plan_id, $r->amount, $r->discount_amount, $r->total_amount, $r->status, $r->created_at])->all();

                return [['id', 'public_code', 'email', 'plan_id', 'amount', 'discount_amount', 'total_amount', 'status', 'created_at'], $rows];
            case 'payments':
                $query = DB::table('payments')->join('users', 'users.id', '=', 'payments.user_id')
                    ->when($status, fn ($x) => $x->where('payments.status', $status))
                    ->when($q, fn ($x) => $x->where(fn ($w) => $w->whereRaw("payments.transaction_id LIKE ? ESCAPE '!'", [$this->likeTerm($q)])->orWhereRaw("users.email LIKE ? ESCAPE '!'", [$this->likeTerm($q)])));
                $rows = $range($query, 'payments.created_at')->orderByDesc('payments.id')->limit($limit)
                    ->get(['payments.id', 'payments.order_id', 'users.email', 'payments.method', 'payments.transaction_id', 'payments.amount', 'payments.status', 'payments.reviewed_by', 'payments.created_at'])
                    ->map(fn ($r) => [$r->id, $r->order_id, $r->email, $r->method, $r->transaction_id, $r->amount, $r->status, $r->reviewed_by, $r->created_at])->all();

                return [['id', 'order_id', 'email', 'method', 'transaction_id', 'amount', 'status', 'reviewed_by', 'created_at'], $rows];
            case 'results':
                $attempts = $this->resultsQuery($request)->orderByDesc('submitted_at')->limit($limit)->get();
                $rows = $attempts->map(fn (ExamAttempt $a) => [
                    $a->id, $a->user?->name, $a->user?->email, $a->exam?->title_en, $a->mode, $a->status,
                    $a->score, $a->max_score, $a->correct_count, $a->wrong_count, $a->skipped_count,
                    $a->started_at?->toIso8601String(), $a->submitted_at?->toIso8601String(),
                ])->all();

                return [['id', 'student_name', 'email', 'exam', 'mode', 'status', 'score', 'max_score', 'correct', 'wrong', 'skipped', 'started_at', 'submitted_at'], $rows];
            case 'audit-logs':
                $query = DB::table('audit_logs')->leftJoin('users', 'users.id', '=', 'audit_logs.user_id')
                    ->when($q, fn ($x) => $x->whereRaw("audit_logs.action LIKE ? ESCAPE '!'", [$this->likeTerm($q)]));
                $rows = $range($query, 'audit_logs.created_at')->orderByDesc('audit_logs.id')->limit($limit)
                    ->get(['audit_logs.id', 'users.email', 'audit_logs.action', 'audit_logs.subject_type', 'audit_logs.subject_id', 'audit_logs.ip_address', 'audit_logs.created_at'])
                    ->map(fn ($r) => [$r->id, $r->email, $r->action, $r->subject_type, $r->subject_id, $r->ip_address, $r->created_at])->all();

                return [['id', 'actor_email', 'action', 'subject_type', 'subject_id', 'ip_address', 'created_at'], $rows];
            case 'subscriptions':
                $query = DB::table('subscriptions')->join('users', 'users.id', '=', 'subscriptions.user_id')
                    ->when($status, fn ($x) => $x->where('subscriptions.status', $status))
                    ->when($q, fn ($x) => $x->whereRaw("users.email LIKE ? ESCAPE '!'", [$this->likeTerm($q)]));
                $rows = $range($query, 'subscriptions.created_at')->orderByDesc('subscriptions.id')->limit($limit)
                    ->get(['subscriptions.id', 'users.email', 'subscriptions.plan_id', 'subscriptions.level_id', 'subscriptions.scope_type', 'subscriptions.track_id', 'subscriptions.status', 'subscriptions.source', 'subscriptions.starts_at', 'subscriptions.expires_at'])
                    ->map(fn ($r) => [$r->id, $r->email, $r->plan_id, $r->level_id, $r->scope_type, $r->track_id, $r->status, $r->source, $r->starts_at, $r->expires_at])->all();

                return [['id', 'email', 'plan_id', 'level_id', 'scope_type', 'track_id', 'status', 'source', 'starts_at', 'expires_at'], $rows];
            case 'contact-messages':
                $query = DB::table('contact_messages')
                    ->when($status, fn ($x) => $x->where('status', $status))
                    ->when($q, fn ($x) => $x->where(fn ($w) => $w->whereRaw("email LIKE ? ESCAPE '!'", [$this->likeTerm($q)])->orWhereRaw("subject LIKE ? ESCAPE '!'", [$this->likeTerm($q)])));
                $rows = $range($query)->orderByDesc('id')->limit($limit)
                    ->get(['id', 'name', 'email', 'subject', 'status', 'created_at'])
                    ->map(fn ($r) => [$r->id, $r->name, $r->email, $r->subject, $r->status, $r->created_at])->all();

                return [['id', 'name', 'email', 'subject', 'status', 'created_at'], $rows];
            case 'questions':
                $query = DB::table('questions')
                    ->when($status, fn ($x) => $x->where('status', $status))
                    ->when($q, fn ($x) => $x->where(fn ($w) => $w->whereRaw("body_en LIKE ? ESCAPE '!'", [$this->likeTerm($q)])->orWhereRaw("body_bn LIKE ? ESCAPE '!'", [$this->likeTerm($q)])));
                $rows = $range($query)->orderByDesc('id')->limit($limit)
                    ->get(['id', 'subject_id', 'chapter_id', 'type', 'difficulty', 'access_scope', 'status', 'body_en', 'body_bn', 'marks', 'negative_marks', 'source'])
                    ->map(fn ($r) => [$r->id, $r->subject_id, $r->chapter_id, $r->type, $r->difficulty, $r->access_scope, $r->status, $r->body_en, $r->body_bn, $r->marks, $r->negative_marks, $r->source])->all();

                return [['id', 'subject_id', 'chapter_id', 'type', 'difficulty', 'access_scope', 'status', 'body_en', 'body_bn', 'marks', 'negative_marks', 'source'], $rows];
        }

        return [[], []];
    }
}
