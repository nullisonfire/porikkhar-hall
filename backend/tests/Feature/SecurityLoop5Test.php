<?php

namespace Tests\Feature;

use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Security fix loop 5: probe-as-proof tests for verify5 Y-1 (voucher
 * update/reactivate judged on the merged voucher vs full non-root
 * mint bounds; redemption horizon keyed on creator OR any economics
 * editor, unknown provenance fail-closed) and Y-2 (non-root percent
 * cap 99; epsilon totals claim the zero-total ledger).
 */
class SecurityLoop5Test extends TestCase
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

    private function adminWith(array $keys)
    {
        $a = $this->makeUser('admin');
        foreach ($keys as $k) {
            $this->grant($a, $k);
        }

        return $a;
    }

    private function mint($actor, array $payload): array
    {
        return $this->actingAs($actor)->postJson('/api/admin/vouchers', $payload)
            ->assertCreated()->json('voucher');
    }

    /** Y-2: non-root percent cap is 99, on mint, batch, and update. */
    public function test_y2_non_root_percent_cap_is_99(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $root = $this->makeUser('root');
        $plan = $this->makePlan(5000, 366);

        foreach ([99.01, 99.99, 100] as $pct) {
            $this->actingAs($admin)->postJson('/api/admin/vouchers', [
                'type' => 'discount', 'discount_type' => 'percent',
                'discount_value' => $pct, 'plan_id' => $plan->id,
                'max_redemptions' => 10, 'per_user_limit' => 1,
            ])->assertForbidden();
            $this->actingAs($admin)->postJson('/api/admin/vouchers/batch', [
                'count' => 2, 'type' => 'discount', 'discount_type' => 'percent',
                'discount_value' => $pct, 'plan_id' => $plan->id,
            ])->assertForbidden();
        }
        // Exactly 99 stays allowed for non-root; root keeps >99.
        $voucher = $this->mint($admin, [
            'type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 90, 'plan_id' => $plan->id,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['discount_value' => 99.99])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['discount_value' => 99])->assertOk();
        $this->mint($root, [
            'type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 99.99, 'plan_id' => $plan->id,
        ]);
    }

    /**
     * Y-1 reactivation: merged voucher vs full mint bounds — caps
     * finite ≤1000/≤10, percent/fixed fraction, unscoped fixed floor,
     * access duration/price, allowed_email. Tightening into bounds
     * while inactive, then reactivating, still works.
     */
    public function test_y1_reactivation_judged_on_merged_bounds(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $root = $this->makeUser('root');
        $staff = $this->makeUser('admin');
        $plan = $this->makePlan(5000, 366);
        $longPlan = $this->makePlan(5000, 1825);
        $epsilonPlan = $this->makePlan(5, 366);

        $inactiveRoot = fn (array $p) => $this->mint($root, array_merge($p, ['is_active' => false]));

        // Unlimited caps: reactivation forbidden until caps are
        // tightened into bounds (null -> finite is tightening).
        $v = $inactiveRoot(['type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 90, 'plan_id' => $plan->id]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['max_redemptions' => 1000, 'per_user_limit' => 10])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertOk();

        // Caps beyond bounds: lowering them is allowed tightening,
        // but reactivation stays forbidden until ≤1000/≤10.
        $v = $inactiveRoot(['type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 90, 'plan_id' => $plan->id,
            'max_redemptions' => 100000, 'per_user_limit' => 100]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['max_redemptions' => 50000, 'per_user_limit' => 50])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['max_redemptions' => 1000, 'per_user_limit' => 10])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertOk();

        // Unscoped fixed without a min-order floor (and with a floor
        // the discount exceeds 99% of): reactivation forbidden.
        $v = $inactiveRoot(['type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 1000, 'max_redemptions' => 10, 'per_user_limit' => 1]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['min_order_amount' => 1000])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['min_order_amount' => 2000])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertOk();

        // Fraction bounds on reactivation: fixed 99.2% of price,
        // percent 99.99, deep percent on a long plan, long/epsilon
        // access, staff-targeted — all root-only to reactivate.
        foreach ([
            ['type' => 'discount', 'discount_type' => 'fixed', 'discount_value' => 4960,
                'plan_id' => $plan->id, 'max_redemptions' => 10, 'per_user_limit' => 1],
            ['type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 99.99,
                'plan_id' => $plan->id, 'max_redemptions' => 10, 'per_user_limit' => 1],
            ['type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 60,
                'plan_id' => $longPlan->id, 'max_redemptions' => 10, 'per_user_limit' => 1],
            ['type' => 'access', 'plan_id' => $longPlan->id,
                'max_redemptions' => 10, 'per_user_limit' => 1],
            ['type' => 'access', 'plan_id' => $epsilonPlan->id,
                'max_redemptions' => 10, 'per_user_limit' => 1],
            ['type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 90,
                'plan_id' => $plan->id, 'max_redemptions' => 10, 'per_user_limit' => 1,
                'allowed_email' => $staff->email],
        ] as $shape) {
            $v = $inactiveRoot($shape);
            $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
                ['is_active' => true])->assertForbidden();
            // Root can still reactivate its own voucher.
            $this->actingAs($root)->patchJson("/api/admin/vouchers/{$v['id']}",
                ['is_active' => true])->assertOk();
            // …and staff can always deactivate it again.
            $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
                ['is_active' => false])->assertOk();
        }
    }

    /**
     * Y-1 widening: any widening edit (allowed_email, window, caps,
     * discount, min/max) on a beyond-bounds voucher is forbidden;
     * the same widening within bounds works but needs step-up.
     */
    public function test_y1_widening_judged_on_merged_bounds_with_step_up(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $root = $this->makeUser('root');
        $alt = $this->makeUser();
        $alt2 = $this->makeUser();
        $plan = $this->makePlan(5000, 366);

        // Root unlimited 90% targeted at alt: clearing/retargeting
        // allowed_email, extending the window, or raising the
        // discount all re-mint beyond bounds — forbidden.
        $v = $this->mint($root, ['type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 90, 'plan_id' => $plan->id,
            'allowed_email' => $alt->email,
            'expires_at' => now()->addDays(30)->toIso8601String()]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['allowed_email' => null])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['allowed_email' => $alt2->email])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['expires_at' => now()->addDays(365)->toIso8601String()])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['expires_at' => null])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['discount_value' => 91])->assertForbidden();
        // Tightening the same voucher stays allowed.
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['discount_value' => 80])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['expires_at' => now()->addDays(10)->toIso8601String()])->assertOk();

        // Setting allowed_email on an untargeted beyond-bounds
        // voucher is targeting (mint-like), not mere narrowing.
        $v = $this->mint($root, ['type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 90, 'plan_id' => $plan->id]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['allowed_email' => $alt->email])->assertForbidden();

        // Future-dated root voucher: opening the window is widening.
        $v = $this->mint($root, ['type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 90, 'plan_id' => $plan->id,
            'starts_at' => now()->addDays(30)->toIso8601String()]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['starts_at' => null])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['starts_at' => now()->addDays(60)->toIso8601String()])->assertOk();

        // Caps beyond bounds block other widening until tightened.
        $v = $this->mint($root, ['type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 90, 'plan_id' => $plan->id,
            'max_redemptions' => 10, 'per_user_limit' => 100]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['discount_value' => 91])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['per_user_limit' => 10])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['discount_value' => 91])->assertOk();

        // min_order widening re-checks the fixed fraction on merged.
        $v = $this->mint($admin, ['type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 100, 'min_order_amount' => 200,
            'max_redemptions' => 10, 'per_user_limit' => 1]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['min_order_amount' => 100])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['min_order_amount' => null])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['min_order_amount' => 102])->assertOk();

        // Within-bounds widening (window + allowed_email) needs
        // step-up: stale confirmation is refused, password works.
        $v = $this->mint($admin, ['type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 10, 'plan_id' => $plan->id,
            'max_redemptions' => 10, 'per_user_limit' => 1,
            'allowed_email' => $alt->email,
            'expires_at' => now()->addDays(30)->toIso8601String()]);
        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
                ['expires_at' => now()->addDays(60)->toIso8601String()])
            ->assertForbidden()->assertJsonPath('error.code', 'step_up_required');
        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
                ['allowed_email' => null])
            ->assertForbidden()->assertJsonPath('error.code', 'step_up_required');
        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
                ['expires_at' => now()->addDays(60)->toIso8601String(),
                    'allowed_email' => null, 'current_password' => 'password1234'])
            ->assertOk();
    }

    /**
     * Y-1 redemption provenance: creator OR any economics editor
     * non-root keys the horizon/deep-discount guards; created_by
     * null fails closed unless minted_by_root proves root origin.
     */
    public function test_y1_redemption_provenance_creator_or_editor_fail_closed(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $root = $this->makeUser('root');
        $alt = $this->makeUser();
        $longPlan = $this->makePlan(5000, 1825);
        $yearPlan = $this->makePlan(5000, 366);

        // Root long-access voucher, untouched: redeemable past 366d.
        $this->mint($root, ['code' => 'ROOT-LONG-OK1', 'type' => 'access',
            'plan_id' => $longPlan->id]);
        $this->actingAs($alt)->postJson('/api/vouchers/redeem', ['code' => 'ROOT-LONG-OK1'])
            ->assertOk();

        // A no-op staff update is not an economics edit: no editor
        // stamp, no taint, root voucher still redeemable past 366d.
        $v = $this->mint($root, ['code' => 'ROOT-LONG-NOOP', 'type' => 'access',
            'plan_id' => $longPlan->id]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['is_active' => true])->assertOk()
            ->assertJsonPath('voucher.non_root_touched', false)
            ->assertJsonPath('voucher.updated_by', $root->id);
        $this->actingAs($this->makeUser())
            ->postJson('/api/vouchers/redeem', ['code' => 'ROOT-LONG-NOOP'])->assertOk();

        // Same root voucher after a non-root economics edit (even a
        // tightening window edit): horizon guard now applies.
        $v = $this->mint($root, ['code' => 'ROOT-LONG-ED1', 'type' => 'access',
            'plan_id' => $longPlan->id]);
        $this->assertTrue($v['minted_by_root']);
        $this->assertFalse($v['non_root_touched']);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['expires_at' => now()->addDays(365)->toIso8601String()])->assertOk()
            ->assertJsonPath('voucher.non_root_touched', true);
        $alt2 = $this->makeUser();
        $this->assertErrorEnvelope(
            $this->actingAs($alt2)->postJson('/api/vouchers/redeem', ['code' => 'ROOT-LONG-ED1']),
            422, 'voucher_invalid');

        // Pre-policy editor row alone (no taint flag) also keys it.
        $v = $this->mint($root, ['code' => 'ROOT-LONG-ED2', 'type' => 'access',
            'plan_id' => $longPlan->id]);
        DB::table('voucher_editors')->insert([
            'voucher_id' => $v['id'], 'user_id' => $admin->id,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $this->assertErrorEnvelope(
            $this->actingAs($alt2)->postJson('/api/vouchers/redeem', ['code' => 'ROOT-LONG-ED2']),
            422, 'voucher_invalid');

        // Root 99% retargeted by staff to alt: deep discount on a
        // long plan is refused for alt; untouched root 99% is not.
        $v = $this->mint($root, ['code' => 'ROOT-99-EDIT1', 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 99,
            'max_redemptions' => 10, 'per_user_limit' => 1]);
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$v['id']}",
            ['allowed_email' => $alt->email])->assertOk();
        $this->assertErrorEnvelope($this->actingAs($alt)->postJson('/api/orders', [
            'plan_id' => $longPlan->id, 'voucher_code' => 'ROOT-99-EDIT1',
        ]), 422, 'voucher_invalid');
        $this->mint($root, ['code' => 'ROOT-99-OK11', 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 99]);
        $this->actingAs($alt2)->postJson('/api/orders', [
            'plan_id' => $longPlan->id, 'voucher_code' => 'ROOT-99-OK11',
        ])->assertCreated()->assertJsonPath('order.total_amount', 50);

        // created_by null (legacy / creator deleted): fail closed.
        $this->makeVoucher('NULL-LONG-ACC1', 'access', ['plan_id' => $longPlan->id]);
        $this->assertErrorEnvelope(
            $this->actingAs($alt2)->postJson('/api/vouchers/redeem', ['code' => 'NULL-LONG-ACC1']),
            422, 'voucher_invalid');
        $this->makeVoucher('NULL-99-DISC1', 'discount', [
            'discount_type' => 'percent', 'discount_value' => 99,
        ]);
        $this->assertErrorEnvelope($this->actingAs($alt2)->postJson('/api/orders', [
            'plan_id' => $longPlan->id, 'voucher_code' => 'NULL-99-DISC1',
        ]), 422, 'voucher_invalid');
        // Stacking null-provenance year codes stops at the horizon.
        $this->makeVoucher('NULL-YEAR-ACC1', 'access', ['plan_id' => $yearPlan->id]);
        $this->makeVoucher('NULL-YEAR-ACC2', 'access', ['plan_id' => $yearPlan->id]);
        $stacker = $this->makeUser();
        $this->actingAs($stacker)->postJson('/api/vouchers/redeem', ['code' => 'NULL-YEAR-ACC1'])
            ->assertOk();
        $this->assertErrorEnvelope(
            $this->actingAs($stacker)->postJson('/api/vouchers/redeem', ['code' => 'NULL-YEAR-ACC2']),
            422, 'voucher_invalid');

        // …unless the sticky root flag proves root origin, even
        // after created_by is nulled (root account deleted).
        $this->makeVoucher('FLAG-LONG-ACC1', 'access', [
            'plan_id' => $longPlan->id, 'minted_by_root' => true,
        ]);
        $this->actingAs($this->makeUser())
            ->postJson('/api/vouchers/redeem', ['code' => 'FLAG-LONG-ACC1'])->assertOk();
        $v = $this->mint($root, ['code' => 'ROOT-LONG-DEL1', 'type' => 'access',
            'plan_id' => $longPlan->id]);
        DB::table('vouchers')->where('id', $v['id'])
            ->update(['created_by' => null, 'updated_by' => null]);
        $this->actingAs($this->makeUser())
            ->postJson('/api/vouchers/redeem', ['code' => 'ROOT-LONG-DEL1'])->assertOk();
    }

    /**
     * Y-2 epsilon totals (<10 BDT or <1% of list) claim the
     * zero-total ledger like zero: one per user per plan, code not
     * burned on refusal, paid orders unaffected, boundaries strict.
     */
    public function test_y2_epsilon_totals_claim_zero_total_ledger(): void
    {
        $admin = $this->adminWith(['manage_vouchers', 'approve_payments']);
        $root = $this->makeUser('root');
        $student = $this->makeUser();
        $plan = $this->makePlan(500, 366);

        // 99% of 500 leaves a 5 BDT epsilon total: first order
        // claims the ledger (still pending/payable), a second
        // epsilon order for the same plan is refused, code unburned.
        foreach (['EPS-99-CODE1', 'EPS-99-CODE2'] as $code) {
            $this->mint($admin, ['code' => $code, 'type' => 'discount',
                'discount_type' => 'percent', 'discount_value' => 99,
                'plan_id' => $plan->id, 'max_redemptions' => 10, 'per_user_limit' => 1]);
        }
        $first = $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-99-CODE1',
        ])->assertCreated()->assertJsonPath('order.total_amount', 5)
            ->assertJsonPath('order.status', 'pending')->json('order');
        $this->assertDatabaseHas('free_plan_grants', [
            'user_id' => $student->id, 'plan_id' => $plan->id, 'order_id' => $first['id'],
        ]);
        $this->assertErrorEnvelope($this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-99-CODE2',
        ]), 422, 'zero_total_already_claimed');
        $other = $this->makeUser();
        $this->actingAs($other)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-99-CODE2',
        ])->assertCreated()->assertJsonPath('order.total_amount', 5);
        // A normal paid order for the same plan is unaffected.
        $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->assertJsonPath('order.total_amount', 500);

        // Cancelling the unpaid epsilon order releases the claim.
        $this->actingAs($student)
            ->postJson("/api/orders/{$first['public_code']}/cancel")->assertOk();
        $this->assertDatabaseMissing('free_plan_grants', ['order_id' => $first['id']]);
        $retry = $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-99-CODE1',
        ])->assertCreated()->assertJsonPath('order.total_amount', 5)->json('order');

        // Paying + approval grants, and the claim becomes permanent:
        // no further epsilon (or zero) order for this plan.
        $paymentId = $this->actingAs($student)
            ->postJson("/api/orders/{$retry['public_code']}/payments", [
                'method' => 'bkash', 'transaction_id' => 'TXN-EPS-1', 'amount' => 5,
            ])->assertCreated()->json('payment.id');
        $this->actingAs($admin)->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertOk()->assertJsonPath('order.status', 'approved');
        $this->mint($root, ['code' => 'EPS-ROOT-1001', 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 100, 'plan_id' => $plan->id]);
        $this->assertErrorEnvelope($this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-ROOT-1001',
        ]), 422, 'zero_total_already_claimed');

        // <1% of list even when ≥10 BDT: list 5000, promo 100,
        // fixed 60 leaves 40 (0.8% of list) — epsilon, ledger-bound.
        $promoPlan = $this->makePlan(5000, 366);
        $promoPlan->forceFill(['promo_price' => 100])->save();
        foreach (['EPS-PROMO-CD1', 'EPS-PROMO-CD2'] as $code) {
            $this->mint($admin, ['code' => $code, 'type' => 'discount',
                'discount_type' => 'fixed', 'discount_value' => 60,
                'plan_id' => $promoPlan->id, 'max_redemptions' => 10, 'per_user_limit' => 1]);
        }
        $combo = $this->makeUser();
        $this->actingAs($combo)->postJson('/api/orders', [
            'plan_id' => $promoPlan->id, 'voucher_code' => 'EPS-PROMO-CD1',
        ])->assertCreated()->assertJsonPath('order.total_amount', 40);
        $this->assertErrorEnvelope($this->actingAs($combo)->postJson('/api/orders', [
            'plan_id' => $promoPlan->id, 'voucher_code' => 'EPS-PROMO-CD2',
        ]), 422, 'zero_total_already_claimed');

        // Epsilon-priced plan itself: one claim per user per plan.
        $cheap = $this->makePlan(5, 366);
        $cheapBuyer = $this->makeUser();
        $this->actingAs($cheapBuyer)->postJson('/api/orders', ['plan_id' => $cheap->id])
            ->assertCreated()->assertJsonPath('order.total_amount', 5);
        $this->assertErrorEnvelope(
            $this->actingAs($cheapBuyer)->postJson('/api/orders', ['plan_id' => $cheap->id]),
            422, 'zero_total_already_claimed');

        // An epsilon claim held by an expired unpaid order does not
        // burn the grant (cron or not): the next epsilon order
        // takes the claim over.
        $expiring = $this->makeUser();
        $stale = $this->actingAs($expiring)->postJson('/api/orders', [
            'plan_id' => $cheap->id,
        ])->assertCreated()->json('order');
        DB::table('orders')->where('id', $stale['id'])
            ->update(['expires_at' => now()->subHour()]);
        $fresh = $this->actingAs($expiring)->postJson('/api/orders', [
            'plan_id' => $cheap->id,
        ])->assertCreated()->json('order');
        $this->assertDatabaseHas('free_plan_grants', [
            'user_id' => $expiring->id, 'plan_id' => $cheap->id, 'order_id' => $fresh['id'],
        ]);
        $this->assertDatabaseMissing('free_plan_grants', ['order_id' => $stale['id']]);

        // Strict boundaries are NOT epsilon: exactly 1% of list
        // (50 on 5000) and exactly 10 BDT on a 500 list repeat fine.
        $bigPlan = $this->makePlan(5000, 366);
        foreach (['BOUND-99-CD11', 'BOUND-99-CD22'] as $code) {
            $this->mint($admin, ['code' => $code, 'type' => 'discount',
                'discount_type' => 'percent', 'discount_value' => 99,
                'plan_id' => $bigPlan->id, 'max_redemptions' => 10, 'per_user_limit' => 1]);
        }
        $boundary = $this->makeUser();
        foreach (['BOUND-99-CD11', 'BOUND-99-CD22'] as $code) {
            $this->actingAs($boundary)->postJson('/api/orders', [
                'plan_id' => $bigPlan->id, 'voucher_code' => $code,
            ])->assertCreated()->assertJsonPath('order.total_amount', 50);
        }
        foreach (['BOUND-10-CD11', 'BOUND-10-CD22'] as $code) {
            $this->mint($admin, ['code' => $code, 'type' => 'discount',
                'discount_type' => 'fixed', 'discount_value' => 490,
                'plan_id' => $plan->id, 'max_redemptions' => 10, 'per_user_limit' => 1]);
        }
        $boundary2 = $this->makeUser();
        foreach (['BOUND-10-CD11', 'BOUND-10-CD22'] as $code) {
            $this->actingAs($boundary2)->postJson('/api/orders', [
                'plan_id' => $plan->id, 'voucher_code' => $code,
            ])->assertCreated()->assertJsonPath('order.total_amount', 10);
        }
    }

    /**
     * Y-2 approval re-check: a pre-policy epsilon order (no claim
     * row) cannot be approved once a sibling epsilon order claimed
     * the ledger; approval rolls back, payment stays submitted.
     * Epsilon orders also respect the non-root horizon.
     */
    public function test_y2_epsilon_approval_recheck_and_horizon(): void
    {
        $admin = $this->adminWith(['manage_vouchers', 'approve_payments']);
        $root = $this->makeUser('root');
        $student = $this->makeUser();
        $plan = $this->makePlan(500, 366);
        foreach (['EPS-APPR-CD11', 'EPS-APPR-CD22'] as $code) {
            $this->mint($admin, ['code' => $code, 'type' => 'discount',
                'discount_type' => 'percent', 'discount_value' => 99,
                'plan_id' => $plan->id, 'max_redemptions' => 10, 'per_user_limit' => 1]);
        }
        $first = $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-APPR-CD11',
        ])->assertCreated()->json('order');
        // Simulate a pre-policy order: no ledger row yet.
        DB::table('free_plan_grants')->where('order_id', $first['id'])->delete();
        $pay1 = $this->actingAs($student)
            ->postJson("/api/orders/{$first['public_code']}/payments", [
                'method' => 'bkash', 'transaction_id' => 'TXN-EPS-A1', 'amount' => 5,
            ])->assertCreated()->json('payment.id');
        $second = $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-APPR-CD22',
        ])->assertCreated()->json('order');
        $pay2 = $this->actingAs($student)
            ->postJson("/api/orders/{$second['public_code']}/payments", [
                'method' => 'bkash', 'transaction_id' => 'TXN-EPS-A2', 'amount' => 5,
            ])->assertCreated()->json('payment.id');
        $this->actingAs($admin)->postJson("/api/admin/payments/{$pay2}/approve")->assertOk();
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/payments/{$pay1}/approve"),
            422, 'zero_total_already_claimed');
        $this->assertDatabaseHas('payments', ['id' => $pay1, 'status' => 'submitted']);
        $this->assertDatabaseHas('orders', ['id' => $first['id'], 'status' => 'payment_submitted']);

        // Horizon: a non-root 99% epsilon order may not push expiry
        // past now+366d; a root 99% epsilon order may.
        $nearCap = $this->makeUser();
        Subscription::create([
            'user_id' => $nearCap->id, 'plan_id' => $plan->id, 'level_id' => null,
            'status' => 'active', 'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(360), 'source' => 'admin',
        ]);
        $this->mint($admin, ['code' => 'EPS-HORIZ-CD1', 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 99,
            'plan_id' => $plan->id, 'max_redemptions' => 10, 'per_user_limit' => 1]);
        $this->assertErrorEnvelope($this->actingAs($nearCap)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-HORIZ-CD1',
        ]), 422, 'voucher_invalid');
        $this->mint($root, ['code' => 'EPS-HORIZ-RT1', 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 99, 'plan_id' => $plan->id]);
        $this->actingAs($nearCap)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'EPS-HORIZ-RT1',
        ])->assertCreated()->assertJsonPath('order.total_amount', 5);
    }
}
