<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Payment;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\Voucher;
use App\Services\OrderService;
use App\Services\VoucherService;
use App\Support\AuditLogger;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Orders, manual payments, admin payment review, and vouchers.
 * Ownership failures are 404; voucher failures are constant-shape.
 * Voucher code hashes are never serialized.
 */
class CommerceController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly VoucherService $vouchers,
    ) {}

    /** POST /orders — server-side price authority; client amounts ignored. */
    public function storeOrder(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'plan_id' => ['required', 'integer', 'min:1'],
            'voucher_code' => ['nullable', 'string', 'max:64'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $order = $this->orders->createOrder(
            $request->user(),
            (int) $validated['plan_id'],
            $validated['voucher_code'] ?? null,
            $validated['idempotency_key'] ?? $request->header('Idempotency-Key'),
        );

        return response()->json(['order' => $this->serializeOrder($order, viewer: $request->user())], 201);
    }

    /** GET /orders — own orders. */
    public function indexOrders(Request $request): JsonResponse
    {
        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        $paginator = Order::query()
            ->where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (Order $order) => $this->serializeOrder($order, withPayments: false))
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    /** GET /orders/{public_code} — owner only (404 otherwise). */
    public function showOrder(Request $request, string $publicCode): JsonResponse
    {
        $order = Order::query()
            ->where('user_id', $request->user()->id)
            ->where('public_code', $publicCode)
            ->first();

        if ($order === null) {
            throw new ApiException('order_not_found', 404, 'Order not found.', 'অর্ডারটি পাওয়া যায়নি।');
        }

        return response()->json(['order' => $this->serializeOrder($order, viewer: $request->user())]);
    }

    /** POST /orders/{public_code}/cancel */
    public function cancelOrder(Request $request, string $publicCode): JsonResponse
    {
        $order = Order::query()->where('user_id', $request->user()->id)
            ->where('public_code', $publicCode)->first();
        if ($order === null) {
            throw new ApiException('order_not_found', 404, 'Order not found.', 'অর্ডারটি পাওয়া যায়নি।');
        }
        $order = $this->orders->cancelOrder($request->user(), $order);

        return response()->json(['order' => $this->serializeOrder($order, withPayments: false)]);
    }

    /** POST /orders/{public_code}/payments */
    public function storePayment(Request $request, string $publicCode): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', 'string', 'max:32'],
            'transaction_id' => ['required', 'string', 'min:3', 'max:128'],
            'amount' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'attachment_id' => ['nullable', 'integer', 'min:1'],
            // Alias the checkout form also sends; must agree when both
            // are present (checked below), never silently pick one.
            'receipt_attachment_id' => ['nullable', 'integer', 'min:1'],
            'sender_name' => ['nullable', 'string', 'max:120'],
            'sender_number' => ['nullable', 'string', 'max:32'],
            'bank_name' => ['nullable', 'string', 'max:120'],
        ]);

        // Method must be one the platform actually accepts.
        $method = strtolower(trim($validated['method']));
        $knownMethods = \App\Models\PaymentAccount::query()->where('is_active', true)
            ->pluck('method')->map(fn ($m) => strtolower((string) $m))->all();
        $allowed = array_unique(array_merge($knownMethods, ['bkash', 'nagad', 'rocket', 'upay', 'bank']));
        if (! in_array($method, $allowed, true)) {
            throw new ApiException('invalid_payment_method', 422, 'This payment method is not accepted.', 'এই পেমেন্ট মাধ্যম গ্রহণযোগ্য নয়।');
        }

        $attachmentId = ! empty($validated['attachment_id']) ? (int) $validated['attachment_id'] : null;
        $receiptAttachmentId = ! empty($validated['receipt_attachment_id'])
            ? (int) $validated['receipt_attachment_id'] : null;
        if ($attachmentId !== null && $receiptAttachmentId !== null
            && $attachmentId !== $receiptAttachmentId) {
            throw new ApiException(
                'receipt_attachment_mismatch', 422,
                'The receipt attachment fields do not match. Please re-attach your receipt.',
                'রসিদের সংযুক্তির তথ্য মিলছে না। অনুগ্রহ করে রসিদটি আবার সংযুক্ত করুন।',
                ['errors' => ['receipt_attachment_id' => ['receipt_attachment_id must match attachment_id.']]],
            );
        }
        $attachmentId ??= $receiptAttachmentId;

        $extra = [];
        if ($attachmentId !== null) {
            $attachment = \App\Models\Attachment::query()
                ->where('id', $attachmentId)
                ->where('user_id', $request->user()->id)
                ->where('purpose', 'payment_receipt')
                ->where('status', 'verified')
                ->whereNull('used_at')
                ->first();
            if ($attachment === null) {
                throw new ApiException('attachment_not_found', 404, 'Receipt attachment not found.', 'রসিদের সংযুক্তি পাওয়া যায়নি।');
            }
            $extra['attachment_id'] = (int) $attachment->id;
        }
        foreach (['sender_name', 'sender_number', 'bank_name'] as $field) {
            if (! empty($validated[$field])) {
                $extra[$field] = $validated[$field];
            }
        }

        $order = Order::query()
            ->where('user_id', $request->user()->id)
            ->where('public_code', $publicCode)
            ->first();
        if ($order === null) {
            throw new ApiException('order_not_found', 404, 'Order not found.', 'অর্ডারটি পাওয়া যায়নি।');
        }

        // Claim the receipt atomically with the payment (V-7): one
        // receipt backs exactly one payment; failure rolls both back.
        $payment = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $order, $validated, $extra) {
            $payment = $this->orders->submitPayment(
                $request->user(),
                $order,
                $validated['method'],
                $validated['transaction_id'],
                (float) $validated['amount'],
                $extra,
            );
            if (! empty($extra['attachment_id'])
                && ! \App\Models\Attachment::claim(
                    (int) $extra['attachment_id'], (int) $request->user()->id,
                    'payment_receipt', 'payment:'.$payment->id)) {
                throw new ApiException('attachment_already_used', 422, 'This receipt was already used for another payment.', 'এই রসিদটি অন্য পেমেন্টে ইতিমধ্যে ব্যবহৃত হয়েছে।');
            }

            return $payment;
        });

        return response()->json([
            'payment' => $this->serializePayment($payment, $request->user()),
            'order' => $this->serializeOrder($order->refresh(), withPayments: false),
        ], 201);
    }

    /** GET /admin/orders (permission:view_orders) */
    public function adminIndexOrders(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'payment_submitted', 'approved', 'rejected', 'cancelled'])],
            'search' => ['nullable', 'string', 'max:128'],
            // `q` is an alias of `search` (the user inspector sends q=email);
            // ignoring it previously returned EVERY user's orders.
            'q' => ['nullable', 'string', 'max:128'],
            'user_id' => ['nullable', 'integer', 'min:1'],
        ]);
        $search = $request->filled('search') ? (string) $request->query('search')
            : ($request->filled('q') ? (string) $request->query('q') : null);

        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        $paginator = Order::query()
            ->when($request->filled('user_id'), fn ($q) => $q->where('user_id', (int) $request->query('user_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($search !== null, function ($q) use ($search) {
                $term = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn ($w) => $w->where('public_code', 'like', $term)
                    ->orWhereHas('user', fn ($u) => $u->where('email', 'like', $term)->orWhere('name', 'like', $term)));
            })
            ->when($request->filled('from'), fn ($q) => $q->whereDate('created_at', '>=', $request->query('from')))
            ->when($request->filled('to'), fn ($q) => $q->whereDate('created_at', '<=', $request->query('to')))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (Order $order) => $this->serializeOrder($order, withUser: true, viewer: $request->user()))
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    /** POST /admin/payments/{id}/approve (permission:approve_payments) */
    public function approvePayment(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'current_password' => ['nullable', 'string', 'max:255'],
        ]);
        $payment = Payment::query()->find($id);
        if ($payment === null) {
            throw new ApiException('payment_not_found', 404, 'Payment not found.', 'পেমেন্টটি পাওয়া যায়নি।');
        }

        // Self-review: forbidden for non-root admins (OrderService also
        // enforces it). Root — typically the single operator testing
        // their own checkout — MAY approve their own payment, but only
        // with step-up password confirmation, flagged in the audit log.
        $selfReview = $this->isSelfReview($request, $payment);
        if ($selfReview && $request->user()->isRoot()) {
            \App\Support\ConfirmPassword::assert($request);
        }

        // S-14 soft flag: approving a sender-mismatched payment needs
        // step-up confirmation; the flag stays on the audit record.
        if (! empty($payment->sender_mismatch)) {
            \App\Support\ConfirmPassword::assert($request);
        }

        $result = $this->orders->approvePayment($request->user(), $payment);

        AuditLogger::log($request, 'payment.approved', Payment::class, $payment->id, [
            'order_id' => $result['order']->id,
            'public_code' => $result['order']->public_code,
            'amount' => (float) $result['payment']->amount,
            'sender_mismatch' => (bool) ($payment->sender_mismatch ?? false),
            'sender_flag_reason' => $payment->sender_flag_reason ?? null,
            'self_approved_by_root' => $selfReview && $request->user()->isRoot(),
        ]);

        return response()->json([
            'payment' => $this->serializePayment($result['payment'], $request->user()),
            'order' => $this->serializeOrder($result['order'], withPayments: false),
            'subscription' => $result['subscription'] !== null
                ? $this->serializeSubscription($result['subscription'])
                : null,
        ]);
    }

    /** POST /admin/payments/{id}/reject (permission:reject_payments) */
    public function rejectPayment(Request $request, int $id): JsonResponse
    {
        $payment = Payment::query()->find($id);
        if ($payment === null) {
            throw new ApiException('payment_not_found', 404, 'Payment not found.', 'পেমেন্টটি পাওয়া যায়নি।');
        }
        // Same self-review rule as approve: non-root forbidden; root
        // may reject their own payment only with step-up confirmation.
        $selfReview = $this->isSelfReview($request, $payment);
        if ($selfReview && ! $request->user()->isRoot()) {
            throw new ApiException('self_approval_forbidden', 403,
                'You cannot review your own payment.', 'নিজের পেমেন্ট নিজে অনুমোদন করা যাবে না।');
        }
        $validated = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:1000'],
            'current_password' => ['nullable', 'string', 'max:255'],
        ]);
        if ($selfReview) {
            \App\Support\ConfirmPassword::assert($request);
        }

        $result = $this->orders->rejectPayment($request->user(), $payment, $validated['reason'] ?? null);

        AuditLogger::log($request, 'payment.rejected', Payment::class, $payment->id, [
            'order_id' => $result['order']->id,
            'public_code' => $result['order']->public_code,
            'reason' => $validated['reason'] ?? null,
            'self_rejected_by_root' => $selfReview && $request->user()->isRoot(),
        ]);

        return response()->json([
            'payment' => $this->serializePayment($result['payment'], $request->user()),
            'order' => $this->serializeOrder($result['order'], withPayments: false),
        ]);
    }

    /**
     * POST /vouchers/redeem (throttle:5,1 in routes).
     * Constant-shape 422 voucher_invalid for every failure; a valid
     * discount voucher yields voucher_requires_order.
     */
    public function redeemVoucher(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:64'],
        ]);

        $result = $this->vouchers->redeemAccess($request->user(), $validated['code']);

        return response()->json([
            'status' => 'ok',
            'message_en' => 'Voucher applied. Your subscription is active.',
            'message_bn' => 'ভাউচার প্রয়োগ হয়েছে। আপনার সাবস্ক্রিপশন সক্রিয়।',
            'subscription' => $this->serializeSubscription($result['subscription']),
        ]);
    }

    /**
     * POST /admin/vouchers (permission:manage_vouchers).
     * The plaintext code is returned exactly once; only its sha256 hash
     * is stored.
     */
    public function adminStoreVoucher(Request $request): JsonResponse
    {
        // X-1: minting a voucher is minting money/access — step-up
        // confirmation, same as economics edits (W-1).
        \App\Support\ConfirmPassword::assert($request);
        $validated = $request->validate([
            'code' => ['nullable', 'string', 'min:10', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'type' => ['required', Rule::in(['access', 'discount'])],
            'discount_type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'plan_id' => ['nullable', 'integer', 'min:1', 'exists:subscription_plans,id'],
            'level_id' => ['nullable', 'integer', 'min:1', 'exists:levels,id'],
            'scope_type' => ['nullable', Rule::in(['all', 'track', 'levels'])],
            'track_id' => ['nullable', 'integer', 'min:1', 'exists:tracks,id'],
            'level_ids' => ['nullable', 'array', 'max:500'],
            'level_ids.*' => ['integer', 'min:1', 'exists:levels,id'],
            'max_redemptions' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_user_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'is_active' => ['nullable', 'boolean'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'max_discount_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'allowed_email' => ['nullable', 'email:rfc', 'max:190'],
            'current_password' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validated['type'] === 'discount') {
            if (empty($validated['discount_type']) || ! isset($validated['discount_value'])
                || (float) $validated['discount_value'] <= 0) {
                throw new ApiException(
                    'validation_failed',
                    422,
                    'Discount vouchers need a discount type and a positive value.',
                    'ডিসকাউন্ট ভাউচারের জন্য ডিসকাউন্টের ধরন ও ধনাত্মক মান প্রয়োজন।',
                    ['errors' => ['discount_value' => ['A positive discount value is required.']]],
                );
            }
            if ($validated['discount_type'] === 'percent' && (float) $validated['discount_value'] > 100) {
                throw new ApiException(
                    'validation_failed',
                    422,
                    'Percent discount cannot exceed 100.',
                    'শতাংশ ডিসকাউন্ট ১০০-এর বেশি হতে পারে না।',
                    ['errors' => ['discount_value' => ['Percent discount cannot exceed 100.']]],
                );
            }
        }

        // W-1 + X-1: non-root cannot mint 100%/self-staff-targeted,
        // uncapped, access-for-long/epsilon-plan, or price-zeroing
        // fixed vouchers; finite caps are mandatory (see service).
        VoucherService::assertMintAllowed($request->user(), $validated);

        $code = ! empty($validated['code'])
            ? strtoupper(trim($validated['code']))
            : VoucherService::generateCode();
        $scope = \App\Support\PlanScope::resolveVoucherScope($validated,
            ! empty($validated['plan_id']) ? SubscriptionPlan::query()->find((int) $validated['plan_id']) : null);

        try {
            $voucher = \Illuminate\Support\Facades\DB::transaction(function () use ($request, $validated, $code, $scope) {
                $voucher = Voucher::create(array_merge(\App\Support\PlanScope::columns($scope), [
                'code_hash' => VoucherService::hashCode($code),
                'type' => $validated['type'],
                'discount_type' => $validated['type'] === 'discount' ? $validated['discount_type'] : null,
                'discount_value' => $validated['type'] === 'discount' ? $validated['discount_value'] : null,
                'plan_id' => $validated['plan_id'] ?? null,
                'max_redemptions' => $validated['max_redemptions'] ?? null,
                'per_user_limit' => $validated['per_user_limit'] ?? 1,
                'redeemed_count' => 0,
                'starts_at' => $validated['starts_at'] ?? null,
                'expires_at' => $validated['expires_at'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'min_order_amount' => $validated['min_order_amount'] ?? null,
                'max_discount_amount' => $validated['max_discount_amount'] ?? null,
                'allowed_email' => isset($validated['allowed_email']) ? strtolower($validated['allowed_email']) : null,
                'created_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
                // Y-1 sticky provenance for redemption horizon guards.
                'minted_by_root' => $request->user()->role === 'root',
                'non_root_touched' => $request->user()->role !== 'root',
                ]));
                \App\Support\PlanScope::syncPivot($voucher, $scope);
                // X-1: full-economics audit, fail-closed with the mint.
                AuditLogger::logStrict($request, 'voucher.created', Voucher::class, $voucher->id,
                    array_merge($this->voucherEconomics($voucher), ['count' => 1]));

                return $voucher;
            });
        } catch (QueryException) {
            throw new ApiException(
                'voucher_code_taken',
                422,
                'A voucher with this code already exists.',
                'এই কোডের একটি ভাউচার ইতিমধ্যে আছে।',
            );
        }

        return response()->json([
            // Shown once — only the hash is stored.
            'code' => $code,
            'voucher' => $this->serializeVoucher($voucher),
        ], 201);
    }

    /** GET /admin/vouchers (permission:manage_vouchers) — never includes hashes. */
    public function adminIndexVouchers(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['nullable', Rule::in(['access', 'discount'])],
        ]);

        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        $paginator = Voucher::query()
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->query('type')))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (Voucher $voucher) => $this->serializeVoucher($voucher))
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    /**
     * POST /admin/vouchers/batch — mint many codes at once.
     * X-1: step-up + full-economics strict audit + the same non-root
     * minting bounds as store (batch count cap, finite per-code caps,
     * access duration/price sanity, fixed cap). Economics fields the
     * admin UI already sends (caps/window/min/max/allowed_email) are
     * honoured per code instead of silently dropped.
     */
    public function adminBatchVouchers(Request $request): JsonResponse
    {
        \App\Support\ConfirmPassword::assert($request);
        $validated = $request->validate([
            'count' => ['required', 'integer', 'min:1', 'max:200'],
            'type' => ['required', Rule::in(['access', 'discount'])],
            'discount_type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'discount_value' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'plan_id' => ['nullable', 'integer', 'min:1', 'exists:subscription_plans,id'],
            'level_id' => ['nullable', 'integer', 'min:1', 'exists:levels,id'],
            'scope_type' => ['nullable', Rule::in(['all', 'track', 'levels'])],
            'track_id' => ['nullable', 'integer', 'min:1', 'exists:tracks,id'],
            'level_ids' => ['nullable', 'array', 'max:500'],
            'level_ids.*' => ['integer', 'min:1', 'exists:levels,id'],
            'max_redemptions' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            'per_user_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'is_active' => ['nullable', 'boolean'],
            'min_order_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'max_discount_amount' => ['nullable', 'numeric', 'min:0', 'max:10000000'],
            'allowed_email' => ['nullable', 'email:rfc', 'max:190'],
            'current_password' => ['nullable', 'string', 'max:255'],
        ]);
        if ($validated['type'] === 'discount') {
            $validated['discount_type'] = $validated['discount_type'] ?? 'percent';
            if (! isset($validated['discount_value']) || (float) $validated['discount_value'] <= 0
                || ($validated['discount_type'] === 'percent' && (float) $validated['discount_value'] > 100)) {
                throw new ApiException(
                    'validation_failed',
                    422,
                    'Discount vouchers need a discount type and a positive value (percent at most 100).',
                    'ডিসকাউন্ট ভাউচারের জন্য ডিসকাউন্টের ধরন ও ধনাত্মক মান প্রয়োজন (শতাংশ সর্বোচ্চ ১০০)।',
                    ['errors' => ['discount_value' => ['A positive discount value is required.']]],
                );
            }
        }
        VoucherService::assertMintAllowed($request->user(), $validated, batch: true);

        $scope = \App\Support\PlanScope::resolveVoucherScope($validated,
            ! empty($validated['plan_id']) ? SubscriptionPlan::query()->find((int) $validated['plan_id']) : null);
        $codes = [];
        $ids = [];
        \Illuminate\Support\Facades\DB::transaction(function () use ($request, $validated, $scope, &$codes, &$ids): void {
            $first = null;
            for ($i = 0; $i < $validated['count']; $i++) {
                $code = VoucherService::generateCode();
                $voucher = Voucher::create(array_merge(\App\Support\PlanScope::columns($scope), [
                    'code_hash' => VoucherService::hashCode($code),
                    'type' => $validated['type'],
                    'discount_type' => $validated['type'] === 'discount' ? $validated['discount_type'] : null,
                    'discount_value' => $validated['type'] === 'discount' ? $validated['discount_value'] : null,
                    'plan_id' => $validated['plan_id'] ?? null,
                    'max_redemptions' => $validated['max_redemptions'] ?? 1,
                    'per_user_limit' => $validated['per_user_limit'] ?? 1,
                    'redeemed_count' => 0,
                    'starts_at' => $validated['starts_at'] ?? null,
                    'expires_at' => $validated['expires_at'] ?? null,
                    'is_active' => $validated['is_active'] ?? true,
                    'min_order_amount' => $validated['min_order_amount'] ?? null,
                    'max_discount_amount' => $validated['max_discount_amount'] ?? null,
                    'allowed_email' => isset($validated['allowed_email']) ? strtolower($validated['allowed_email']) : null,
                    'created_by' => $request->user()->id,
                    'updated_by' => $request->user()->id,
                    'minted_by_root' => $request->user()->role === 'root',
                    'non_root_touched' => $request->user()->role !== 'root',
                ]));
                \App\Support\PlanScope::syncPivot($voucher, $scope);
                $first ??= $voucher;
                $codes[] = $code;
                $ids[] = (int) $voucher->id;
            }
            AuditLogger::logStrict($request, 'voucher.batch_created', Voucher::class, null,
                array_merge($this->voucherEconomics($first), [
                    'count' => count($codes),
                    'voucher_ids' => $ids,
                ]));
        });

        return response()->json(['codes' => $codes, 'count' => count($codes)], 201);
    }

    /**
     * Full voucher economics for audit meta (X-1): everything needed
     * to reconstruct what was minted. Never includes the code/hash.
     *
     * @return array<string, mixed>
     */
    private function voucherEconomics(Voucher $voucher): array
    {
        $data = $this->serializeVoucher($voucher);
        unset($data['id'], $data['redeemed_count'], $data['created_at']);

        return array_merge($data, ['after' => $this->serializeVoucher($voucher)]);
    }

    /** GET /admin/vouchers/{id}/redemptions */
    public function adminVoucherRedemptions(Request $request, int $id): JsonResponse
    {
        $voucher = Voucher::query()->find($id);
        if ($voucher === null) {
            throw new ApiException('voucher_not_found', 404, 'Voucher not found.', 'ভাউচারটি পাওয়া যায়নি।');
        }
        $rows = \App\Models\VoucherRedemption::query()->where('voucher_id', $id)
            ->with('user:id,name,email')->orderByDesc('id')->limit(200)->get();

        return response()->json(['data' => $rows->map(fn ($r) => [
            'id' => (int) $r->id, 'status' => $r->status ?? 'confirmed',
            'order_id' => $r->order_id !== null ? (int) $r->order_id : null,
            'user' => $r->user === null ? null : ['id' => (int) $r->user->id, 'name' => $r->user->name, 'email' => $r->user->email],
            'created_at' => $r->created_at?->toIso8601String(),
        ])->all()]);
    }

    /** True when the actor owns the payment or its order. */
    private function isSelfReview(Request $request, Payment $payment): bool
    {
        $actorId = (int) $request->user()->id;
        if ((int) $payment->user_id === $actorId) {
            return true;
        }
        $orderUserId = Order::query()->whereKey($payment->order_id)->value('user_id');

        return $orderUserId !== null && (int) $orderUserId === $actorId;
    }

    /** @return array<string, mixed> */
    private function serializeOrder(Order $order, bool $withPayments = true, bool $withUser = false, ?User $viewer = null): array
    {
        $plan = SubscriptionPlan::query()->find($order->plan_id);

        $data = [
            'id' => (int) $order->id,
            'public_code' => $order->public_code,
            'plan_id' => (int) $order->plan_id,
            'plan' => $plan === null ? null : array_merge([
                'id' => (int) $plan->id,
                'name_en' => $plan->name_en,
                'name_bn' => $plan->name_bn,
                'price' => (float) $plan->price,
                'duration_days' => (int) $plan->duration_days,
                'level_id' => $plan->level_id !== null ? (int) $plan->level_id : null,
            ], \App\Support\PlanScopeSerializer::scopeFieldsFromScope(
                \App\Support\PlanScope::fromSnapshot(
                    is_array($order->plan_snapshot) ? $order->plan_snapshot : [], $plan))),
            'amount' => (float) $order->amount,
            'discount_amount' => (float) $order->discount_amount,
            'total_amount' => (float) $order->total_amount,
            'status' => $order->status,
            'voucher_id' => $order->voucher_id !== null ? (int) $order->voucher_id : null,
            'expires_at' => $order->expires_at?->toIso8601String(),
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];

        if ($withPayments) {
            $data['payments'] = Payment::query()
                ->with('attachment')
                ->where('order_id', $order->id)
                ->orderBy('created_at')
                ->get()
                ->map(fn (Payment $payment) => $this->serializePayment($payment, $viewer))
                ->all();
        }

        if ($withUser) {
            $user = User::query()->find($order->user_id);
            $data['user'] = $user === null ? null : [
                'id' => (int) $user->id,
                'name' => $user->name,
                'email' => $user->email,
            ];
        }

        return $data;
    }

    /**
     * Receipt metadata + signed URL are included only when $viewer is
     * the payment owner or holds view_orders/approve_payments (see
     * PaymentReceiptSerializer); otherwise receipt fields are null.
     *
     * @return array<string, mixed>
     */
    private function serializePayment(Payment $payment, ?User $viewer = null): array
    {
        $receipt = \App\Support\PaymentReceiptSerializer::forPayment($payment, $viewer);

        return [
            'id' => (int) $payment->id,
            'order_id' => (int) $payment->order_id,
            'method' => $payment->method,
            'transaction_id' => $payment->transaction_id,
            'amount' => (float) $payment->amount,
            'status' => $payment->status,
            'attachment_id' => $payment->attachment_id !== null ? (int) $payment->attachment_id : null,
            'receipt_attachment_id' => $payment->attachment_id !== null ? (int) $payment->attachment_id : null,
            'receipt' => $receipt,
            // Aliases the admin payment detail already reads.
            'attachment' => $receipt,
            'receipt_url' => $receipt['url'] ?? null,
            'sender_name' => $payment->sender_name ?? null,
            'sender_number' => $payment->sender_number ?? null,
            'sender_mismatch' => (bool) ($payment->sender_mismatch ?? false),
            'sender_flag_reason' => $payment->sender_flag_reason ?? null,
            'bank_name' => $payment->bank_name ?? null,
            'admin_note' => $payment->admin_note ?? null,
            'reviewed_by' => $payment->reviewed_by !== null ? (int) $payment->reviewed_by : null,
            'reviewed_at' => $payment->reviewed_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeVoucher(Voucher $voucher): array
    {
        return array_merge([
            'id' => (int) $voucher->id,
            'type' => $voucher->type,
            'discount_type' => $voucher->discount_type,
            'discount_value' => $voucher->discount_value !== null ? (float) $voucher->discount_value : null,
            'plan_id' => $voucher->plan_id !== null ? (int) $voucher->plan_id : null,
            'level_id' => $voucher->level_id !== null ? (int) $voucher->level_id : null,
            'max_redemptions' => $voucher->max_redemptions !== null ? (int) $voucher->max_redemptions : null,
            'per_user_limit' => (int) $voucher->per_user_limit,
            'redeemed_count' => (int) $voucher->redeemed_count,
            'starts_at' => $voucher->starts_at?->toIso8601String(),
            'expires_at' => $voucher->expires_at?->toIso8601String(),
            'is_active' => (bool) $voucher->is_active,
            'min_order_amount' => $voucher->min_order_amount !== null ? (float) $voucher->min_order_amount : null,
            'max_discount_amount' => $voucher->max_discount_amount !== null ? (float) $voucher->max_discount_amount : null,
            'allowed_email' => $voucher->allowed_email ?? null,
            'created_by' => $voucher->created_by !== null ? (int) $voucher->created_by : null,
            'updated_by' => $voucher->updated_by !== null ? (int) $voucher->updated_by : null,
            'minted_by_root' => (bool) $voucher->minted_by_root,
            'non_root_touched' => (bool) $voucher->non_root_touched,
            'created_at' => $voucher->created_at?->toIso8601String(),
        ], \App\Support\PlanScopeSerializer::scopeFields($voucher));
    }

    /** @return array<string, mixed> */
    private function serializeSubscription(Subscription $subscription): array
    {
        return array_merge([
            'id' => (int) $subscription->id,
            'plan_id' => $subscription->plan_id !== null ? (int) $subscription->plan_id : null,
            'level_id' => $subscription->level_id !== null ? (int) $subscription->level_id : null,
            'status' => $subscription->status,
            'starts_at' => $subscription->starts_at?->toIso8601String(),
            'expires_at' => $subscription->expires_at?->toIso8601String(),
            'source' => $subscription->source,
        ], \App\Support\PlanScopeSerializer::scopeFields($subscription));
    }

    /**
     * @param  \Illuminate\Contracts\Pagination\LengthAwarePaginator  $paginator
     * @return array<string, int>
     */
    private function paginationMeta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }
}
