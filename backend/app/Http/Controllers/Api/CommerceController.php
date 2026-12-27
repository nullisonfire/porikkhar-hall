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
        ]);

        $order = $this->orders->createOrder(
            $request->user(),
            (int) $validated['plan_id'],
            $validated['voucher_code'] ?? null,
        );

        return response()->json(['order' => $this->serializeOrder($order)], 201);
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

        return response()->json(['order' => $this->serializeOrder($order)]);
    }

    /** POST /orders/{public_code}/payments */
    public function storePayment(Request $request, string $publicCode): JsonResponse
    {
        $validated = $request->validate([
            'method' => ['required', 'string', 'max:32'],
            'transaction_id' => ['required', 'string', 'min:3', 'max:128'],
            'amount' => ['required', 'numeric', 'min:0'],
        ]);

        $order = Order::query()
            ->where('user_id', $request->user()->id)
            ->where('public_code', $publicCode)
            ->first();
        if ($order === null) {
            throw new ApiException('order_not_found', 404, 'Order not found.', 'অর্ডারটি পাওয়া যায়নি।');
        }

        $payment = $this->orders->submitPayment(
            $request->user(),
            $order,
            $validated['method'],
            $validated['transaction_id'],
            (float) $validated['amount'],
        );

        return response()->json([
            'payment' => $this->serializePayment($payment),
            'order' => $this->serializeOrder($order->refresh(), withPayments: false),
        ], 201);
    }

    /** GET /admin/orders (permission:view_orders) */
    public function adminIndexOrders(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['pending', 'payment_submitted', 'approved', 'rejected', 'cancelled'])],
            'search' => ['nullable', 'string', 'max:128'],
        ]);

        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        $paginator = Order::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('search'), fn ($q) => $q->where('public_code', 'like', '%'.$request->query('search').'%'))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (Order $order) => $this->serializeOrder($order, withUser: true))
                ->all(),
            'meta' => $this->paginationMeta($paginator),
        ]);
    }

    /** POST /admin/payments/{id}/approve (permission:approve_payments) */
    public function approvePayment(Request $request, int $id): JsonResponse
    {
        $payment = Payment::query()->find($id);
        if ($payment === null) {
            throw new ApiException('payment_not_found', 404, 'Payment not found.', 'পেমেন্টটি পাওয়া যায়নি।');
        }

        $result = $this->orders->approvePayment($request->user(), $payment);

        AuditLogger::log($request, 'payment.approved', Payment::class, $payment->id, [
            'order_id' => $result['order']->id,
            'public_code' => $result['order']->public_code,
            'amount' => (float) $result['payment']->amount,
        ]);

        return response()->json([
            'payment' => $this->serializePayment($result['payment']),
            'order' => $this->serializeOrder($result['order'], withPayments: false),
            'subscription' => $result['subscription'] !== null
                ? $this->serializeSubscription($result['subscription'])
                : null,
        ]);
    }

    /** POST /admin/payments/{id}/reject (permission:reject_payments) */
    public function rejectPayment(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:1000'],
        ]);

        $payment = Payment::query()->find($id);
        if ($payment === null) {
            throw new ApiException('payment_not_found', 404, 'Payment not found.', 'পেমেন্টটি পাওয়া যায়নি।');
        }

        $result = $this->orders->rejectPayment($request->user(), $payment, $validated['reason'] ?? null);

        AuditLogger::log($request, 'payment.rejected', Payment::class, $payment->id, [
            'order_id' => $result['order']->id,
            'public_code' => $result['order']->public_code,
            'reason' => $validated['reason'] ?? null,
        ]);

        return response()->json([
            'payment' => $this->serializePayment($result['payment']),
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
        $validated = $request->validate([
            'code' => ['nullable', 'string', 'min:6', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'type' => ['required', Rule::in(['access', 'discount'])],
            'discount_type' => ['nullable', Rule::in(['percent', 'fixed'])],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'plan_id' => ['nullable', 'integer', 'min:1', 'exists:subscription_plans,id'],
            'level_id' => ['nullable', 'integer', 'min:1', 'exists:levels,id'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'per_user_limit' => ['nullable', 'integer', 'min:1', 'max:100'],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after:starts_at'],
            'is_active' => ['nullable', 'boolean'],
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

        $code = ! empty($validated['code'])
            ? strtoupper(trim($validated['code']))
            : VoucherService::generateCode();

        try {
            $voucher = Voucher::create([
                'code_hash' => VoucherService::hashCode($code),
                'type' => $validated['type'],
                'discount_type' => $validated['type'] === 'discount' ? $validated['discount_type'] : null,
                'discount_value' => $validated['type'] === 'discount' ? $validated['discount_value'] : null,
                'plan_id' => $validated['plan_id'] ?? null,
                'level_id' => $validated['level_id'] ?? null,
                'max_redemptions' => $validated['max_redemptions'] ?? null,
                'per_user_limit' => $validated['per_user_limit'] ?? 1,
                'redeemed_count' => 0,
                'starts_at' => $validated['starts_at'] ?? null,
                'expires_at' => $validated['expires_at'] ?? null,
                'is_active' => $validated['is_active'] ?? true,
                'created_by' => $request->user()->id,
            ]);
        } catch (QueryException) {
            throw new ApiException(
                'voucher_code_taken',
                422,
                'A voucher with this code already exists.',
                'এই কোডের একটি ভাউচার ইতিমধ্যে আছে।',
            );
        }

        AuditLogger::log($request, 'voucher.created', Voucher::class, $voucher->id, [
            'type' => $voucher->type,
            'plan_id' => $voucher->plan_id,
            'level_id' => $voucher->level_id,
        ]);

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

    /** @return array<string, mixed> */
    private function serializeOrder(Order $order, bool $withPayments = true, bool $withUser = false): array
    {
        $plan = SubscriptionPlan::query()->find($order->plan_id);

        $data = [
            'id' => (int) $order->id,
            'public_code' => $order->public_code,
            'plan_id' => (int) $order->plan_id,
            'plan' => $plan === null ? null : [
                'id' => (int) $plan->id,
                'name_en' => $plan->name_en,
                'name_bn' => $plan->name_bn,
                'price' => (float) $plan->price,
                'duration_days' => (int) $plan->duration_days,
                'level_id' => $plan->level_id !== null ? (int) $plan->level_id : null,
            ],
            'amount' => (float) $order->amount,
            'discount_amount' => (float) $order->discount_amount,
            'total_amount' => (float) $order->total_amount,
            'status' => $order->status,
            'voucher_id' => $order->voucher_id !== null ? (int) $order->voucher_id : null,
            'created_at' => $order->created_at?->toIso8601String(),
            'updated_at' => $order->updated_at?->toIso8601String(),
        ];

        if ($withPayments) {
            $data['payments'] = Payment::query()
                ->where('order_id', $order->id)
                ->orderBy('created_at')
                ->get()
                ->map(fn (Payment $payment) => $this->serializePayment($payment))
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

    /** @return array<string, mixed> */
    private function serializePayment(Payment $payment): array
    {
        return [
            'id' => (int) $payment->id,
            'order_id' => (int) $payment->order_id,
            'method' => $payment->method,
            'transaction_id' => $payment->transaction_id,
            'amount' => (float) $payment->amount,
            'status' => $payment->status,
            'reviewed_by' => $payment->reviewed_by !== null ? (int) $payment->reviewed_by : null,
            'reviewed_at' => $payment->reviewed_at?->toIso8601String(),
            'created_at' => $payment->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeVoucher(Voucher $voucher): array
    {
        return [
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
            'created_at' => $voucher->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed> */
    private function serializeSubscription(Subscription $subscription): array
    {
        return [
            'id' => (int) $subscription->id,
            'plan_id' => $subscription->plan_id !== null ? (int) $subscription->plan_id : null,
            'level_id' => $subscription->level_id !== null ? (int) $subscription->level_id : null,
            'status' => $subscription->status,
            'starts_at' => $subscription->starts_at?->toIso8601String(),
            'expires_at' => $subscription->expires_at?->toIso8601String(),
            'source' => $subscription->source,
        ];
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
