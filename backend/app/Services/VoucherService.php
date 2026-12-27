<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Subscription;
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
     */
    public function assertRedeemable(
        ?Voucher $voucher,
        User $user,
        ?string $expectedType = null,
        ?int $planId = null,
        ?int $planLevelId = null,
    ): Voucher {
        if ($voucher === null || ! $voucher->isCurrentlyValid()) {
            throw self::invalid();
        }

        if ($expectedType !== null && $voucher->type !== $expectedType) {
            throw self::invalid();
        }

        // Scope: a plan-scoped voucher only applies to that plan; a
        // level-scoped voucher only to plans of that level.
        if ($planId !== null && $voucher->plan_id !== null && (int) $voucher->plan_id !== $planId) {
            throw self::invalid();
        }
        if ($planId !== null && $voucher->level_id !== null
            && ($planLevelId === null || (int) $voucher->level_id !== $planLevelId)) {
            throw self::invalid();
        }

        $perUserLimit = max(1, (int) ($voucher->per_user_limit ?? 1));
        $userRedemptions = VoucherRedemption::query()
            ->where('voucher_id', $voucher->id)
            ->where('user_id', $user->id)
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
    public function recordRedemption(Voucher $voucher, User $user, ?int $orderId = null): VoucherRedemption
    {
        try {
            $redemption = VoucherRedemption::create([
                'voucher_id' => $voucher->id,
                'user_id' => $user->id,
                'order_id' => $orderId,
            ]);
        } catch (QueryException) {
            // unique(voucher_id, user_id) — already redeemed by this user.
            throw self::invalid();
        }

        $voucher->increment('redeemed_count');

        return $redemption;
    }

    /** Discount amount (BDT) a discount voucher gives on an order amount. */
    public function discountFor(Voucher $voucher, float $amount): float
    {
        $value = (float) ($voucher->discount_value ?? 0);
        $discount = match ($voucher->discount_type) {
            'percent', 'percentage' => $amount * min($value, 100) / 100,
            default => $value, // fixed
        };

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
            $durationDays = $plan !== null ? (int) $plan->duration_days : 30;
            $levelId = $voucher->level_id !== null
                ? (int) $voucher->level_id
                : ($plan?->level_id !== null ? (int) $plan->level_id : null);

            $this->recordRedemption($voucher, $user);
            $subscription = OrderService::grantSubscription(
                (int) $user->id,
                $plan?->id !== null ? (int) $plan->id : null,
                $levelId,
                $durationDays,
                'voucher',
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
