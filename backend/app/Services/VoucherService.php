<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Voucher;
use App\Models\VoucherRedemption;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Voucher lookup, validation, and redemption.
 *
 * Security properties:
 *  - Only sha256 hashes of codes are stored/queried (Voucher::hashCode
 *    normalizes case/whitespace); plaintext is returned once at creation.
 *  - Every failure — unknown code, inactive, outside window, caps reached,
 *    wrong type/scope — throws the identical constant-shape
 *    422 voucher_invalid so codes cannot be probed.
 *  - Redemption runs inside the caller's transaction with the voucher row
 *    locked (lockForUpdate), so max_redemptions cannot be raced.
 *    NOTE: voucher_redemptions has unique(voucher_id, user_id), so the DB
 *    caps each user at one redemption regardless of per_user_limit > 1.
 */
class VoucherService
{
    // X-1 non-root minting bounds. Root is exempt (root-minted 100% /
    // access / unlimited vouchers are the documented scholarship path).
    public const NON_ROOT_MAX_REDEMPTIONS = 1000;

    public const NON_ROOT_MAX_PER_USER = 10;

    public const NON_ROOT_BATCH_MAX = 50;

    public const NON_ROOT_MAX_DURATION_DAYS = 366;

    /** A non-root discount may never reach 100% of the payable amount. */
    public const NON_ROOT_MAX_FRACTION = 0.99;

    /** Deep discounts on >366d plans are root-only (W-3 horizon). */
    public const LONG_PLAN_MAX_FRACTION = 0.50;

    /** Generate a human-typable, unguessable code, e.g. PH-7K2M-9QX4-3D8R. */
    public static function generateCode(): string
    {
        // No 0/O/1/I/L confusion characters.
        $alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';
        $groups = [];
        for ($g = 0; $g < 3; $g++) {
            $group = '';
            for ($i = 0; $i < 4; $i++) {
                $group .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $groups[] = $group;
        }

        return 'PH-'.implode('-', $groups);
    }

    public static function hashCode(string $code): string
    {
        return Voucher::hashCode($code);
    }

    /** Y-2: non-root percent cap is 99 exactly, not merely below 100. */
    public const NON_ROOT_MAX_PERCENT = 99.0;

    /**
     * W-1/Y-2 economics policy for voucher create/update/batch
     * (non-root): a percent discount above 99 (99.01–100 leaves an
     * epsilon total, a free subscription in all but name) and an
     * allowed_email pointing at the actor or any staff account are
     * root-only. The editor block stops self-redemption; this stops
     * minting/raising a code targeted at oneself or a fellow admin.
     */
    public static function assertEconomicsAllowed(User $actor, ?string $discountType, mixed $discountValue, ?string $allowedEmail): void
    {
        if ($actor->role === 'root') {
            return;
        }
        if ($discountType === 'percent' && $discountValue !== null
            && (float) $discountValue > self::NON_ROOT_MAX_PERCENT) {
            throw new ApiException('forbidden', 403, 'Only root can create or raise a voucher above a 99% discount.', 'শুধু রুট ৯৯%-এর বেশি ডিসকাউন্টের ভাউচার তৈরি বা বাড়াতে পারে।');
        }
        if ($allowedEmail !== null && trim($allowedEmail) !== '') {
            $email = strtolower(trim($allowedEmail));
            if ($email === strtolower((string) $actor->email)) {
                throw new ApiException('forbidden', 403, 'Only root can restrict a voucher to your own email.', 'শুধু রুট ভাউচার আপনার নিজের ইমেইলে সীমাবদ্ধ করতে পারে।');
            }
            $target = User::query()->where('email', $email)->first();
            if ($target !== null && $target->role !== 'student') {
                throw new ApiException('forbidden', 403, 'Only root can restrict a voucher to a staff email.', 'শুধু রুট ভাউচার কর্মীর ইমেইলে সীমাবদ্ধ করতে পারে।');
            }
        }
    }


    /**
     * X-1 minting policy for voucher store/batch (non-root). Access and
     * fixed vouchers are 100%-equivalents, so they get the bounds the
     * percent rule never applied:
     *  - finite usage caps are mandatory on store (max_redemptions and
     *    per_user_limit, both bounded); batch codes are finite by
     *    construction (per-code caps + a non-root batch count cap, and
     *    count × per-code cap is bounded in total);
     *  - access vouchers only for plans of ≤366d whose effective price
     *    is sane (non-epsilon, ≥ ~1 BDT per 10 days, mirroring W-2);
     *  - fixed discounts are capped below the payable amount (≤99% of
     *    the plan's effective price when plan-scoped; unscoped fixed
     *    needs a min_order_amount it stays ≤99% of), so a fixed voucher
     *    can never zero an order the way 100% would;
     *  - discounts deeper than 50% on a >366d plan are root-only, so a
     *    voucher cannot buy past the W-3 non-root horizon either.
     * Redemption-side guards (assertGrantHorizon / OrderService) cover
     * vouchers minted before this policy or plans lengthened later.
     *
     * @param  array<string, mixed>  $e  validated economics fields
     */
    public static function assertMintAllowed(User $actor, array $e, bool $batch = false): void
    {
        self::assertEconomicsAllowed($actor,
            ($e['type'] ?? null) === 'discount' ? ($e['discount_type'] ?? null) : null,
            ($e['type'] ?? null) === 'discount' ? ($e['discount_value'] ?? null) : null,
            $e['allowed_email'] ?? null);
        if ($actor->role === 'root') {
            return;
        }

        $forbid = fn (string $en, string $bn) => throw new ApiException('forbidden', 403, $en, $bn);

        // Finite usage caps.
        $maxRedemptions = $e['max_redemptions'] ?? null;
        $perUserLimit = $e['per_user_limit'] ?? null;
        if (! $batch && ($maxRedemptions === null || $perUserLimit === null)) {
            $forbid('Non-root vouchers must set finite max_redemptions and per_user_limit caps.',
                'রুট ছাড়া ভাউচারে max_redemptions ও per_user_limit সীমা দিতেই হবে।');
        }
        $maxRedemptions = $maxRedemptions === null ? 1 : (int) $maxRedemptions;
        $perUserLimit = $perUserLimit === null ? 1 : (int) $perUserLimit;
        if ($maxRedemptions < 1 || $maxRedemptions > self::NON_ROOT_MAX_REDEMPTIONS
            || $perUserLimit < 1 || $perUserLimit > self::NON_ROOT_MAX_PER_USER) {
            $forbid('Voucher usage caps exceed the non-root limit. Only root can mint larger vouchers.',
                'ভাউচারের ব্যবহারের সীমা রুট-ছাড়া সীমার বেশি। বড় ভাউচার শুধু রুট তৈরি করতে পারে।');
        }
        if ($batch) {
            $count = (int) ($e['count'] ?? 1);
            if ($count > self::NON_ROOT_BATCH_MAX
                || $count * $maxRedemptions > self::NON_ROOT_MAX_REDEMPTIONS) {
                $forbid('Batch size exceeds the non-root limit. Only root can mint larger batches.',
                    'ব্যাচের আকার রুট-ছাড়া সীমার বেশি। বড় ব্যাচ শুধু রুট তৈরি করতে পারে।');
            }
        }

        $plan = ! empty($e['plan_id'])
            ? SubscriptionPlan::query()->find((int) $e['plan_id']) : null;
        $type = $e['type'] ?? null;

        if ($type === 'access') {
            if ($plan !== null) {
                if ((int) $plan->duration_days > self::NON_ROOT_MAX_DURATION_DAYS) {
                    $forbid('Only root can create access vouchers for plans longer than 366 days.',
                        '৩৬৬ দিনের বেশি মেয়াদের প্ল্যানের অ্যাক্সেস ভাউচার শুধু রুট তৈরি করতে পারে।');
                }
                $effective = OrderService::effectivePrice($plan);
                if (OrderService::isEpsilonPrice($effective, (float) $plan->price)
                    || $effective < (int) $plan->duration_days / 10) {
                    $forbid('Only root can create access vouchers for a free or nearly-free plan.',
                        'ফ্রি বা প্রায়-ফ্রি প্ল্যানের অ্যাক্সেস ভাউচার শুধু রুট তৈরি করতে পারে।');
                }
            }

            return;
        }

        if ($type !== 'discount') {
            return;
        }
        self::assertDiscountFractionAllowed($actor, $e, $plan);
    }

    /**
     * Y-1 update-side policy: a non-root edit that WIDENS a voucher —
     * or reactivates it — is judged on the MERGED voucher against the
     * full non-root mint bounds (assertMintAllowed), not field by
     * field. Field-judging let staff reactivate / retarget / extend a
     * root-minted unlimited, 99.99%, long-access, or floor-less fixed
     * voucher one innocent-looking field at a time.
     *
     * Widening = reactivation; raising/nulling either usage cap;
     * raising discount_value or max_discount_amount (or nulling the
     * ceiling); lowering/nulling min_order_amount; any allowed_email
     * change (clearing widens the audience, retargeting/setting picks
     * a new beneficiary — both are mint-like); opening the window
     * (starts_at earlier/nulled, expires_at later/nulled).
     *
     * Pure tightening/deactivation stays allowed even on a voucher
     * beyond non-root bounds, so staff can always mitigate a root
     * voucher (deactivate, shrink caps/window, cut the discount).
     * Step-up for every economics change is enforced by the caller.
     *
     * @param  array<string, mixed>  $merged  voucher economics after the edit
     * @param  list<string>  $changed
     */
    public static function assertUpdateAllowed(User $actor, Voucher $voucher, array $merged, array $changed): void
    {
        if ($actor->role === 'root' || $changed === []) {
            return;
        }
        if (! self::isWideningEdit($voucher, $merged, $changed)) {
            return;
        }
        // Full mint bounds on the merged voucher: finite caps
        // (≤1000 / ≤10), percent ≤99 (≤50 on >366d plans), fixed
        // fraction incl. the unscoped min-order floor, access plan
        // duration/price sanity, allowed_email self/staff block.
        self::assertMintAllowed($actor, [
            'type' => $voucher->type,
            'discount_type' => $voucher->discount_type,
            'discount_value' => $merged['discount_value'] ?? $voucher->discount_value,
            'plan_id' => $voucher->plan_id,
            'level_id' => $voucher->level_id,
            'max_redemptions' => array_key_exists('max_redemptions', $merged)
                ? $merged['max_redemptions'] : $voucher->max_redemptions,
            'per_user_limit' => $merged['per_user_limit'] ?? $voucher->per_user_limit,
            'min_order_amount' => array_key_exists('min_order_amount', $merged)
                ? $merged['min_order_amount'] : $voucher->min_order_amount,
            'max_discount_amount' => array_key_exists('max_discount_amount', $merged)
                ? $merged['max_discount_amount'] : $voucher->max_discount_amount,
            'allowed_email' => array_key_exists('allowed_email', $merged)
                ? $merged['allowed_email'] : $voucher->allowed_email,
        ]);
    }

    /**
     * @param  array<string, mixed>  $merged
     * @param  list<string>  $changed
     */
    private static function isWideningEdit(Voucher $voucher, array $merged, array $changed): bool
    {
        $has = fn (string $f): bool => in_array($f, $changed, true);

        // Reactivation re-mints whatever economics the voucher carries.
        if ($has('is_active') && ($merged['is_active'] ?? false)) {
            return true;
        }
        // Audience targeting is mint-like in every direction.
        if ($has('allowed_email')) {
            return true;
        }
        // Scope retargeting is mint-like (the update controller also
        // rejects it outright; this is defense in depth).
        if ($has('scope_type') || $has('track_id') || $has('level_ids')) {
            return true;
        }
        if ($has('max_redemptions')) {
            $new = $merged['max_redemptions'] ?? null;
            if ($new === null
                || ($voucher->max_redemptions !== null && (int) $new > (int) $voucher->max_redemptions)) {
                return true;
            }
        }
        if ($has('per_user_limit')
            && (int) ($merged['per_user_limit'] ?? 1) > (int) $voucher->per_user_limit) {
            return true;
        }
        if ($has('discount_value')
            && (float) ($merged['discount_value'] ?? 0) > (float) ($voucher->discount_value ?? 0)) {
            return true;
        }
        if ($has('min_order_amount')) {
            $new = $merged['min_order_amount'] ?? null;
            if ($new === null
                || ($voucher->min_order_amount !== null && (float) $new < (float) $voucher->min_order_amount)
                || ($voucher->min_order_amount === null && (float) $new <= 0)) {
                return true;
            }
        }
        if ($has('max_discount_amount')) {
            $new = $merged['max_discount_amount'] ?? null;
            if ($new === null
                || ($voucher->max_discount_amount !== null && (float) $new > (float) $voucher->max_discount_amount)) {
                return true;
            }
        }
        if ($has('starts_at')) {
            $new = $merged['starts_at'] ?? null;
            if ($new === null
                || ($voucher->starts_at !== null && strtotime((string) $new) < $voucher->starts_at->timestamp)) {
                return true;
            }
        }
        if ($has('expires_at')) {
            $new = $merged['expires_at'] ?? null;
            if ($new === null
                || ($voucher->expires_at !== null && strtotime((string) $new) > $voucher->expires_at->timestamp)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $e */
    private static function assertDiscountFractionAllowed(User $actor, array $e, ?SubscriptionPlan $plan): void
    {
        $forbid = fn (string $en, string $bn) => throw new ApiException('forbidden', 403, $en, $bn);
        $longPlan = $plan !== null
            && (int) $plan->duration_days > self::NON_ROOT_MAX_DURATION_DAYS;
        $fractionCap = $longPlan ? self::LONG_PLAN_MAX_FRACTION : self::NON_ROOT_MAX_FRACTION;

        if (($e['discount_type'] ?? null) === 'percent') {
            if ((float) ($e['discount_value'] ?? 0) > self::NON_ROOT_MAX_PERCENT) {
                $forbid('Only root can create a voucher above a 99% discount.',
                    '৯৯%-এর বেশি ডিসকাউন্টের ভাউচার শুধু রুট তৈরি করতে পারে।');
            }
            if ($longPlan && (float) ($e['discount_value'] ?? 0) > self::LONG_PLAN_MAX_FRACTION * 100) {
                $forbid('Only root can create a deep-discount voucher for a plan longer than 366 days.',
                    '৩৬৬ দিনের বেশি মেয়াদের প্ল্যানে বড় ছাড়ের ভাউচার শুধু রুট তৈরি করতে পারে।');
            }

            return;
        }
        if (($e['discount_type'] ?? null) !== 'fixed') {
            return;
        }
        // Effective fixed discount after the max_discount_amount ceiling.
        $fixed = (float) ($e['discount_value'] ?? 0);
        if (($e['max_discount_amount'] ?? null) !== null) {
            $fixed = min($fixed, (float) $e['max_discount_amount']);
        }
        if ($plan !== null) {
            $effective = OrderService::effectivePrice($plan);
            if ($fixed > $fractionCap * $effective) {
                $forbid('Fixed discount is too large for this plan. Only root can mint a voucher that (nearly) zeroes the price.',
                    'এই প্ল্যানের জন্য নির্দিষ্ট ছাড় বেশি বড়। মূল্য (প্রায়) শূন্য করা ভাউচার শুধু রুট তৈরি করতে পারে।');
            }

            return;
        }
        // Unscoped/level fixed: without a floor amount it could zero a
        // cheap plan, so require min_order_amount it stays under 99% of.
        $minOrder = ($e['min_order_amount'] ?? null) !== null ? (float) $e['min_order_amount'] : null;
        if ($minOrder === null || $minOrder <= 0 || $fixed > self::NON_ROOT_MAX_FRACTION * $minOrder) {
            $forbid('Unscoped fixed vouchers must set a min_order_amount larger than the discount. Only root can mint an uncapped fixed voucher.',
                'পরিধিহীন নির্দিষ্ট ভাউচারে ছাড়ের চেয়ে বড় min_order_amount দিতে হবে। সীমাহীন নির্দিষ্ট ভাউচার শুধু রুট তৈরি করতে পারে।');
        }
    }

    /**
     * Y-1 redemption provenance: horizon / deep-discount guards apply
     * when the creator OR any economics editor is (or was) non-root —
     * a root voucher retargeted/extended by staff is staff-shaped at
     * redemption time. Unknown provenance fails closed: created_by
     * null (legacy/seeded, or creator deleted — nullOnDelete) is
     * treated as non-root unless the sticky minted_by_root flag
     * proves root minted/endorsed it. The sticky non_root_touched
     * taint survives editor-account deletion (editor rows cascade).
     */
    public static function requiresNonRootHorizon(Voucher $voucher): bool
    {
        if ($voucher->non_root_touched) {
            return true;
        }
        $provenanceIds = array_filter([
            $voucher->created_by !== null ? (int) $voucher->created_by : null,
            $voucher->updated_by !== null ? (int) $voucher->updated_by : null,
        ]);
        if ($provenanceIds !== []
            && User::query()->whereIn('id', $provenanceIds)
                ->where('role', '!=', 'root')->exists()) {
            return true;
        }
        if (DB::table('voucher_editors')
            ->join('users', 'users.id', '=', 'voucher_editors.user_id')
            ->where('voucher_editors.voucher_id', $voucher->id)
            ->where('users.role', '!=', 'root')->exists()) {
            return true;
        }
        if ($voucher->minted_by_root) {
            return false;
        }
        // Proven root creator (still exists) is exempt; anything else
        // — null or dangling created_by — fails closed.
        return ! ($voucher->created_by !== null
            && User::query()->whereKey($voucher->created_by)
                ->where('role', 'root')->exists());
    }

    /** @deprecated Use requiresNonRootHorizon (creator OR editor, fail-closed). */
    public static function mintedByNonRoot(Voucher $voucher): bool
    {
        return self::requiresNonRootHorizon($voucher);
    }

    /**
     * W-3 horizon for voucher grants: a non-root-minted access or
     * zero-total voucher may never push a scope's expiry past
     * now + 366d, however many codes are stacked. Constant-shape
     * voucher_invalid, and the code is not burned (caller checks
     * before recording redemption).
     */
    public static function assertGrantHorizon(int $userId, ?int $levelId, int $durationDays, ?array $scope = null): void
    {
        // Judge against the latest expiry of any OVERLAPPING scope,
        // so stacking multi-level/track/all grants that share a level
        // cannot push that level past the horizon.
        $scope ??= \App\Support\PlanScope::fromLevelId($levelId);
        $existingExpiry = \App\Support\Entitlement::overlappingExpiry($userId, $scope);
        $base = $existingExpiry !== null && strtotime((string) $existingExpiry) > time()
            ? strtotime((string) $existingExpiry) : time();
        if ($base + $durationDays * 86400 > time() + self::NON_ROOT_MAX_DURATION_DAYS * 86400) {
            throw self::invalid();
        }
    }

    /** The one and only voucher failure shape. */
    public static function invalid(): ApiException
    {
        return new ApiException(
            'voucher_invalid',
            422,
            'This voucher code is not valid.',
            'এই ভাউচার কোডটি সঠিক নয়।',
        );
    }

    /**
     * Find and lock a voucher by plaintext code. Must be called inside a
     * DB transaction for the lock to mean anything.
     */
    public function findLockedByCode(string $code): ?Voucher
    {
        return Voucher::query()
            ->where('code_hash', self::hashCode($code))
            ->lockForUpdate()
            ->first();
    }

    /**
     * Assert a locked voucher may be redeemed by this user right now.
     * Throws the constant-shape voucher_invalid for every failure mode.
     *
     * @param  string|null  $expectedType  'access'|'discount'|null for either
     * @param  int|null  $planId  When applying to an order: voucher plan scope must match.
     * @param  int|null  $planLevelId  Level of the ordered plan (null = all levels).
     * @param  array|null  $planScope  Canonical scope of the ordered plan.
     */
    public function assertRedeemable(
        ?Voucher $voucher,
        User $user,
        ?string $expectedType = null,
        ?int $planId = null,
        ?int $planLevelId = null,
        ?float $orderAmount = null,
        ?array $planScope = null,
    ): Voucher {
        if ($voucher === null || ! $voucher->isCurrentlyValid()) {
            throw self::invalid();
        }

        if ($expectedType !== null && $voucher->type !== $expectedType) {
            throw self::invalid();
        }

        // Scope: a plan-scoped voucher only applies to that plan
        // (its stored scope is that plan's snapshot). A directly
        // scoped voucher (all/track/levels, no plan) only discounts
        // plans whose whole scope it covers — a level voucher never
        // discounts an all-levels or wider multi-level plan.
        if ($planId !== null && $voucher->plan_id !== null && (int) $voucher->plan_id !== $planId) {
            throw self::invalid();
        }
        if ($planId !== null && $voucher->plan_id === null) {
            $voucherScope = \App\Support\PlanScope::fromModel($voucher);
            $orderedScope = $planScope ?? \App\Support\PlanScope::fromLevelId($planLevelId);
            if (! \App\Support\PlanScope::coversScope($voucherScope, $orderedScope)) {
                throw self::invalid();
            }
        }

        // Creator/editor self-dealing block (S-20/W-1): whoever minted
        // OR edited a voucher cannot redeem/order with it themselves
        // (root exempt for support cases). Editing a root voucher to
        // 100%/allowed_email=self was the verify3 bypass; the editor
        // history (voucher_editors) means a later trivial edit by
        // someone else cannot launder the first editor back in.
        if ($user->role !== 'root'
            && (($voucher->created_by !== null && (int) $voucher->created_by === (int) $user->id)
                || ($voucher->updated_by !== null && (int) $voucher->updated_by === (int) $user->id)
                || DB::table('voucher_editors')
                    ->where('voucher_id', $voucher->id)->where('user_id', $user->id)->exists())) {
            throw self::invalid();
        }
        if (! empty($voucher->allowed_email)
            && strtolower((string) $voucher->allowed_email) !== strtolower((string) $user->email)) {
            throw self::invalid();
        }
        if ($orderAmount !== null && $voucher->min_order_amount !== null
            && $orderAmount < (float) $voucher->min_order_amount) {
            throw self::invalid();
        }

        $perUserLimit = max(1, (int) ($voucher->per_user_limit ?? 1));
        $userRedemptions = VoucherRedemption::query()
            ->where('voucher_id', $voucher->id)
            ->where('user_id', $user->id)
            ->whereIn('status', ['reserved', 'confirmed'])
            ->count();
        if ($userRedemptions >= $perUserLimit) {
            throw self::invalid();
        }

        return $voucher;
    }

    /**
     * Record a redemption and bump the counter. Caller holds the voucher
     * row lock inside a transaction.
     */
    public function recordRedemption(Voucher $voucher, User $user, ?int $orderId = null, string $status = 'confirmed'): VoucherRedemption
    {
        // A previously released reservation row is reused (unique pair).
        $existing = VoucherRedemption::query()
            ->where('voucher_id', $voucher->id)->where('user_id', $user->id)
            ->lockForUpdate()->first();
        if ($existing !== null) {
            if (in_array($existing->status, ['reserved', 'confirmed'], true)) {
                throw self::invalid();
            }
            $existing->forceFill([
                'order_id' => $orderId, 'status' => $status,
                'expires_at' => $status === 'reserved' ? now()->addHours(72) : null,
            ])->save();
            $voucher->increment('redeemed_count');

            return $existing->refresh();
        }
        try {
            $redemption = VoucherRedemption::create([
                'voucher_id' => $voucher->id,
                'user_id' => $user->id,
                'order_id' => $orderId,
                'status' => $status,
                'expires_at' => $status === 'reserved' ? now()->addHours(72) : null,
            ]);
        } catch (QueryException) {
            throw self::invalid();
        }

        $voucher->increment('redeemed_count');

        return $redemption;
    }

    /** Release a reserved redemption (order cancelled/expired): frees caps. */
    public static function releaseForOrder(int $orderId): void
    {
        // Reservation is held until the order is terminal (V-4): a
        // payment under review must keep its voucher claimed.
        $orderStatus = DB::table('orders')->where('id', $orderId)->value('status');
        if ($orderStatus === 'payment_submitted') {
            return;
        }
        $rows = VoucherRedemption::query()->where('order_id', $orderId)
            ->where('status', 'reserved')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $row->forceFill(['status' => 'released', 'expires_at' => null])->save();
            Voucher::query()->whereKey($row->voucher_id)
                ->where('redeemed_count', '>', 0)->decrement('redeemed_count');
        }
    }

    public static function confirmForOrder(int $orderId): void
    {
        VoucherRedemption::query()->where('order_id', $orderId)
            ->where('status', 'reserved')
            ->update(['status' => 'confirmed', 'expires_at' => null]);
    }

    /** Discount amount (BDT) a discount voucher gives on an order amount. */
    public function discountFor(Voucher $voucher, float $amount): float
    {
        $value = (float) ($voucher->discount_value ?? 0);
        $discount = match ($voucher->discount_type) {
            'percent', 'percentage' => $amount * min($value, 100) / 100,
            default => $value, // fixed
        };

        if ($voucher->max_discount_amount !== null) {
            $discount = min($discount, (float) $voucher->max_discount_amount);
        }

        return round(max(0.0, min($discount, $amount)), 2);
    }

    /**
     * Redeem an access voucher directly: grants/extends a subscription.
     * A valid discount voucher instead yields voucher_requires_order (the
     * only non-constant response, and only after full validation).
     *
     * @return array{voucher: Voucher, subscription: Subscription}
     */
    public function redeemAccess(User $user, string $code): array
    {
        return DB::transaction(function () use ($user, $code): array {
            $voucher = $this->findLockedByCode($code);
            $this->assertRedeemable($voucher, $user);

            if ($voucher->type === 'discount') {
                throw new ApiException(
                    'voucher_requires_order',
                    422,
                    'This is a discount voucher. Apply it when placing an order.',
                    'এটি একটি ডিসকাউন্ট ভাউচার। অর্ডার করার সময় এটি ব্যবহার করুন।',
                );
            }

            if ($voucher->type !== 'access') {
                throw self::invalid();
            }

            $plan = $voucher->plan_id !== null ? $voucher->plan()->first() : null;
            if ($voucher->plan_id !== null && ($plan === null || ! $plan->is_active)) {
                throw self::invalid();
            }
            // The voucher's stored scope is the snapshot granted
            // (plan scope at mint, or the explicit direct scope
            // clamped to the plan). Legacy rows without scope_type
            // derive from level_id, intersected with the plan scope
            // exactly as before. A scope disjoint from its plan
            // (minted mismatched) can never redeem.
            $scope = \App\Support\PlanScope::fromModel($voucher);
            if ($plan !== null) {
                $planScope = \App\Support\PlanScope::fromModel($plan);
                if ($voucher->scope_type === null) {
                    $scope = \App\Support\PlanScope::intersect($scope, $planScope)
                        ?? throw self::invalid();
                } elseif (\App\Support\PlanScope::intersect($scope, $planScope) === null) {
                    throw self::invalid();
                }
            }
            $durationDays = $plan !== null ? (int) $plan->duration_days : 30;
            $levelId = $scope['level_id'];

            // X-1 redemption-side horizon: covers access vouchers
            // minted before the minting caps (or for a plan lengthened
            // since) and stacking many codes on one account.
            if (self::requiresNonRootHorizon($voucher)) {
                if ($durationDays > self::NON_ROOT_MAX_DURATION_DAYS) {
                    throw self::invalid();
                }
                self::assertGrantHorizon((int) $user->id, $levelId, $durationDays, $scope);
            }

            $this->recordRedemption($voucher, $user);
            $subscription = OrderService::grantSubscription(
                (int) $user->id,
                $plan?->id !== null ? (int) $plan->id : null,
                $levelId,
                $durationDays,
                'voucher',
                $scope,
            );

            OrderService::notify(
                (int) $user->id,
                'voucher_redeemed',
                'Subscription activated',
                'সাবস্ক্রিপশন চালু হয়েছে',
                'Your voucher was redeemed and your subscription is now active.',
                ['voucher_id' => $voucher->id, 'subscription_id' => $subscription->id],
            );

            return ['voucher' => $voucher->refresh(), 'subscription' => $subscription];
        });
    }
}
