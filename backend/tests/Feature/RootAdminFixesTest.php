<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Permission;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Root/admin fixes: root self-review of payments with step-up,
 * per-user purchase scoping (orders q/user_id, inspector summary),
 * atomic grant-admin (preset/permissions/default, never zero
 * permissions), and PermissionSeeder root grant completeness.
 */
class RootAdminFixesTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        $this->seed(PermissionSeeder::class);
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

    /** @return list<string> sorted grant keys */
    private function grantKeys(User $user): array
    {
        $keys = $user->fresh()->permissions()->pluck('permissions.key')->all();
        sort($keys);

        return $keys;
    }

    private function auditMeta(string $action, int $subjectId): array
    {
        $log = AuditLog::query()->where('action', $action)
            ->where('subject_id', $subjectId)->orderByDesc('id')->first();
        $this->assertNotNull($log, "No audit log for {$action}");

        return is_array($log->meta) ? $log->meta : (array) json_decode((string) $log->meta, true);
    }

    // ---- 1. Root payment approval -------------------------------------------

    public function test_root_can_approve_another_users_payment(): void
    {
        $plan = $this->makePlan(500, 30);
        $root = $this->makeUser('root');
        $student = $this->makeUser();
        [, $paymentId] = $this->orderWithPayment($student, $plan, 'TXN-ROOT-OTHER');

        $this->actingAs($root)->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertOk()
            ->assertJsonPath('payment.status', 'approved')
            ->assertJsonPath('order.status', 'approved')
            ->assertJsonPath('subscription.status', 'active');

        $meta = $this->auditMeta('payment.approved', $paymentId);
        $this->assertFalse($meta['self_approved_by_root']);
    }

    public function test_root_self_approve_requires_step_up_password(): void
    {
        $plan = $this->makePlan(500, 30);
        $root = $this->makeUser('root'); // password: password1234
        [, $paymentId] = $this->orderWithPayment($root, $plan, 'TXN-ROOT-SELF');

        // Stale step-up confirmation + no password: blocked.
        $this->assertErrorEnvelope(
            $this->withSession(['auth_confirmed_at' => time() - 1000])
                ->actingAs($root)->postJson("/api/admin/payments/{$paymentId}/approve"),
            403, 'step_up_required',
        );
        // Wrong password: still blocked.
        $this->assertErrorEnvelope(
            $this->withSession(['auth_confirmed_at' => time() - 1000])
                ->actingAs($root)->postJson("/api/admin/payments/{$paymentId}/approve", [
                    'current_password' => 'not-the-password',
                ]),
            403, 'step_up_required',
        );
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'submitted']);

        // Correct step-up password: root may approve their own payment.
        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($root)->postJson("/api/admin/payments/{$paymentId}/approve", [
                'current_password' => 'password1234',
            ])->assertOk()->assertJsonPath('payment.status', 'approved');

        $meta = $this->auditMeta('payment.approved', $paymentId);
        $this->assertTrue($meta['self_approved_by_root']);
    }

    public function test_root_self_reject_requires_step_up_password(): void
    {
        $plan = $this->makePlan(500);
        $root = $this->makeUser('root');
        [, $paymentId] = $this->orderWithPayment($root, $plan, 'TXN-ROOT-SELF-REJ');

        $this->assertErrorEnvelope(
            $this->withSession(['auth_confirmed_at' => time() - 1000])
                ->actingAs($root)->postJson("/api/admin/payments/{$paymentId}/reject", [
                    'reason' => 'Test payment cleanup',
                ]),
            403, 'step_up_required',
        );

        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($root)->postJson("/api/admin/payments/{$paymentId}/reject", [
                'reason' => 'Test payment cleanup',
                'current_password' => 'password1234',
            ])->assertOk()->assertJsonPath('payment.status', 'rejected');

        $meta = $this->auditMeta('payment.rejected', $paymentId);
        $this->assertTrue($meta['self_rejected_by_root']);
    }

    public function test_non_root_self_approval_still_forbidden_even_with_password(): void
    {
        $plan = $this->makePlan(500);
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'approve_payments');
        $this->grant($admin, 'reject_payments');
        [, $paymentId] = $this->orderWithPayment($admin, $plan, 'TXN-ADMIN-SELF');

        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/payments/{$paymentId}/approve", [
                'current_password' => 'password1234',
            ]),
            403, 'self_approval_forbidden',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/payments/{$paymentId}/reject", [
                'reason' => 'Self review attempt',
                'current_password' => 'password1234',
            ]),
            403, 'self_approval_forbidden',
        );
        $this->assertDatabaseHas('payments', ['id' => $paymentId, 'status' => 'submitted']);
    }

    // ---- 2. Per-user purchase scoping ----------------------------------------

    public function test_admin_orders_q_search_and_user_id_are_scoped_to_one_user(): void
    {
        $plan = $this->makePlan(500);
        $root = $this->makeUser('root');
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        [$aliceCode] = $this->orderWithPayment($alice, $plan, 'TXN-ALICE-1');
        [$bobCode] = $this->orderWithPayment($bob, $plan, 'TXN-BOB-1');

        // Inspector style: q=email must not return everyone's orders.
        $byQ = $this->actingAs($root)->getJson('/api/admin/orders?q='.urlencode($alice->email))
            ->assertOk()->json('data');
        $this->assertSame([$aliceCode], array_column($byQ, 'public_code'));
        $this->assertSame($alice->id, $byQ[0]['user']['id']);

        $bySearch = $this->actingAs($root)->getJson('/api/admin/orders?search='.urlencode($bob->email))
            ->assertOk()->json('data');
        $this->assertSame([$bobCode], array_column($bySearch, 'public_code'));

        $byUserId = $this->actingAs($root)->getJson('/api/admin/orders?user_id='.$alice->id)
            ->assertOk()->json('data');
        $this->assertSame([$aliceCode], array_column($byUserId, 'public_code'));

        // Invalid user_id is validated, not silently ignored.
        $this->actingAs($root)->getJson('/api/admin/orders?user_id=not-a-number')
            ->assertStatus(422);
    }

    public function test_admin_payments_and_subscriptions_user_id_scoping(): void
    {
        $plan = $this->makePlan(500);
        $root = $this->makeUser('root');
        $alice = $this->makeUser();
        $bob = $this->makeUser();
        [, $alicePayment] = $this->orderWithPayment($alice, $plan, 'TXN-ALICE-PAY');
        $this->orderWithPayment($bob, $plan, 'TXN-BOB-PAY');
        $this->giveSubscription($alice, null, $plan->id);
        $this->giveSubscription($bob, null, $plan->id);

        $payments = $this->actingAs($root)->getJson('/api/admin/payments?user_id='.$alice->id)
            ->assertOk()->json('data');
        $this->assertSame([$alicePayment], array_column($payments, 'id'));
        $this->assertSame($alice->id, $payments[0]['user']['id']);

        $subs = $this->actingAs($root)->getJson('/api/admin/subscriptions?user_id='.$bob->id)
            ->assertOk()->json('data');
        $this->assertCount(1, $subs);
        $this->assertSame($bob->id, $subs[0]['user_id']);
    }

    public function test_user_inspector_purchases_summary_is_scoped(): void
    {
        $plan = $this->makePlan(500);
        $root = $this->makeUser('root');
        $alice = $this->makeUser();
        $bob = $this->makeUser();

        // Alice: one approved (500) + one submitted order/payment.
        [$aliceApprovedCode, $aliceApprovedPayment] = $this->orderWithPayment($alice, $plan, 'TXN-ALICE-APP');
        $this->actingAs($root)->postJson("/api/admin/payments/{$aliceApprovedPayment}/approve")->assertOk();
        [$alicePendingCode] = $this->orderWithPayment($alice, $plan, 'TXN-ALICE-PEND');
        // Bob: one submitted only.
        [$bobCode] = $this->orderWithPayment($bob, $plan, 'TXN-BOB-ONLY');

        $inspector = $this->actingAs($root)->getJson("/api/admin/users/{$alice->id}")
            ->assertOk()->json('inspector');
        $this->assertSame(2, $inspector['purchases']['orders_count']);
        $this->assertSame(2, $inspector['purchases']['payments_count']);
        $this->assertEqualsWithDelta(500.0, $inspector['purchases']['approved_total'], 0.001);
        $codes = array_column($inspector['orders'], 'public_code');
        sort($codes);
        $expected = [$aliceApprovedCode, $alicePendingCode];
        sort($expected);
        $this->assertSame($expected, $codes);
        $this->assertNotContains($bobCode, $codes);

        $bobInspector = $this->actingAs($root)->getJson("/api/admin/users/{$bob->id}")
            ->assertOk()->json('inspector');
        $this->assertSame(1, $bobInspector['purchases']['orders_count']);
        $this->assertSame(1, $bobInspector['purchases']['payments_count']);
        $this->assertEqualsWithDelta(0.0, $bobInspector['purchases']['approved_total'], 0.001);
    }

    // ---- 3. Atomic grant-admin ------------------------------------------------

    public function test_grant_admin_without_preset_applies_default_support_agent(): void
    {
        $root = $this->makeUser('root');
        $student = $this->makeUser();

        $response = $this->actingAs($root)->patchJson("/api/admin/users/{$student->id}", [
            'role' => 'admin',
        ])->assertOk()->assertJsonPath('user.role', 'admin');

        $expected = ['manage_students', 'manage_support', 'view_analytics'];
        $this->assertSame($expected, $this->grantKeys($student));
        $responsePermissions = $response->json('user.permissions');
        sort($responsePermissions);
        $this->assertSame($expected, $responsePermissions);

        $meta = $this->auditMeta('user.updated', $student->id);
        $this->assertSame('support_agent', $meta['preset']);
        $this->assertTrue($meta['default_preset_applied']);
    }

    public function test_existing_zero_grant_admin_reasserted_as_admin_gets_default(): void
    {
        $root = $this->makeUser('root');
        $admin = $this->makeUser('admin'); // zero grants: the trap state
        $this->assertSame([], $this->grantKeys($admin));

        $this->actingAs($root)->patchJson("/api/admin/users/{$admin->id}", ['role' => 'admin'])
            ->assertOk();
        $this->assertSame(['manage_students', 'manage_support', 'view_analytics'], $this->grantKeys($admin));
    }

    public function test_grant_admin_with_chosen_preset_and_with_permissions(): void
    {
        $root = $this->makeUser('root');

        $byPreset = $this->makeUser();
        $this->actingAs($root)->patchJson("/api/admin/users/{$byPreset->id}", [
            'role' => 'admin', 'preset' => 'exam_manager',
        ])->assertOk();
        $this->assertSame(
            ['manage_exams', 'manage_questions', 'manage_results', 'view_analytics', 'view_results'],
            $this->grantKeys($byPreset),
        );
        $meta = $this->auditMeta('user.updated', $byPreset->id);
        $this->assertSame('exam_manager', $meta['preset']);
        $this->assertFalse($meta['default_preset_applied']);

        $byPermissions = $this->makeUser();
        $this->actingAs($root)->patchJson("/api/admin/users/{$byPermissions->id}", [
            'role' => 'admin', 'permissions' => ['view_orders', 'view_results'],
        ])->assertOk();
        $this->assertSame(['view_orders', 'view_results'], $this->grantKeys($byPermissions));

        // Unknown preset / permission: rejected atomically, still student.
        $victim = $this->makeUser();
        $this->assertErrorEnvelope(
            $this->actingAs($root)->patchJson("/api/admin/users/{$victim->id}", [
                'role' => 'admin', 'preset' => 'no_such_preset',
            ]),
            422, 'unknown_preset',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($root)->patchJson("/api/admin/users/{$victim->id}", [
                'role' => 'admin', 'permissions' => ['no_such_permission'],
            ]),
            422, 'unknown_permission',
        );
        $this->assertSame('student', $victim->fresh()->role);
        $this->assertSame([], $this->grantKeys($victim));
    }

    public function test_users_store_admin_gets_default_or_chosen_grants(): void
    {
        $root = $this->makeUser('root');

        $created = $this->actingAs($root)->postJson('/api/admin/users', [
            'name' => 'Default Admin',
            'email' => 'default-admin-'.Str::lower(Str::random(8)).'@example.com',
            'role' => 'admin',
        ])->assertCreated()->json('user');
        $this->assertSame(
            ['manage_students', 'manage_support', 'view_analytics'],
            $this->grantKeys(User::findOrFail($created['id'])),
        );
        $meta = $this->auditMeta('user.created', $created['id']);
        $this->assertSame('support_agent', $meta['preset']);
        $this->assertTrue($meta['default_preset_applied']);

        $readOnly = $this->actingAs($root)->postJson('/api/admin/users', [
            'name' => 'Read Only Admin',
            'email' => 'readonly-admin-'.Str::lower(Str::random(8)).'@example.com',
            'role' => 'admin',
            'preset' => 'read_only',
        ])->assertCreated()->json('user');
        $this->assertSame(
            ['view_analytics', 'view_audit_logs', 'view_orders', 'view_results'],
            $this->grantKeys(User::findOrFail($readOnly['id'])),
        );

        // Permissions for a student are rejected, nothing created.
        $email = 'student-grant-'.Str::lower(Str::random(8)).'@example.com';
        $this->assertErrorEnvelope(
            $this->actingAs($root)->postJson('/api/admin/users', [
                'name' => 'Student Grant', 'email' => $email,
                'role' => 'student', 'permissions' => ['view_orders'],
            ]),
            422, 'permissions_require_admin',
        );
        $this->assertDatabaseMissing('users', ['email' => $email]);
    }

    public function test_non_root_cannot_grant_sensitive_or_unheld_permissions(): void
    {
        $actor = $this->makeUser('admin');
        foreach (['manage_admins', 'manage_students', 'manage_support'] as $key) {
            $this->grant($actor, $key);
        }

        // Sensitive key: root-only even though the actor promotes.
        $a = $this->makeUser();
        $this->actingAs($actor)->patchJson("/api/admin/users/{$a->id}", [
            'role' => 'admin', 'permissions' => ['approve_payments'],
        ])->assertForbidden();
        $this->assertSame('student', $a->fresh()->role);

        // Unheld non-sensitive key.
        $b = $this->makeUser();
        $this->actingAs($actor)->patchJson("/api/admin/users/{$b->id}", [
            'role' => 'admin', 'permissions' => ['manage_questions'],
        ])->assertForbidden();
        $this->assertSame('student', $b->fresh()->role);

        // Preset containing sensitive keys (finance) and a preset with
        // an unheld key (support_agent needs view_analytics here).
        $c = $this->makeUser();
        $this->actingAs($actor)->patchJson("/api/admin/users/{$c->id}", [
            'role' => 'admin', 'preset' => 'finance',
        ])->assertForbidden();
        $this->actingAs($actor)->patchJson("/api/admin/users/{$c->id}", [
            'role' => 'admin', 'preset' => 'support_agent',
        ])->assertForbidden();
        $this->assertSame('student', $c->fresh()->role);

        // Held non-sensitive key: allowed.
        $d = $this->makeUser();
        $this->actingAs($actor)->patchJson("/api/admin/users/{$d->id}", [
            'role' => 'admin', 'permissions' => ['manage_support'],
        ])->assertOk();
        $this->assertSame(['manage_support'], $this->grantKeys($d));

        // No explicit choice: system default preset still applies, so
        // a manage_admins-only promoter never creates a zero admin.
        $e = $this->makeUser();
        $this->actingAs($actor)->patchJson("/api/admin/users/{$e->id}", ['role' => 'admin'])
            ->assertOk();
        $this->assertSame(['manage_students', 'manage_support', 'view_analytics'], $this->grantKeys($e));
    }

    public function test_demote_admin_to_student_clears_grants_and_sessions(): void
    {
        $root = $this->makeUser('root');
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_support');
        $this->grant($admin, 'view_orders');
        DB::table('sessions')->insert([
            'id' => 'demote-session', 'user_id' => $admin->id,
            'payload' => 'x', 'last_activity' => time(),
        ]);

        $this->actingAs($root)->patchJson("/api/admin/users/{$admin->id}", ['role' => 'student'])
            ->assertOk()->assertJsonPath('user.role', 'student');

        $this->assertSame([], $this->grantKeys($admin));
        $this->assertDatabaseMissing('sessions', ['user_id' => $admin->id]);
    }

    public function test_presets_include_full_admin_and_read_only(): void
    {
        $root = $this->makeUser('root');
        $presets = $this->actingAs($root)->getJson('/api/admin/permission-presets')
            ->assertOk()->json('data');

        $this->assertCount(31, $presets['full_admin']['permissions']);
        $this->assertContains('manage_results', $presets['full_admin']['permissions']);
        $seeded = Permission::query()->pluck('key')->all();
        sort($seeded);
        $full = $presets['full_admin']['permissions'];
        sort($full);
        $this->assertSame($seeded, $full);
        $this->assertSame(
            ['view_analytics', 'view_orders', 'view_results', 'view_audit_logs'],
            $presets['read_only']['permissions'],
        );
        $this->assertSame(
            ['manage_support', 'manage_students', 'view_analytics'],
            $presets['support_agent']['permissions'],
        );

        // Root can apply full_admin; a non-root cannot (sensitive keys).
        $target = $this->makeUser('admin');
        $this->actingAs($root)->postJson("/api/admin/users/{$target->id}/permission-preset", [
            'preset' => 'full_admin',
        ])->assertOk();
        $this->assertCount(31, $this->grantKeys($target));

        $actor = $this->makeUser('admin');
        $this->grant($actor, 'manage_permissions');
        $other = $this->makeUser('admin');
        $this->actingAs($actor)->postJson("/api/admin/users/{$other->id}/permission-preset", [
            'preset' => 'full_admin',
        ])->assertForbidden();
        $this->assertSame([], $this->grantKeys($other));
    }

    // ---- 4. PermissionSeeder root completeness --------------------------------

    public function test_permission_seeder_syncs_all_permissions_to_roots_idempotently(): void
    {
        $root = $this->makeUser('root');
        $root2 = $this->makeUser('root');
        $this->assertSame([], $this->grantKeys($root));

        $this->seed(PermissionSeeder::class);
        $this->seed(PermissionSeeder::class);

        $this->assertSame(31, Permission::query()->count());
        foreach ([$root, $root2] as $r) {
            $keys = $this->grantKeys($r);
            $this->assertCount(31, $keys);
            $this->assertContains('manage_results', $keys);
            $this->assertSame(
                31,
                DB::table('admin_permission_grants')->where('user_id', $r->id)->count(),
            );
        }
    }

    public function test_demoting_root_to_admin_resets_grants_to_default_preset(): void
    {
        $root = $this->makeUser('root');
        $root2 = $this->makeUser('root');
        $this->seed(PermissionSeeder::class);
        $this->assertCount(31, $this->grantKeys($root2));

        // A demoted root must not silently keep all 31 grant rows.
        $this->actingAs($root)->patchJson("/api/admin/users/{$root2->id}", ['role' => 'admin'])
            ->assertOk()->assertJsonPath('user.role', 'admin');
        $this->assertSame(
            ['manage_students', 'manage_support', 'view_analytics'],
            $this->grantKeys($root2),
        );
    }
}
