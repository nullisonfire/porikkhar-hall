<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Notification;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

/**
 * Orders, manual payments (bKash/Nagad/bank with admin review), and
 * subscription granting.
 *
 * Money rules:
 *  - The server is the only price authority; any client-sent amount on
 *    order creation is ignored.
 *  - A payment must equal the order total exactly (to the paisa).
 *  - (method, transaction_id) is globally unique — one provider
 *    transaction can only ever be claimed once.
 *  - Admins cannot approve/reject their own payments.
 *  - Approval grants/extends the subscription in the same transaction.
 */
class OrderService
{
    public function __construct(private readonly VoucherService $vouchers) {}

    /**
     * Create an order for a plan, optionally applying a discount voucher
     * transactionally. A zero-total order (e.g. 100% voucher, free plan)
     * is approved immediately and grants the subscription.
     */
    public function createOrder(User $user, int $planId, ?string $voucherCode = null, ?string $idempotencyKey = null): Order
    {
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $existing = Order::query()->where('user_id', $user->id)
                ->where('idempotency_key', $idempotencyKey)->first();
            if ($existing !== null) {
                return $existing;
            }
        }

        return DB::transaction(function () use ($user, $planId, $voucherCode, $idempotencyKey): Order {
            $pending = Order::query()->where('user_id', $user->id)
                ->whereIn('status', ['pending', 'payment_submitted'])->count();
            if ($pending >= 10) {
                throw new ApiException('too_many_pending_orders', 422, 'Too many pending orders. Complete or cancel one first.', 'অনেকগুলো অসমাপ্ত অর্ডার আছে। আগে একটি সম্পন্ন বা বাতিল করুন।');
            }
            /** @var SubscriptionPlan|null $plan */
            $plan = SubscriptionPlan::query()->lockForUpdate()->find($planId);
            if ($plan === null || ! $plan->is_active) {
                throw new ApiException(
                    'plan_unavailable',
                    422,
                    'This plan is not available.',
                    'এই প্ল্যানটি এখন পাওয়া যাচ্ছে না।',
                );
            }

            $amount = self::effectivePrice($plan);
            // Creator/editor self-dealing block (V-2/W-2, mirrors
            // vouchers S-20/W-1; root exempt):
            //  - creator cannot order own free/epsilon/promo plan;
            //  - whoever changed the plan's economics (price/promo/
            //    duration/level) cannot order it at all — lowering a
            //    root plan to 0.01 (or any self-set price) and buying
            //    it was the verify3 bypass.
            // A plain full-price plan may be bought by its creator.
            if ($user->role !== 'root'
                && (($plan->created_by !== null && (int) $plan->created_by === (int) $user->id
                        && (self::isEpsilonPrice($amount, (float) $plan->price) || $plan->promo_price !== null))
                    || DB::table('plan_economics_editors')
                        ->where('plan_id', $plan->id)->where('user_id', $user->id)->exists())) {
                throw new ApiException('plan_creator_self_order_forbidden', 422, 'You cannot order a free or promotional plan you created or repriced.', 'নিজের তৈরি বা মূল্য বদলানো ফ্রি/প্রমো প্ল্যান নিজে নেওয়া যাবে না।');
            }
            $discount = 0.0;
            $voucher = null;
            $planScope = \App\Support\PlanScope::fromModel($plan);

            if ($voucherCode !== null && trim($voucherCode) !== '') {
                $voucher = $this->vouchers->findLockedByCode($voucherCode);
                $this->vouchers->assertRedeemable(
                    $voucher,
                    $user,
                    expectedType: 'discount',
                    planId: (int) $plan->id,
                    planLevelId: $plan->level_id !== null ? (int) $plan->level_id : null,
                    orderAmount: $amount,
                    planScope: $planScope,
                );
                $discount = $this->vouchers->discountFor($voucher, $amount);
            }

            $total = round(max(0.0, $amount - $discount), 2);

            // X-1/Y-1 redemption-side bounds for vouchers with
            // non-root provenance (creator OR any economics editor,
            // unknown provenance fail-closed; covers pre-policy
            // vouchers and unscoped codes applied to a long plan):
            // no deep discount past the 366d horizon, and a zero- or
            // epsilon-total grant may not push expiry past it.
            if ($voucher !== null && VoucherService::requiresNonRootHorizon($voucher)) {
                if ((int) $plan->duration_days > VoucherService::NON_ROOT_MAX_DURATION_DAYS
                    && $amount > 0 && $discount > VoucherService::LONG_PLAN_MAX_FRACTION * $amount) {
                    throw VoucherService::invalid();
                }
                if (self::isEpsilonTotal($total, (float) $plan->price)) {
                    VoucherService::assertGrantHorizon(
                        (int) $user->id,
                        $plan->level_id !== null ? (int) $plan->level_id : null,
                        (int) $plan->duration_days,
                        $planScope,
                    );
                }
            }

            $order = null;
            for ($attempt = 0; $attempt < 5 && $order === null; $attempt++) {
                try {
                    $order = Order::create([
                        'user_id' => $user->id,
                        'plan_id' => $plan->id,
                        'public_code' => self::generatePublicCode(),
                        'amount' => $amount,
                        'discount_amount' => $discount,
                        'total_amount' => $total,
                        'status' => $total <= 0.0 ? 'approved' : 'pending',
                        'voucher_id' => $voucher?->id,
                        'plan_snapshot' => [
                            'plan_id' => (int) $plan->id,
                            'name_en' => $plan->name_en, 'name_bn' => $plan->name_bn,
                            'price' => $amount,
                            'list_price' => round((float) $plan->price, 2),
                            'duration_days' => (int) $plan->duration_days,
                            'level_id' => $plan->level_id !== null ? (int) $plan->level_id : null,
                            // Scope snapshot: later plan edits must
                            // not change what this order grants.
                            ...\App\Support\PlanScope::snapshot($planScope),
                        ],
                        'expires_at' => $total <= 0.0 ? null : now()->addHours(72),
                        'idempotency_key' => $idempotencyKey ?: null,
                    ]);
                } catch (QueryException $e) {
                    if ($attempt === 4) {
                        throw $e;
                    }
                    // public_code collision — regenerate.
                }
            }

            if ($voucher !== null) {
                // Reserved while payment is pending; released on
                // cancel/expiry so an abandoned order cannot burn it (S-15).
                $this->vouchers->recordRedemption(
                    $voucher, $user, (int) $order->id,
                    $total <= 0.0 ? 'confirmed' : 'reserved',
                );
            }

            // Zero/epsilon-total claim ledger (S-01/V-1, X-1, Y-2):
            // one effectively-free grant per user per plan, ever —
            // whether the plan itself is free/epsilon-priced or a
            // voucher (100%, fixed = price, 99% leaving <10 BDT,
            // promo+fixed combo leaving <1% of list) made the total
            // epsilon. Claimed at order creation like a zero total,
            // so repeat epsilon orders cannot stack cheap renewals;
            // the throw rolls back order + redemption, no code burns.
            // A merely-pending epsilon claim is released if the order
            // is cancelled/expires unpaid (releaseEpsilonClaim), and
            // re-checked at payment approval for pre-policy orders.
            if (self::isEpsilonTotal($total, (float) $plan->price)) {
                self::claimFreeGrantLedger(
                    (int) $user->id, (int) $plan->id, (int) $order->id, $amount);
            }

            if ($total <= 0.0) {
                self::grantSubscription(
                    (int) $user->id,
                    (int) $plan->id,
                    $plan->level_id !== null ? (int) $plan->level_id : null,
                    (int) $plan->duration_days,
                    $voucher !== null ? 'voucher' : 'free',
                    $planScope,
                );
                self::notify(
                    (int) $user->id,
                    'subscription_activated',
                    'Subscription activated',
                    'সাবস্ক্রিপশন চালু হয়েছে',
                    'Your subscription is now active.',
                    ['order_id' => $order->id, 'public_code' => $order->public_code],
                );
            }

            return $order->refresh();
        });
    }

    /**
     * W-2 epsilon price: effectively free. Below 10 BDT absolute, or
     * below 1% of list price (e.g. 40 BDT promo on a 5000 plan), a plan
     * is treated like a free plan — root-only to create/activate/reach.
     */
    public static function isEpsilonPrice(float $effective, float $listPrice): bool
    {
        return $effective < 10.0
            || ($listPrice > 0 && $effective < $listPrice * 0.01);
    }

    /**
     * Y-2 epsilon total: an order total below 10 BDT, or below 1% of
     * the plan's list price, is effectively free and claims the
     * zero-total ledger exactly like a 0 total. Boundaries are
     * strict: exactly 10 BDT on a ≤1000 list, or exactly 1% of list,
     * is a normal paid total.
     */
    public static function isEpsilonTotal(float $total, float $listPrice): bool
    {
        return self::isEpsilonPrice($total, $listPrice);
    }

    /**
     * Claim the free_plan_grants ledger (unique user+plan) for a
     * zero/epsilon-total order. Idempotent for the claiming order
     * itself (creation claims, approval re-checks); any other order
     * for the same user+plan is refused.
     */
    public static function claimFreeGrantLedger(int $userId, int $planId, int $orderId, float $amount): void
    {
        try {
            DB::table('free_plan_grants')->insert([
                'user_id' => $userId, 'plan_id' => $planId,
                'order_id' => $orderId,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        } catch (QueryException) {
            $existing = DB::table('free_plan_grants')
                ->where('user_id', $userId)->where('plan_id', $planId)
                ->lockForUpdate()->first();
            if ($existing !== null && (int) $existing->order_id === $orderId) {
                return;
            }
            // A claim held by a dead unpaid order (cancelled, or
            // pending/rejected past its payment window — it can
            // never be paid or approved) does not burn the grant,
            // cron or not: transfer the claim to this order.
            if ($existing !== null) {
                $holder = DB::table('orders')->where('id', $existing->order_id)
                    ->lockForUpdate()->first();
                $dead = $holder === null
                    || $holder->status === 'cancelled'
                    || (in_array($holder->status, ['pending', 'rejected'], true)
                        && $holder->expires_at !== null
                        && strtotime((string) $holder->expires_at) < time());
                if ($dead) {
                    DB::table('free_plan_grants')->where('id', $existing->id)->delete();
                    DB::table('free_plan_grants')->insert([
                        'user_id' => $userId, 'plan_id' => $planId,
                        'order_id' => $orderId,
                        'created_at' => now(), 'updated_at' => now(),
                    ]);

                    return;
                }
            }
            throw $amount <= 0.0
                ? new ApiException('free_plan_already_claimed', 422, 'This free plan was already claimed.', 'এই ফ্রি প্ল্যানটি ইতিমধ্যে নেওয়া হয়েছে।')
                : new ApiException('zero_total_already_claimed', 422, 'A free (zero-total) grant for this plan was already claimed.', 'এই প্ল্যানের ফ্রি (শূন্য-মোট) সুবিধা ইতিমধ্যে নেওয়া হয়েছে।');
        }
    }

    /**
     * Release a pending epsilon order's ledger claim when the order
     * dies unpaid (cancel/prune), so an abandoned checkout does not
     * burn the user's one effectively-free grant. Approved (granted)
     * orders keep their claim forever — callers only invoke this for
     * pending/rejected orders, and the status guard re-checks.
     */
    public static function releaseEpsilonClaim(int $orderId): void
    {
        $status = DB::table('orders')->where('id', $orderId)->value('status');
        if (in_array($status, ['pending', 'rejected', 'cancelled'], true)) {
            DB::table('free_plan_grants')->where('order_id', $orderId)->delete();
        }
    }

    /** Effective (payable) plan price: promo wins when set and lower. */
    public static function effectivePrice(SubscriptionPlan $plan): float
    {
        $amount = round((float) $plan->price, 2);
        if ($plan->promo_price !== null && (float) $plan->promo_price >= 0
            && (float) $plan->promo_price < $amount) {
            $amount = round((float) $plan->promo_price, 2);
        }

        return $amount;
    }

    /** Expired unpaid orders accept no payment (V-4), cron or not. */
    private static function assertOrderNotExpired(Order $order): void
    {
        // pending/rejected: expired, prune cancels + releases voucher.
        // payment_submitted: no further payments, but the in-time one
        // under review may still be approved (reservation held, V-4).
        if ($order->expires_at !== null && now()->greaterThan($order->expires_at)
            && in_array($order->status, ['pending', 'rejected', 'payment_submitted'], true)) {
            throw new ApiException('order_expired', 422, 'This order has expired. Please place a new order.', 'এই অর্ডারের মেয়াদ শেষ হয়েছে। অনুগ্রহ করে নতুন অর্ডার করুন।');
        }
    }

    /** Unguessable public order reference (96 bits of entropy). */
    public static function generatePublicCode(): string
    {
        return 'PH-'.strtoupper(bin2hex(random_bytes(12)));
    }

    /** Cancel own unpaid order; releases any voucher reservation. */
    public function cancelOrder(User $user, Order $order): Order
    {
        return DB::transaction(function () use ($order): Order {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($locked->status, ['pending', 'rejected'], true)) {
                throw new ApiException('order_not_cancellable', 422, 'This order cannot be cancelled.', 'এই অর্ডার বাতিল করা যাবে না।');
            }
            $locked->forceFill(['status' => 'cancelled', 'cancelled_at' => now()])->save();
            VoucherService::releaseForOrder((int) $locked->id);
            self::releaseEpsilonClaim((int) $locked->id);

            return $locked->refresh();
        });
    }

    /** Canonical transaction id: uppercase alphanumerics only (S-14). */
    public static function normalizeTransactionId(string $transactionId): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $transactionId));
    }

    /**
     * Canonical BD mobile for sender binding (S-14): digits only,
     * +8801…/8801… folded to 01…, so formatting cannot evade (or
     * falsely trip) the comparison. Returns '' when unusable.
     */
    public static function normalizePhone(?string $phone): string
    {
        $digits = (string) preg_replace('/\D/', '', (string) $phone);
        if (str_starts_with($digits, '880') && strlen($digits) === 13) {
            $digits = '0'.substr($digits, 3);
        }

        return strlen($digits) >= 10 ? $digits : '';
    }

    /**
     * Soft sender binding (S-14): when the account has a phone and the
     * payment claims a sender number, a mismatch flags the payment for
     * admin review (step-up to approve) instead of hard-rejecting —
     * family members legitimately pay from another number. Missing
     * sender/phone cannot be judged and is not flagged.
     *
     * @return array{0: bool, 1: string|null} [mismatch, reason]
     */
    public static function senderFlag(User $user, ?string $senderNumber): array
    {
        $account = self::normalizePhone($user->phone ?? null);
        $sender = self::normalizePhone($senderNumber);
        if ($account === '' || $sender === '') {
            return [false, null];
        }
        // Compare full number, tolerating a dropped leading 0.
        if ($account === $sender || substr($account, -10) === substr($sender, -10)) {
            return [false, null];
        }

        return [true, 'sender_number_mismatch'];
    }

    /**
     * Record a manual payment claim against an order.
     *
     * @throws ApiException duplicate_transaction|payment_amount_mismatch|order_not_payable
     */
    /** @param array<string, mixed> $extra receipt/sender fields */
    public function submitPayment(User $user, Order $order, string $method, string $transactionId, float $amount, array $extra = []): Payment
    {
        $method = strtolower(trim($method));
        $transactionId = trim($transactionId);
        $normalized = self::normalizeTransactionId($transactionId);
        if ($normalized === '') {
            throw new ApiException('invalid_transaction_id', 422, 'Transaction ID is invalid.', 'ট্রান্সাকশন আইডি সঠিক নয়।');
        }

        return DB::transaction(function () use ($user, $order, $method, $transactionId, $normalized, $amount, $extra): Payment {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

            self::assertOrderNotExpired($locked);
            if (! in_array($locked->status, ['pending', 'payment_submitted', 'rejected'], true)) {
                throw new ApiException(
                    'order_not_payable',
                    422,
                    'This order cannot accept a payment.',
                    'এই অর্ডারে পেমেন্ট করা যাবে না।',
                );
            }

            if ((int) round($amount * 100) !== (int) round((float) $locked->total_amount * 100)) {
                throw new ApiException(
                    'payment_amount_mismatch',
                    422,
                    'The payment amount must equal the order total.',
                    'পেমেন্টের পরিমাণ অর্ডারের মোটের সমান হতে হবে।',
                    ['expected_amount' => (float) $locked->total_amount],
                );
            }

            $submittedCount = Payment::query()->where('order_id', $locked->id)
                ->where('status', 'submitted')->count();
            if ($submittedCount >= 3) {
                throw new ApiException('too_many_pending_payments', 422, 'Too many payments awaiting review for this order.', 'এই অর্ডারের জন্য অনেকগুলো পেমেন্ট যাচাইয়ের অপেক্ষায় আছে।');
            }

            // Soft TxID sender binding (S-14): flag, never hard-reject.
            [$senderMismatch, $senderFlagReason] = self::senderFlag(
                $user, isset($extra['sender_number']) ? (string) $extra['sender_number'] : null);

            try {
                $payment = Payment::create(array_merge([
                    'order_id' => $locked->id,
                    'user_id' => $user->id,
                    'method' => $method,
                    'transaction_id' => $transactionId,
                    'normalized_transaction_id' => $normalized,
                    'amount' => round($amount, 2),
                    'status' => 'submitted',
                    'sender_mismatch' => $senderMismatch,
                    'sender_flag_reason' => $senderFlagReason,
                ], array_intersect_key($extra, array_flip(['attachment_id', 'sender_name', 'sender_number', 'bank_name']))));
            } catch (QueryException) {
                throw self::duplicateTransaction();
            }
            if ($senderMismatch) {
                \App\Support\SecurityRecorder::event(request(), 'payment_sender_mismatch', 'warning',
                    (int) $user->id, ['payment_id' => $payment->id, 'order_id' => $locked->id,
                        'method' => $method, 'reason' => $senderFlagReason]);
            }

            // Canonical claim: variants of the same TxID collide; a
            // rejected claim is released and may be claimed again (S-14).
            $claim = DB::table('payment_claims')
                ->where('normalized_transaction_id', $normalized)
                ->lockForUpdate()->first();
            if ($claim !== null && $claim->status === 'active') {
                throw self::duplicateTransaction();
            }
            if ($claim !== null) {
                DB::table('payment_claims')->where('id', $claim->id)->update([
                    'payment_id' => $payment->id, 'status' => 'active', 'updated_at' => now(),
                ]);
            } else {
                try {
                    DB::table('payment_claims')->insert([
                        'normalized_transaction_id' => $normalized,
                        'payment_id' => $payment->id, 'status' => 'active',
                        'created_at' => now(), 'updated_at' => now(),
                    ]);
                } catch (QueryException) {
                    throw self::duplicateTransaction();
                }
            }

            $locked->forceFill(['status' => 'payment_submitted'])->save();

            return $payment;
        });
    }

    /**
     * Approve a submitted payment: payment + order approved and the
     * subscription granted/extended, atomically. Idempotent when the
     * payment is already approved.
     *
     * @return array{payment: Payment, order: Order, subscription: Subscription|null}
     */
    public function approvePayment(User $admin, Payment $payment): array
    {
        return DB::transaction(function () use ($admin, $payment): array {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($lockedPayment->order_id);

            // Self-review is forbidden for non-root admins. Root may
            // review their own payment only via the controller step-up
            // password confirmation + audit flag (single-operator owner).
            if (! $admin->isRoot()
                && ((int) $lockedPayment->user_id === (int) $admin->id
                || (int) $order->user_id === (int) $admin->id)) {
                throw new ApiException(
                    'self_approval_forbidden',
                    403,
                    'You cannot review your own payment.',
                    'নিজের পেমেন্ট নিজে অনুমোদন করা যাবে না।',
                );
            }

            if ($lockedPayment->status === 'approved') {
                return ['payment' => $lockedPayment, 'order' => $order, 'subscription' => null];
            }
            if ($lockedPayment->status !== 'submitted') {
                throw new ApiException(
                    'payment_already_reviewed',
                    422,
                    'This payment has already been reviewed.',
                    'এই পেমেন্টটি ইতিমধ্যে পর্যালোচনা করা হয়েছে।',
                );
            }
            // Order must still be claimable: a second submitted payment on
            // an already-approved order can never grant again (S-13).
            if (! in_array($order->status, ['pending', 'payment_submitted', 'rejected'], true)) {
                throw new ApiException(
                    'payment_already_reviewed',
                    422,
                    'This order was already settled by another payment.',
                    'এই অর্ডারটি অন্য পেমেন্টে ইতিমধ্যে সম্পন্ন হয়েছে।',
                );
            }

            // Expired orders never grant, prune cron or not (V-4). A
            // payment submitted in time may still be approved after the
            // order window: the reservation is held while payment is
            // under review, so only reject when no in-time payment exists.
            if ($order->expires_at !== null && now()->greaterThan($order->expires_at)
                && $lockedPayment->created_at !== null
                && $lockedPayment->created_at->greaterThan($order->expires_at)) {
                throw new ApiException('order_expired', 422, 'This order has expired. Please place a new order.', 'এই অর্ডারের মেয়াদ শেষ হয়েছে। অনুগ্রহ করে নতুন অর্ডার করুন।');
            }
            // The voucher reservation must still be held (V-4): if it was
            // released, approving would let the same voucher be reused.
            if ($order->voucher_id !== null) {
                $redemption = DB::table('voucher_redemptions')
                    ->where('order_id', $order->id)->lockForUpdate()->first();
                if ($redemption === null || ! in_array($redemption->status, ['reserved', 'confirmed'], true)) {
                    throw new ApiException('voucher_reservation_lost', 422, 'The voucher reservation for this order is no longer valid. Please place a new order.', 'এই অর্ডারের ভাউচার সংরক্ষণ আর বৈধ নয়। অনুগ্রহ করে নতুন অর্ডার করুন।');
                }
            }

            /** @var SubscriptionPlan $plan */
            $plan = SubscriptionPlan::query()->findOrFail($order->plan_id);
            $snapshot = is_array($order->plan_snapshot) ? $order->plan_snapshot : [];
            $durationDays = (int) ($snapshot['duration_days'] ?? $plan->duration_days);
            $levelId = array_key_exists('level_id', $snapshot)
                ? $snapshot['level_id']
                : ($plan->level_id !== null ? (int) $plan->level_id : null);
            $scope = \App\Support\PlanScope::fromSnapshot($snapshot, $plan);

            // Y-2: an epsilon-total order claims the zero-total
            // ledger at grant time too (covers orders created before
            // the claim-at-creation policy, and a claim released by
            // a since-cancelled sibling). A conflicting claim rolls
            // the whole approval back; the payment stays submitted.
            $listPrice = (float) ($snapshot['list_price'] ?? $plan->price);
            if (self::isEpsilonTotal((float) $order->total_amount, $listPrice)) {
                self::claimFreeGrantLedger(
                    (int) $order->user_id, (int) $plan->id, (int) $order->id,
                    (float) $order->amount);
                // Horizon re-check at grant time for non-root-
                // provenance vouchers (expiry may have moved since
                // the order was placed).
                if ($order->voucher_id !== null) {
                    $voucher = \App\Models\Voucher::query()->find((int) $order->voucher_id);
                    if ($voucher !== null && VoucherService::requiresNonRootHorizon($voucher)) {
                        VoucherService::assertGrantHorizon(
                            (int) $order->user_id,
                            $levelId !== null ? (int) $levelId : null,
                            $durationDays,
                            $scope);
                    }
                }
            }

            $lockedPayment->forceFill([
                'status' => 'approved',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            $order->forceFill(['status' => 'approved'])->save();

            VoucherService::confirmForOrder((int) $order->id);
            $subscription = self::grantSubscription(
                (int) $order->user_id,
                (int) $plan->id,
                $levelId !== null ? (int) $levelId : null,
                $durationDays,
                'payment',
                $scope,
            );

            self::notify(
                (int) $order->user_id,
                'payment_approved',
                'Payment approved',
                'পেমেন্ট অনুমোদিত হয়েছে',
                'Your payment was approved and your subscription is now active.',
                [
                    'order_id' => $order->id,
                    'public_code' => $order->public_code,
                    'payment_id' => $lockedPayment->id,
                    'subscription_id' => $subscription->id,
                ],
            );

            return ['payment' => $lockedPayment, 'order' => $order, 'subscription' => $subscription];
        });
    }

    /**
     * Reject a submitted payment. The order returns to a payable state
     * ('rejected'; the student may submit a new payment on it).
     *
     * @return array{payment: Payment, order: Order}
     */
    public function rejectPayment(User $admin, Payment $payment, ?string $reason = null): array
    {
        return DB::transaction(function () use ($admin, $payment, $reason): array {
            /** @var Payment $lockedPayment */
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->id);
            /** @var Order $order */
            $order = Order::query()->lockForUpdate()->findOrFail($lockedPayment->order_id);

            // Self-review is forbidden for non-root admins. Root may
            // review their own payment only via the controller step-up
            // password confirmation + audit flag (single-operator owner).
            if (! $admin->isRoot()
                && ((int) $lockedPayment->user_id === (int) $admin->id
                || (int) $order->user_id === (int) $admin->id)) {
                throw new ApiException(
                    'self_approval_forbidden',
                    403,
                    'You cannot review your own payment.',
                    'নিজের পেমেন্ট নিজে অনুমোদন করা যাবে না।',
                );
            }

            if ($lockedPayment->status === 'rejected') {
                return ['payment' => $lockedPayment, 'order' => $order];
            }
            if ($lockedPayment->status !== 'submitted') {
                throw new ApiException(
                    'payment_already_reviewed',
                    422,
                    'This payment has already been reviewed.',
                    'এই পেমেন্টটি ইতিমধ্যে পর্যালোচনা করা হয়েছে।',
                );
            }

            $lockedPayment->forceFill([
                'status' => 'rejected',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
                'admin_note' => $reason,
            ])->save();
            DB::table('payment_claims')->where('payment_id', $lockedPayment->id)
                ->update(['status' => 'released', 'updated_at' => now()]);

            // Only move the order if no other submitted payment is pending.
            $otherSubmitted = Payment::query()
                ->where('order_id', $order->id)
                ->where('status', 'submitted')
                ->exists();
            if ($order->status !== 'approved') {
                $order->forceFill(['status' => $otherSubmitted ? 'payment_submitted' : 'rejected'])->save();
            }

            self::notify(
                (int) $order->user_id,
                'payment_rejected',
                'Payment not verified',
                'পেমেন্ট যাচাই করা যায়নি',
                $reason !== null && trim($reason) !== ''
                    ? trim($reason)
                    : 'We could not verify your payment. Please check the transaction ID and try again.',
                ['order_id' => $order->id, 'public_code' => $order->public_code, 'payment_id' => $lockedPayment->id],
            );

            return ['payment' => $lockedPayment, 'order' => $order];
        });
    }

    /**
     * Grant a subscription, extending an existing active one with the
     * same plan_id + scope signature instead of stacking overlapping
     * rows. A different plan or a different scope (even overlapping)
     * gets its own row; entitlement is the union. The scope is
     * snapshotted onto the subscription (columns + pivot), so later
     * plan edits never change bought access; a track scope stays
     * track-dynamic. Must run inside a transaction.
     *
     * @param  array{scope_type: string, track_id: ?int, level_ids: list<int>, level_id: ?int}|null  $scope
     *         null derives from legacy $levelId (null = all levels).
     */
    public static function grantSubscription(
        int $userId,
        ?int $planId,
        ?int $levelId,
        int $durationDays,
        string $source,
        ?array $scope = null,
    ): Subscription {
        $durationDays = max(1, min($durationDays, 3650));
        $scope ??= \App\Support\PlanScope::fromLevelId($levelId);
        User::query()->lockForUpdate()->find($userId);
        $horizon = now()->addYears(5);

        $candidates = Subscription::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->when($planId === null,
                fn ($q) => $q->whereNull('plan_id'),
                fn ($q) => $q->where('plan_id', $planId))
            ->orderByDesc('expires_at')
            ->lockForUpdate()
            ->get();
        $signature = \App\Support\PlanScope::signature($scope);
        $existing = $candidates->first(fn (Subscription $sub): bool =>
            \App\Support\PlanScope::signature(\App\Support\PlanScope::fromModel($sub)) === $signature);

        if ($existing !== null) {
            $base = $existing->expires_at->greaterThan(now()) ? $existing->expires_at : now();
            $newExpiry = $base->copy()->addDays($durationDays);
            if ($newExpiry->greaterThan($horizon)) {
                $newExpiry = $horizon;
            }
            $existing->forceFill(array_merge(
                \App\Support\PlanScope::columns($scope), [
                    'plan_id' => $planId ?? $existing->plan_id,
                    'expires_at' => $newExpiry,
                    'source' => $source,
                ]))->save();
            \App\Support\PlanScope::syncPivot($existing, $scope);

            return $existing->refresh();
        }

        $subscription = Subscription::create(array_merge(
            \App\Support\PlanScope::columns($scope), [
                'user_id' => $userId,
                'plan_id' => $planId,
                'status' => 'active',
                'starts_at' => now(),
                'expires_at' => now()->addDays($durationDays)->min($horizon),
                'source' => $source,
            ]));
        \App\Support\PlanScope::syncPivot($subscription, $scope);

        return $subscription->refresh();
    }

    /** @param array<string, mixed> $data */
    public static function notify(
        int $userId,
        string $type,
        string $titleEn,
        ?string $titleBn,
        ?string $body,
        array $data = [],
    ): void {
        Notification::create([
            'user_id' => $userId,
            'type' => $type,
            'title_en' => $titleEn,
            'title_bn' => $titleBn,
            'body' => $body,
            'data' => $data,
        ]);
    }

    private static function duplicateTransaction(): ApiException
    {
        return new ApiException(
            'duplicate_transaction',
            422,
            'This transaction ID has already been used.',
            'এই ট্রান্সাকশন আইডি ইতিমধ্যে ব্যবহার করা হয়েছে।',
        );
    }
}
