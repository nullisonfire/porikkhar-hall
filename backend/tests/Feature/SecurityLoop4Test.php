<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\SecurityController;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Security fix loop 4: probe-as-proof tests for verify4 X-1 (voucher
 * minting step-up/audit/bounds), X-2 (root session revoke), the
 * zero-total combo residual, and the manage_admins-only promote nit.
 * Each test replays the verifier's bypass shape.
 */
class SecurityLoop4Test extends TestCase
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

    private function auditMeta(string $action): array
    {
        return json_decode((string) DB::table('audit_logs')
            ->where('action', $action)->orderByDesc('id')->value('meta'), true) ?? [];
    }

    /** X-1 P1/P1b: access/fixed minting is bounded, capped, audited. */
    public function test_x1_voucher_minting_bounds_and_full_audit(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $root = $this->makeUser('root');
        $alt = $this->makeUser();
        $longPlan = $this->makePlan(5000, 1825);
        $yearPlan = $this->makePlan(5000, 366);

        // P1: batch access codes for a 1825d plan — now forbidden.
        $this->actingAs($admin)->postJson('/api/admin/vouchers/batch', [
            'count' => 3, 'type' => 'access', 'plan_id' => $longPlan->id,
        ])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'access', 'plan_id' => $longPlan->id,
            'max_redemptions' => 3, 'per_user_limit' => 1,
        ])->assertForbidden();
        // Access to a free/epsilon plan is root-only too (price sanity).
        $epsilon = $this->makePlan(5, 366);
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'access', 'plan_id' => $epsilon->id,
            'max_redemptions' => 3, 'per_user_limit' => 1,
        ])->assertForbidden();

        // P1b: fixed=999999, allowed_email=alt, unlimited — forbidden
        // on every axis (caps mandatory, fixed capped).
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 999999, 'allowed_email' => $alt->email,
        ])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 999999, 'allowed_email' => $alt->email,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertForbidden();
        // Fixed == plan price (100% equivalent) and unscoped fixed
        // without a min-order floor are likewise root-only.
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 5000, 'plan_id' => $yearPlan->id,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertForbidden();
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 100,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertForbidden();
        // Deep discount on a >366d plan is root-only, scoped or not
        // (unscoped is caught at order time below).
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 99, 'plan_id' => $longPlan->id,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertForbidden();

        // Finite caps are mandatory and bounded for non-root store.
        foreach ([
            ['type' => 'access', 'plan_id' => $yearPlan->id],
            ['type' => 'access', 'plan_id' => $yearPlan->id, 'max_redemptions' => 5],
            ['type' => 'access', 'plan_id' => $yearPlan->id, 'per_user_limit' => 1],
            ['type' => 'access', 'plan_id' => $yearPlan->id,
                'max_redemptions' => 100000, 'per_user_limit' => 1],
            ['type' => 'access', 'plan_id' => $yearPlan->id,
                'max_redemptions' => 5, 'per_user_limit' => 100],
        ] as $shape) {
            $this->actingAs($admin)->postJson('/api/admin/vouchers', $shape)
                ->assertForbidden();
        }
        // Batch count cap for non-root.
        $this->actingAs($admin)->postJson('/api/admin/vouchers/batch', [
            'count' => 200, 'type' => 'access', 'plan_id' => $yearPlan->id,
        ])->assertForbidden();

        // A legitimate bounded mint works and is fully audited.
        $created = $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'code' => 'BOUNDED-FIXED-1', 'type' => 'discount',
            'discount_type' => 'fixed', 'discount_value' => 1000,
            'plan_id' => $yearPlan->id, 'allowed_email' => $alt->email,
            'max_redemptions' => 10, 'per_user_limit' => 1,
            'starts_at' => now()->toIso8601String(),
            'expires_at' => now()->addDays(30)->toIso8601String(),
        ])->assertCreated();
        $meta = $this->auditMeta('voucher.created');
        $this->assertSame('discount', $meta['type']);
        $this->assertSame('fixed', $meta['discount_type']);
        $this->assertEquals(1000, $meta['discount_value']);
        $this->assertSame($yearPlan->id, $meta['plan_id']);
        $this->assertSame($alt->email, $meta['allowed_email']);
        $this->assertSame(10, $meta['max_redemptions']);
        $this->assertSame(1, $meta['per_user_limit']);
        $this->assertNotEmpty($meta['starts_at']);
        $this->assertNotEmpty($meta['expires_at']);
        $this->assertSame(1, $meta['count']);

        // Batch mint: full-economics audit incl. count and ids.
        $batch = $this->actingAs($admin)->postJson('/api/admin/vouchers/batch', [
            'count' => 3, 'type' => 'access', 'plan_id' => $yearPlan->id,
            'expires_at' => now()->addDays(30)->toIso8601String(),
        ])->assertCreated();
        $this->assertCount(3, $batch->json('codes'));
        $meta = $this->auditMeta('voucher.batch_created');
        $this->assertSame(3, $meta['count']);
        $this->assertSame('access', $meta['type']);
        $this->assertSame($yearPlan->id, $meta['plan_id']);
        $this->assertSame(1, $meta['max_redemptions']);
        $this->assertSame(1, $meta['per_user_limit']);
        $this->assertNotEmpty($meta['expires_at']);
        $this->assertCount(3, $meta['voucher_ids']);

        // Root keeps the scholarship path: access for the long plan,
        // unlimited caps, price-zeroing fixed.
        $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'type' => 'access', 'plan_id' => $longPlan->id,
        ])->assertCreated();
        $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 999999, 'allowed_email' => $alt->email,
        ])->assertCreated();
    }

    /** X-1: minting needs step-up when the session confirmation is stale. */
    public function test_x1_voucher_minting_requires_step_up(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $plan = $this->makePlan(5000, 366);
        $payload = ['type' => 'access', 'plan_id' => $plan->id,
            'max_redemptions' => 5, 'per_user_limit' => 1];

        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($admin)->postJson('/api/admin/vouchers', $payload)
            ->assertForbidden()->assertJsonPath('error.code', 'step_up_required');
        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($admin)->postJson('/api/admin/vouchers/batch',
                ['count' => 2, 'type' => 'access', 'plan_id' => $plan->id])
            ->assertForbidden()->assertJsonPath('error.code', 'step_up_required');
        // Correct current_password satisfies step-up.
        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($admin)->postJson('/api/admin/vouchers',
                array_merge($payload, ['current_password' => 'password1234']))
            ->assertCreated();
    }

    /** X-1: edits cannot launder a capped voucher into an uncapped one. */
    public function test_x1_voucher_update_cannot_widen_past_caps(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $plan = $this->makePlan(5000, 366);
        $voucher = $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 100, 'plan_id' => $plan->id,
            'max_redemptions' => 5, 'per_user_limit' => 1,
        ])->assertCreated()->json('voucher');

        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['discount_value' => 99999])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['max_redemptions' => null])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['max_redemptions' => 100000])->assertForbidden();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['per_user_limit' => 100])->assertForbidden();
        // Bounded widening and deactivation still work.
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['discount_value' => 1000, 'max_redemptions' => 50])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$voucher['id']}",
            ['is_active' => false])->assertOk();

        // Reactivating a root-minted 100% voucher is root-only;
        // deactivating one stays allowed for staff.
        $root = $this->makeUser('root');
        $rootVoucher = $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 100, 'is_active' => false,
        ])->assertCreated()->json('voucher');
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$rootVoucher['id']}",
            ['is_active' => true])->assertForbidden();
        $this->actingAs($root)->patchJson("/api/admin/vouchers/{$rootVoucher['id']}",
            ['is_active' => true])->assertOk();
        $this->actingAs($admin)->patchJson("/api/admin/vouchers/{$rootVoucher['id']}",
            ['is_active' => false])->assertOk();
    }

    /**
     * X-1 redemption side: pre-policy / unscoped vouchers cannot buy
     * past the 366d horizon, and stacked access codes stop at it.
     */
    public function test_x1_redemption_horizon_for_non_root_vouchers(): void
    {
        $admin = $this->adminWith(['manage_vouchers']);
        $alt = $this->makeUser();
        $longPlan = $this->makePlan(5000, 1825);
        $yearPlan = $this->makePlan(5000, 366);

        // Unscoped 99% minted by non-root cannot zero-ish a long plan.
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'code' => 'UNSCOPED-99-1', 'type' => 'discount',
            'discount_type' => 'percent', 'discount_value' => 99,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertCreated();
        $this->assertErrorEnvelope($this->actingAs($alt)->postJson('/api/orders', [
            'plan_id' => $longPlan->id, 'voucher_code' => 'UNSCOPED-99-1',
        ]), 422, 'voucher_invalid');
        // …but still works on a ≤366d plan (documented residual).
        $this->actingAs($alt)->postJson('/api/orders', [
            'plan_id' => $yearPlan->id, 'voucher_code' => 'UNSCOPED-99-1',
        ])->assertCreated()->assertJsonPath('order.total_amount', 50);

        // Stacked access codes: first 366d grant lands, second would
        // push past now+366d and is refused without burning the code.
        $codes = $this->actingAs($admin)->postJson('/api/admin/vouchers/batch', [
            'count' => 3, 'type' => 'access', 'plan_id' => $yearPlan->id,
        ])->assertCreated()->json('codes');
        $alt2 = $this->makeUser();
        $this->actingAs($alt2)->postJson('/api/vouchers/redeem', ['code' => $codes[0]])
            ->assertOk();
        $this->assertErrorEnvelope(
            $this->actingAs($alt2)->postJson('/api/vouchers/redeem', ['code' => $codes[1]]),
            422, 'voucher_invalid');
        $expiry = DB::table('subscriptions')->where('user_id', $alt2->id)->max('expires_at');
        $this->assertLessThanOrEqual(now()->addDays(367)->timestamp, strtotime((string) $expiry));
        // The refused code still works for someone else.
        $alt3 = $this->makeUser();
        $this->actingAs($alt3)->postJson('/api/vouchers/redeem', ['code' => $codes[1]])
            ->assertOk();
    }

    /** Combo residual: zero-total orders claim a per-user+plan ledger. */
    public function test_zero_total_ledger_blocks_repeat_free_grants(): void
    {
        $root = $this->makeUser('root');
        $student = $this->makeUser();
        $plan = $this->makePlan(5000, 366);

        // Root 100% voucher: first zero-total order grants, a second
        // fresh code for the same plan/user is ledger-blocked.
        foreach (['ROOT-FREE-1', 'ROOT-FREE-2'] as $code) {
            $this->actingAs($root)->postJson('/api/admin/vouchers', [
                'code' => $code, 'type' => 'discount',
                'discount_type' => 'percent', 'discount_value' => 100,
                'plan_id' => $plan->id,
            ])->assertCreated();
        }
        $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'ROOT-FREE-1',
        ])->assertCreated()->assertJsonPath('order.total_amount', 0)
            ->assertJsonPath('order.status', 'approved');
        $this->assertErrorEnvelope($this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'ROOT-FREE-2',
        ]), 422, 'zero_total_already_claimed');
        // Code not burned: another student can still use it.
        $other = $this->makeUser();
        $this->actingAs($other)->postJson('/api/orders', [
            'plan_id' => $plan->id, 'voucher_code' => 'ROOT-FREE-2',
        ])->assertCreated()->assertJsonPath('order.total_amount', 0);

        // Epsilon combo (verify4 P3): cheap plan + fixed = price.
        // Non-root fixed is capped below the price, so the total can
        // no longer reach zero; a root fixed voucher zeroes once only.
        $admin = $this->adminWith(['manage_vouchers']);
        $cheap = $this->makePlan(37, 366);
        $this->actingAs($admin)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'fixed',
            'discount_value' => 37, 'plan_id' => $cheap->id,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertForbidden();
        foreach (['ROOT-FIXED-37A', 'ROOT-FIXED-37B'] as $code) {
            $this->actingAs($root)->postJson('/api/admin/vouchers', [
                'code' => $code, 'type' => 'discount',
                'discount_type' => 'fixed', 'discount_value' => 37,
                'plan_id' => $cheap->id,
            ])->assertCreated();
        }
        $combo = $this->makeUser();
        $this->actingAs($combo)->postJson('/api/orders', [
            'plan_id' => $cheap->id, 'voucher_code' => 'ROOT-FIXED-37A',
        ])->assertCreated()->assertJsonPath('order.total_amount', 0);
        $this->assertErrorEnvelope($this->actingAs($combo)->postJson('/api/orders', [
            'plan_id' => $cheap->id, 'voucher_code' => 'ROOT-FIXED-37B',
        ]), 422, 'zero_total_already_claimed');

        // Paid orders are unaffected by the ledger.
        $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan->id])
            ->assertCreated()->assertJsonPath('order.status', 'pending');
    }

    /** X-2: manage_security cannot list or revoke root sessions. */
    public function test_x2_root_sessions_are_root_only(): void
    {
        $root = $this->makeUser('root');
        $student = $this->makeUser();
        $security = $this->adminWith(['manage_security']);
        foreach ([$root, $student] as $u) {
            DB::table('sessions')->insert([
                'id' => 'sess-'.$u->id.'-'.str_repeat('a', 20),
                'user_id' => $u->id,
                'ip_address' => '127.0.0.1',
                'user_agent' => 'test',
                'payload' => '',
                'last_activity' => time(),
            ]);
        }
        $rootFingerprint = SecurityController::sessionFingerprint('sess-'.$root->id.'-'.str_repeat('a', 20));
        $studentFingerprint = SecurityController::sessionFingerprint('sess-'.$student->id.'-'.str_repeat('a', 20));

        // Listing hides root fingerprints from non-root, even filtered.
        $list = $this->actingAs($security)
            ->getJson('/api/admin/security/sessions?user_id='.$root->id)->assertOk();
        $this->assertSame([], $list->json('data'));
        $list = $this->actingAs($security)->getJson('/api/admin/security/sessions')->assertOk();
        $this->assertStringNotContainsString($rootFingerprint, $list->getContent());
        $this->assertStringContainsString($studentFingerprint, $list->getContent());

        // Direct revoke of the root fingerprint is forbidden and the
        // session survives; student revoke still works.
        $this->actingAs($security)
            ->deleteJson('/api/admin/security/sessions/'.$rootFingerprint)
            ->assertForbidden();
        $this->assertDatabaseHas('sessions', ['user_id' => $root->id]);
        $this->actingAs($security)
            ->deleteJson('/api/admin/security/sessions/'.$studentFingerprint)
            ->assertOk();
        $this->assertDatabaseMissing('sessions', ['user_id' => $student->id]);

        // Root can still see and revoke root sessions.
        $list = $this->actingAs($root)
            ->getJson('/api/admin/security/sessions?user_id='.$root->id)->assertOk();
        $this->assertStringContainsString($rootFingerprint, $list->getContent());
        $this->actingAs($root)
            ->deleteJson('/api/admin/security/sessions/'.$rootFingerprint)
            ->assertOk();
    }

    /** Nit: manage_admins-only admin can promote; manage_students cannot. */
    public function test_manage_admins_only_can_promote(): void
    {
        $promoter = $this->adminWith(['manage_admins']);
        $student = $this->makeUser();
        $this->actingAs($promoter)->patchJson('/api/admin/users/'.$student->id,
            ['role' => 'admin'])->assertOk()
            ->assertJsonPath('user.role', 'admin');

        $studentsOnly = $this->adminWith(['manage_students']);
        $student2 = $this->makeUser();
        $this->actingAs($studentsOnly)->patchJson('/api/admin/users/'.$student2->id,
            ['role' => 'admin'])->assertForbidden();
        // Profile edits still work for manage_students.
        $this->actingAs($studentsOnly)->patchJson('/api/admin/users/'.$student2->id,
            ['name' => 'Renamed Student'])->assertOk();

        // Neither permission: route gate still 403s.
        $nobody = $this->adminWith(['manage_vouchers']);
        $this->actingAs($nobody)->patchJson('/api/admin/users/'.$student2->id,
            ['name' => 'Nope Nope'])->assertForbidden();
    }
}
