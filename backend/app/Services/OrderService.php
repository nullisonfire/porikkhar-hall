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
    public function createOrder(User $user, int $planId, ?string $voucherCode = null): Order
    {
        return DB::transaction(function () use ($user, $planId, $voucherCode): Order {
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

            $amount = round((float) $plan->price, 2);
            $discount = 0.0;
            $voucher = null;

            if ($voucherCode !== null && trim($voucherCode) !== '') {
                $voucher = $this->vouchers->findLockedByCode($voucherCode);
                $this->vouchers->assertRedeemable(
                    $voucher,
                    $user,
                    expectedType: 'discount',
                    planId: (int) $plan->id,
                    planLevelId: $plan->level_id !== null ? (int) $plan->level_id : null,
                );
                $discount = $this->vouchers->discountFor($voucher, $amount);
            }

            $total = round(max(0.0, $amount - $discount), 2);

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
                    ]);
                } catch (QueryException $e) {
                    if ($attempt === 4) {
                        throw $e;
                    }
                    // public_code collision — regenerate.
                }
            }

            if ($voucher !== null) {
                $this->vouchers->recordRedemption($voucher, $user, (int) $order->id);
            }

            if ($total <= 0.0) {
                self::grantSubscription(
                    (int) $user->id,
                    (int) $plan->id,
                    $plan->level_id !== null ? (int) $plan->level_id : null,
                    (int) $plan->duration_days,
                    $voucher !== null ? 'voucher' : 'free',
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

    /** Unguessable public order reference (96 bits of entropy). */
    public static function generatePublicCode(): string
    {
        return 'PH-'.strtoupper(bin2hex(random_bytes(6)));
    }

    /**
     * Record a manual payment claim against an order.
     *
     * @throws ApiException duplicate_transaction|payment_amount_mismatch|order_not_payable
     */
    public function submitPayment(User $user, Order $order, string $method, string $transactionId, float $amount): Payment
    {
        $method = strtolower(trim($method));
        $transactionId = trim($transactionId);

        return DB::transaction(function () use ($user, $order, $method, $transactionId, $amount): Payment {
            /** @var Order $locked */
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);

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

            $duplicate = Payment::query()
                ->where('method', $method)
                ->where('transaction_id', $transactionId)
                ->exists();
            if ($duplicate) {
                throw self::duplicateTransaction();
            }

            try {
                $payment = Payment::create([
                    'order_id' => $locked->id,
                    'user_id' => $user->id,
                    'method' => $method,
                    'transaction_id' => $transactionId,
                    'amount' => round($amount, 2),
                    'status' => 'submitted',
                ]);
            } catch (QueryException) {
                // unique(method, transaction_id) raced past the check above.
                throw self::duplicateTransaction();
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

            if ((int) $lockedPayment->user_id === (int) $admin->id
                || (int) $order->user_id === (int) $admin->id) {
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

            /** @var SubscriptionPlan $plan */
            $plan = SubscriptionPlan::query()->findOrFail($order->plan_id);

            $lockedPayment->forceFill([
                'status' => 'approved',
                'reviewed_by' => $admin->id,
                'reviewed_at' => now(),
            ])->save();

            $order->forceFill(['status' => 'approved'])->save();

            $subscription = self::grantSubscription(
                (int) $order->user_id,
                (int) $plan->id,
                $plan->level_id !== null ? (int) $plan->level_id : null,
                (int) $plan->duration_days,
                'payment',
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

            if ((int) $lockedPayment->user_id === (int) $admin->id
                || (int) $order->user_id === (int) $admin->id) {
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
            ])->save();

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
     * Grant a subscription, extending an existing active one for the same
     * level scope (exact level_id match, null = all levels) instead of
     * stacking overlapping rows. Must run inside a transaction.
     */
    public static function grantSubscription(
        int $userId,
        ?int $planId,
        ?int $levelId,
        int $durationDays,
        string $source,
    ): Subscription {
        $durationDays = max(1, $durationDays);

        $existing = Subscription::query()
            ->where('user_id', $userId)
            ->where('status', 'active')
            ->where('expires_at', '>', now())
            ->when(
                $levelId === null,
                fn ($q) => $q->whereNull('level_id'),
                fn ($q) => $q->where('level_id', $levelId),
            )
            ->orderByDesc('expires_at')
            ->lockForUpdate()
            ->first();

        if ($existing !== null) {
            $base = $existing->expires_at->greaterThan(now()) ? $existing->expires_at : now();
            $existing->forceFill([
                'plan_id' => $planId ?? $existing->plan_id,
                'expires_at' => $base->copy()->addDays($durationDays),
                'source' => $source,
            ])->save();

            return $existing->refresh();
        }

        return Subscription::create([
            'user_id' => $userId,
            'plan_id' => $planId,
            'level_id' => $levelId,
            'status' => 'active',
            'starts_at' => now(),
            'expires_at' => now()->addDays($durationDays),
            'source' => $source,
        ]);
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
