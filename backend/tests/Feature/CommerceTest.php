<?php

namespace Tests\Feature;

use App\Models\Subscription;
use App\Models\Voucher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class CommerceTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    /** Create an order + submitted payment for $user; returns [public_code, payment_id]. */
    private function orderWithPayment($user, $plan, string $txid): array
    {
        $code = $this->actingAs($user)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order.public_code');
        $paymentId = $this->actingAs($user)->postJson("/api/orders/{$code}/payments", [
            'method' => 'bkash',
            'transaction_id' => $txid,
            'amount' => (float) $plan->price,
        ])->assertCreated()->json('payment.id');

        return [$code, $paymentId];
    }

    public function test_order_price_tampering_is_ignored_server_plan_price_wins(): void
    {
        $plan = $this->makePlan(500);
        $user = $this->makeUser();
        $other = $this->makeUser();

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'plan_id' => $plan->id,
            // Tampered client-side amounts must be ignored.
            'amount' => 1,
            'total_amount' => 1,
            'price' => 1,
            'discount_amount' => 499,
        ]);

        $response->assertCreated()
            ->assertJsonPath('order.status', 'pending');
        $this->assertEqualsWithDelta(500.0, $response->json('order.amount'), 0.001);
        $this->assertEqualsWithDelta(0.0, $response->json('order.discount_amount'), 0.001);
        $this->assertEqualsWithDelta(500.0, $response->json('order.total_amount'), 0.001);

        $code = $response->json('order.public_code');
        $this->actingAs($user)->getJson("/api/orders/{$code}")
            ->assertOk()->assertJsonPath('order.public_code', $code);
        // Another student cannot read the order by its public code.
        $this->assertErrorEnvelope(
            $this->actingAs($other)->getJson("/api/orders/{$code}"),
            404, 'order_not_found',
        );
    }

    public function test_payment_amount_mismatch_and_duplicate_transaction_id(): void
    {
        $plan = $this->makePlan(500);
        $user = $this->makeUser();
        $other = $this->makeUser();

        $code = $this->actingAs($user)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order.public_code');

        $this->assertErrorEnvelope($this->actingAs($user)->postJson("/api/orders/{$code}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-MISMATCH', 'amount' => 499,
        ]), 422, 'payment_amount_mismatch');

        $this->actingAs($user)->postJson("/api/orders/{$code}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-UNIQUE-1', 'amount' => 500,
        ])->assertCreated()->assertJsonPath('payment.status', 'submitted');

        // Same (method, transaction_id) claimed by someone else: rejected.
        $otherCode = $this->actingAs($other)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->json('order.public_code');
        $this->assertErrorEnvelope($this->actingAs($other)->postJson("/api/orders/{$otherCode}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-UNIQUE-1', 'amount' => 500,
        ]), 422, 'duplicate_transaction');
    }

    public function test_admin_approve_payment_grants_subscription(): void
    {
        $plan = $this->makePlan(500, 30);
        $student = $this->makeUser();
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'approve_payments');

        [$code, $paymentId] = $this->orderWithPayment($student, $plan, 'TXN-APPROVE-1');

        $response = $this->actingAs($admin)->postJson("/api/admin/payments/{$paymentId}/approve");
        $response->assertOk()
            ->assertJsonPath('payment.status', 'approved')
            ->assertJsonPath('order.status', 'approved')
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.plan_id', $plan->id);

        $this->assertTrue($student->fresh()->hasActiveSubscription());
        $subscription = Subscription::where('user_id', $student->id)->first();
        $this->assertNotNull($subscription);
        $this->assertTrue($subscription->expires_at->greaterThan(now()->addDays(29)));
    }

    public function test_self_approval_is_blocked(): void
    {
        $plan = $this->makePlan(500);
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'approve_payments');
        $this->grant($admin, 'reject_payments');

        [, $paymentId] = $this->orderWithPayment($admin, $plan, 'TXN-SELF-1');

        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/payments/{$paymentId}/approve"),
            403, 'self_approval_forbidden',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/payments/{$paymentId}/reject", []),
            403, 'self_approval_forbidden',
        );
        $this->assertFalse($admin->fresh()->hasActiveSubscription());
    }

    public function test_voucher_access_redeem_grants_subscription_and_reuse_blocked(): void
    {
        $plan = $this->makePlan(500, 45);
        $this->makeVoucher('ACCESS-CODE-1', 'access', ['plan_id' => $plan->id]);
        $user = $this->makeUser();

        $response = $this->actingAs($user)->postJson('/api/vouchers/redeem', [
            'code' => 'access-code-1', // case-insensitive
        ]);
        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('subscription.status', 'active')
            ->assertJsonPath('subscription.plan_id', $plan->id);
        $this->assertTrue($user->fresh()->hasActiveSubscription());

        // Per-user limit: second redeem of the same code fails.
        $this->assertErrorEnvelope($this->actingAs($user)->postJson('/api/vouchers/redeem', [
            'code' => 'ACCESS-CODE-1',
        ]), 422, 'voucher_invalid');
    }

    public function test_voucher_global_cap_and_constant_shape_failures(): void
    {
        $this->makeVoucher('CAPPED-CODE-1', 'access', ['max_redemptions' => 1]);
        $this->makeVoucher('EXPIRED-CODE-1', 'access', ['expires_at' => now()->subDay()]);
        $first = $this->makeUser();
        $second = $this->makeUser();

        $this->actingAs($first)->postJson('/api/vouchers/redeem', ['code' => 'CAPPED-CODE-1'])
            ->assertOk();

        $capped = $this->assertErrorEnvelope(
            $this->actingAs($second)->postJson('/api/vouchers/redeem', ['code' => 'CAPPED-CODE-1']),
            422, 'voucher_invalid',
        );
        $expired = $this->assertErrorEnvelope(
            $this->actingAs($second)->postJson('/api/vouchers/redeem', ['code' => 'EXPIRED-CODE-1']),
            422, 'voucher_invalid',
        );
        $unknown = $this->assertErrorEnvelope(
            $this->actingAs($second)->postJson('/api/vouchers/redeem', ['code' => 'NOPE-NOPE-NOPE']),
            422, 'voucher_invalid',
        );

        // Constant shape: capped / expired / unknown are indistinguishable.
        foreach ([&$capped, &$expired, &$unknown] as &$error) {
            unset($error['request_id']);
        }
        $this->assertSame($capped, $expired);
        $this->assertSame($capped, $unknown);
        $this->assertFalse($second->fresh()->hasActiveSubscription());
    }

    public function test_discount_voucher_at_order_reduces_total(): void
    {
        $plan = $this->makePlan(500);
        $voucher = $this->makeVoucher('SAVE20-CODE', 'discount', [
            'discount_type' => 'percent',
            'discount_value' => 20,
        ]);
        $user = $this->makeUser();

        $response = $this->actingAs($user)->postJson('/api/orders', [
            'plan_id' => $plan->id,
            'voucher_code' => 'SAVE20-CODE',
            'total_amount' => 1, // tampering still ignored
        ]);

        $response->assertCreated()->assertJsonPath('order.voucher_id', $voucher->id);
        $this->assertEqualsWithDelta(500.0, $response->json('order.amount'), 0.001);
        $this->assertEqualsWithDelta(100.0, $response->json('order.discount_amount'), 0.001);
        $this->assertEqualsWithDelta(400.0, $response->json('order.total_amount'), 0.001);
        $this->assertSame(1, $voucher->fresh()->redeemed_count);
    }

    public function test_admin_voucher_create_stores_hash_only(): void
    {
        $plan = $this->makePlan(500);
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_vouchers');

        $response = $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'code' => 'HASH-ONLY-123',
            'type' => 'access',
            'plan_id' => $plan->id,
            'max_redemptions' => 5,
            'per_user_limit' => 1,
        ]);

        $response->assertCreated()->assertJsonPath('code', 'HASH-ONLY-123');
        $this->assertNoKeysRecursive($response->json('voucher'), ['code_hash']);

        $voucher = Voucher::find($response->json('voucher.id'));
        $this->assertNotNull($voucher);
        $this->assertSame(Voucher::hashCode('HASH-ONLY-123'), $voucher->code_hash);
        $this->assertNotSame('HASH-ONLY-123', $voucher->code_hash);
        $this->assertDatabaseMissing('vouchers', ['code_hash' => 'HASH-ONLY-123']);

        // Listing never exposes hashes either.
        $list = $this->actingAs($admin)->getJson('/api/admin/vouchers');
        $list->assertOk();
        $this->assertNoKeysRecursive($list->json(), ['code_hash']);
        $this->assertStringNotContainsString($voucher->code_hash, $list->getContent());
    }
}
