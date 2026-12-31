<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\LearningController;
use App\Models\Level;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use App\Models\User;
use App\Services\OrderService;
use App\Support\Entitlement;
use App\Support\PlanScope;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Multi-level / track plan scopes: SSC General+Science style plans,
 * whole-track plans, union entitlement, legacy single/all rows,
 * custom grants, voucher scope, import scope, extension matching.
 */
class PlanScopeTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    private Track $ssc;

    private Track $hsc;

    /** @var array<string, Level> */
    private array $levels = [];

    /** @var array<string, int> level key => subscription question id */
    private array $questions = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        $this->seed(PermissionSeeder::class);

        $this->ssc = $this->makeTrack('SSC', 'ssc');
        $this->hsc = $this->makeTrack('HSC', 'hsc');
        foreach ([
            'ssc_general' => [$this->ssc, 'SSC General', 'ssc-general'],
            'ssc_science' => [$this->ssc, 'SSC Science', 'ssc-science'],
            'ssc_humanities' => [$this->ssc, 'SSC Humanities', 'ssc-humanities'],
            'hsc_general' => [$this->hsc, 'HSC General', 'hsc-general'],
            'hsc_science' => [$this->hsc, 'HSC Science', 'hsc-science'],
        ] as $key => [$track, $name, $slug]) {
            $level = $this->makeLevel($track, $name, $slug);
            $this->levels[$key] = $level;
            $subject = Subject::create([
                'level_id' => $level->id, 'name_en' => $name.' Subject', 'name_bn' => 'বিষয়',
                'slug' => $slug.'-subject', 'sort_order' => 0, 'is_active' => true,
            ]);
            ['question' => $q] = $this->makeQuestion($subject, ['access_scope' => 'subscription']);
            $this->questions[$key] = (int) $q->id;
        }
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    private function makeTrack(string $name, string $slug): Track
    {
        return Track::create([
            'name_en' => $name, 'name_bn' => $name, 'slug' => $slug,
            'sort_order' => 0, 'is_active' => true,
        ]);
    }

    private function makeLevel(Track $track, string $name, string $slug): Level
    {
        return Level::create([
            'track_id' => $track->id, 'name_en' => $name, 'name_bn' => $name,
            'slug' => $slug, 'sort_order' => 0, 'is_free' => false, 'is_active' => true,
        ]);
    }

    private function adminWith(string ...$keys): User
    {
        $admin = $this->makeUser('admin');
        foreach ($keys as $key) {
            $this->grant($admin, $key);
        }

        return $admin;
    }

    /** @param list<string> $levelKeys */
    private function scopedPlan(array $scope, float $price = 500, int $days = 30): SubscriptionPlan
    {
        $plan = SubscriptionPlan::create(array_merge(PlanScope::columns($scope), [
            'name_en' => 'Plan '.Str::random(6), 'name_bn' => 'প্ল্যান',
            'slug' => 'plan-'.Str::lower(Str::random(8)),
            'price' => $price, 'duration_days' => $days,
            'is_active' => true, 'sort_order' => 0,
        ]));
        PlanScope::syncPivot($plan, $scope);

        return $plan->refresh();
    }

    /** @return list<int> entitled subscription question ids for the user */
    private function entitledQuestionIds(User $user): array
    {
        return LearningController::entitledQuestions((int) $user->id)
            ->whereIn('questions.id', array_values($this->questions))
            ->pluck('questions.id')->map(fn ($id) => (int) $id)->all();
    }

    /** @param list<string> $keys */
    private function assertEntitled(User $user, array $keys): void
    {
        $expected = array_map(fn (string $k) => $this->questions[$k], $keys);
        sort($expected);
        $actual = $this->entitledQuestionIds($user);
        sort($actual);
        $this->assertSame($expected, $actual);
    }

    public function test_multi_level_plan_covers_general_and_science_not_humanities(): void
    {
        $admin = $this->adminWith('manage_plans', 'approve_payments');
        $general = $this->levels['ssc_general'];
        $science = $this->levels['ssc_science'];

        $plan = $this->actingAs($admin)->postJson('/api/admin/plans', [
            'name_en' => 'SSC General + Science', 'name_bn' => 'এসএসসি সাধারণ + বিজ্ঞান',
            'price' => 500, 'duration_days' => 30,
            'scope_type' => 'levels', 'level_ids' => [$science->id, $general->id],
        ])->assertCreated()
            ->assertJsonPath('plan.scope_type', 'levels')
            ->assertJsonPath('plan.track_id', null)
            ->assertJsonPath('plan.level_id', null)
            ->json('plan');
        $this->assertSame([$general->id, $science->id], collect($plan['level_ids'])->sort()->values()->all());
        $this->assertSame(['SSC General', 'SSC Science'],
            collect($plan['levels'])->pluck('name_en')->sort()->values()->all());
        $this->assertSame('SSC', $plan['levels'][0]['track']['name_en']);
        $this->assertDatabaseHas('plan_levels', ['plan_id' => $plan['id'], 'level_id' => $general->id]);
        $this->assertDatabaseHas('plan_levels', ['plan_id' => $plan['id'], 'level_id' => $science->id]);

        // Public catalog carries the same scope fields.
        $catalogPlan = collect($this->getJson('/api/catalog/plans')->assertOk()->json('data'))
            ->firstWhere('id', $plan['id']);
        $this->assertSame('levels', $catalogPlan['scope_type']);
        $this->assertCount(2, $catalogPlan['levels']);

        // Buy it: order snapshot freezes the scope, so editing the
        // plan afterwards must not change what approval grants.
        $student = $this->makeUser();
        $code = $this->actingAs($student)->postJson('/api/orders', ['plan_id' => $plan['id']])
            ->assertCreated()->json('order.public_code');
        $this->actingAs($admin)->patchJson("/api/admin/plans/{$plan['id']}", [
            'scope_type' => 'levels', 'level_ids' => [$this->levels['ssc_humanities']->id],
        ])->assertOk()->assertJsonPath('plan.level_id', $this->levels['ssc_humanities']->id);

        $paymentId = $this->actingAs($student)->postJson("/api/orders/{$code}/payments", [
            'method' => 'bkash', 'transaction_id' => 'TXN-SCOPE-1', 'amount' => 500,
        ])->assertCreated()->json('payment.id');
        $this->actingAs($admin)->postJson("/api/admin/payments/{$paymentId}/approve")
            ->assertOk();

        $this->assertEntitled($student, ['ssc_general', 'ssc_science']);
        $sub = Subscription::query()->where('user_id', $student->id)->firstOrFail();
        $this->assertSame('levels', $sub->scope_type);
        $this->assertNull($sub->level_id);
        $this->assertSame(
            [$general->id, $science->id],
            DB::table('subscription_levels')->where('subscription_id', $sub->id)
                ->pluck('level_id')->map(fn ($id) => (int) $id)->sort()->values()->all());

        // Catalog tree unlocked flags agree with entitlement.
        $tree = $this->actingAs($student)->getJson('/api/catalog/tree')->assertOk()->json('data');
        $unlocked = [];
        foreach ($tree as $track) {
            foreach ($track['levels'] as $level) {
                $unlocked[$level['slug']] = $level['unlocked'];
            }
        }
        $this->assertTrue($unlocked['ssc-general']);
        $this->assertTrue($unlocked['ssc-science']);
        $this->assertFalse($unlocked['ssc-humanities']);
        $this->assertFalse($unlocked['hsc-general']);

        // Eligible/locked counts agree too.
        $this->actingAs($student)->getJson('/api/exams/eligible-count')
            ->assertOk()->assertJsonPath('eligible_count', 2)->assertJsonPath('locked_count', 3);
    }

    public function test_track_plan_covers_all_track_levels_including_new_ones(): void
    {
        $plan = $this->scopedPlan(PlanScope::make('track', (int) $this->ssc->id));
        $student = $this->makeUser();
        $admin = $this->adminWith('manage_subscriptions');

        $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'plan_id' => $plan->id,
        ])->assertCreated()
            ->assertJsonPath('subscription.scope_type', 'track')
            ->assertJsonPath('subscription.track_id', $this->ssc->id)
            ->assertJsonPath('subscription.track.name_en', 'SSC')
            ->assertJsonPath('subscription.level_id', null);

        $this->assertEntitled($student, ['ssc_general', 'ssc_science', 'ssc_humanities']);

        // A level added to the track later is covered dynamically.
        $commerce = $this->makeLevel($this->ssc, 'SSC Commerce', 'ssc-commerce');
        $subject = Subject::create([
            'level_id' => $commerce->id, 'name_en' => 'Commerce Subject', 'name_bn' => 'বিষয়',
            'slug' => 'ssc-commerce-subject', 'sort_order' => 0, 'is_active' => true,
        ]);
        ['question' => $q] = $this->makeQuestion($subject, ['access_scope' => 'subscription']);
        $this->assertContains((int) $q->id, LearningController::entitledQuestions((int) $student->id)
            ->pluck('questions.id')->map(fn ($id) => (int) $id)->all());
        $this->assertTrue(Entitlement::coversLevel((int) $student->id, (int) $commerce->id));
        $this->assertFalse(Entitlement::coversLevel((int) $student->id, (int) $this->levels['hsc_general']->id));
    }

    public function test_multiple_subscriptions_union_and_legacy_rows(): void
    {
        $student = $this->makeUser();
        // Legacy single-level row (level_id only, no scope_type).
        $this->giveSubscription($student, (int) $this->levels['ssc_general']->id);
        // Track-scope row for HSC.
        DB::transaction(fn () => OrderService::grantSubscription(
            (int) $student->id, null, null, 30, 'admin',
            PlanScope::make('track', (int) $this->hsc->id)));

        $covered = Entitlement::covered((int) $student->id);
        $this->assertFalse($covered['all']);
        $this->assertEntitled($student, ['ssc_general', 'hsc_general', 'hsc_science']);

        // Legacy all-levels row (level_id null) covers everything.
        $allStudent = $this->makeUser();
        $this->giveSubscription($allStudent, null);
        $this->assertTrue(Entitlement::covered((int) $allStudent->id)['all']);
        $this->assertEntitled($allStudent,
            ['ssc_general', 'ssc_science', 'ssc_humanities', 'hsc_general', 'hsc_science']);

        // Legacy plan (level_id only) serializes as single-level scope.
        $legacyPlan = $this->makePlan(500, 30, (int) $this->levels['ssc_science']->id);
        $catalogPlan = collect($this->getJson('/api/catalog/plans')->assertOk()->json('data'))
            ->firstWhere('id', $legacyPlan->id);
        $this->assertSame('levels', $catalogPlan['scope_type']);
        $this->assertSame([$this->levels['ssc_science']->id], $catalogPlan['level_ids']);
        $this->assertSame($this->levels['ssc_science']->id, $catalogPlan['level_id']);
        $this->assertSame('SSC Science', $catalogPlan['level']['name_en']);
    }

    public function test_admin_grant_custom_levels_and_scope_validation(): void
    {
        $admin = $this->adminWith('manage_subscriptions');
        $student = $this->makeUser();

        $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id,
            'scope_type' => 'levels',
            'level_ids' => [$this->levels['ssc_general']->id, $this->levels['ssc_science']->id],
            'expires_at' => now()->addDays(45)->toIso8601String(),
        ])->assertCreated()
            ->assertJsonPath('subscription.scope_type', 'levels')
            ->assertJsonPath('subscription.plan_id', null);
        $this->assertEntitled($student, ['ssc_general', 'ssc_science']);
        $sub = Subscription::query()->where('user_id', $student->id)->firstOrFail();
        $this->assertEqualsWithDelta(45, now()->diffInDays($sub->expires_at, false), 1);

        // Track scope without a track, and levels scope without
        // levels, are validation errors — never silent all-access.
        $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'scope_type' => 'track', 'duration_days' => 30,
        ])->assertStatus(422);
        $this->actingAs($admin)->postJson('/api/admin/subscriptions', [
            'user_id' => $student->id, 'scope_type' => 'levels', 'level_ids' => [], 'duration_days' => 30,
        ])->assertStatus(422);
        $this->actingAs($this->adminWith('manage_plans'))->postJson('/api/admin/plans', [
            'name_en' => 'Bad', 'name_bn' => 'খারাপ', 'price' => 500, 'duration_days' => 30,
            'scope_type' => 'levels', 'level_ids' => [999999],
        ])->assertStatus(422);
    }

    public function test_voucher_multi_level_checkout_redeem_and_immutability(): void
    {
        $root = $this->makeUser('root');
        $general = $this->levels['ssc_general'];
        $science = $this->levels['ssc_science'];
        $multiPlan = $this->scopedPlan(PlanScope::make('levels', null, [(int) $general->id, (int) $science->id]));
        $humanitiesPlan = $this->scopedPlan(
            PlanScope::make('levels', null, [(int) $this->levels['ssc_humanities']->id]));

        // Discount voucher scoped to General+Science.
        $created = $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 10,
            'scope_type' => 'levels', 'level_ids' => [$general->id, $science->id],
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertCreated()
            ->assertJsonPath('voucher.scope_type', 'levels')
            ->assertJsonPath('voucher.level_id', null);
        $code = $created->json('code');
        $voucherId = $created->json('voucher.id');
        $this->assertSame([$general->id, $science->id],
            collect($created->json('voucher.level_ids'))->sort()->values()->all());

        $student = $this->makeUser();
        // Applies to the multi-level plan it covers...
        $this->actingAs($student)->postJson('/api/orders', [
            'plan_id' => $multiPlan->id, 'voucher_code' => $code,
        ])->assertCreated()->assertJsonPath('order.discount_amount', 50);
        // ...but never to a plan outside its scope.
        $other = $this->makeUser();
        $this->assertErrorEnvelope($this->actingAs($other)->postJson('/api/orders', [
            'plan_id' => $humanitiesPlan->id, 'voucher_code' => $code,
        ]), 422, 'voucher_invalid');

        // Scope is immutable on update; round-tripping the same
        // scope (as the edit form does) is accepted.
        $this->actingAs($root)->patchJson("/api/admin/vouchers/{$voucherId}", [
            'scope_type' => 'levels', 'level_ids' => [$general->id, $science->id],
        ])->assertOk();
        $this->assertErrorEnvelope($this->actingAs($root)->patchJson("/api/admin/vouchers/{$voucherId}", [
            'scope_type' => 'all',
        ]), 422, 'voucher_scope_immutable');

        // Access voucher with a direct multi-level scope (no plan).
        $access = $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'type' => 'access',
            'scope_type' => 'levels', 'level_ids' => [$general->id, $science->id],
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertCreated();
        $redeemer = $this->makeUser();
        $this->actingAs($redeemer)->postJson('/api/vouchers/redeem', ['code' => $access->json('code')])
            ->assertOk()->assertJsonPath('subscription.scope_type', 'levels');
        $this->assertEntitled($redeemer, ['ssc_general', 'ssc_science']);

        // Access voucher for a plan follows the plan's scope.
        $planVoucher = $this->actingAs($root)->postJson('/api/admin/vouchers', [
            'type' => 'access', 'plan_id' => $multiPlan->id,
            'max_redemptions' => 10, 'per_user_limit' => 1,
        ])->assertCreated()->assertJsonPath('voucher.scope_type', 'levels');
        $planRedeemer = $this->makeUser();
        $this->actingAs($planRedeemer)->postJson('/api/vouchers/redeem', ['code' => $planVoucher->json('code')])
            ->assertOk();
        $this->assertEntitled($planRedeemer, ['ssc_general', 'ssc_science']);
    }

    public function test_extension_matches_plan_and_scope_signature(): void
    {
        $student = $this->makeUser();
        $scopeA = PlanScope::make('levels', null, [
            (int) $this->levels['ssc_general']->id, (int) $this->levels['ssc_science']->id]);
        $scopeB = PlanScope::make('levels', null, [(int) $this->levels['ssc_humanities']->id]);
        $plan = $this->scopedPlan($scopeA);
        $otherPlan = $this->scopedPlan($scopeA);

        $first = DB::transaction(fn () => OrderService::grantSubscription(
            (int) $student->id, (int) $plan->id, null, 30, 'payment', $scopeA));
        $extended = DB::transaction(fn () => OrderService::grantSubscription(
            (int) $student->id, (int) $plan->id, null, 30, 'payment', $scopeA));
        $this->assertSame($first->id, $extended->id);
        $this->assertEqualsWithDelta(60, now()->diffInDays($extended->expires_at, false), 1);

        // Same plan, different scope: separate row.
        $differentScope = DB::transaction(fn () => OrderService::grantSubscription(
            (int) $student->id, (int) $plan->id, null, 30, 'payment', $scopeB));
        $this->assertNotSame($first->id, $differentScope->id);

        // Same scope, different plan: separate row.
        $differentPlan = DB::transaction(fn () => OrderService::grantSubscription(
            (int) $student->id, (int) $otherPlan->id, null, 30, 'payment', $scopeA));
        $this->assertNotSame($first->id, $differentPlan->id);
        $this->assertSame(3, Subscription::query()->where('user_id', $student->id)->count());
    }

    public function test_import_template_and_scope_import(): void
    {
        $root = $this->makeUser('root');
        // Rows the shipped template example references (ids 1/1 in a
        // fresh catalog; here point the example at real rows).
        $exampleTrack = $this->makeTrack('Example Track', 'example-track-slug');
        $exampleLevel = $this->makeLevel($exampleTrack, 'Example Level', 'example-level-slug');

        $template = $this->actingAs($root)->getJson('/api/admin/bulk-import/templates/plans')
            ->assertOk()->json();
        $items = $template['template']['items'] ?? $template['data']['template']['items'] ?? null;
        $this->assertIsArray($items, 'plans template has no items: '.json_encode($template));
        $this->assertSame(['levels', 'track', 'all'],
            collect($items)->pluck('scope_type')->all());

        // The template example itself imports cleanly.
        $items[0]['level_ids'] = [$exampleLevel->id];
        $items[1]['track_id'] = $exampleTrack->id;
        $this->actingAs($root)->postJson('/api/admin/bulk-import/plans', ['items' => $items])
            ->assertOk();
        $levelsPlan = SubscriptionPlan::query()->where('slug', 'example-monthly-plan')->firstOrFail();
        $this->assertSame('levels', $levelsPlan->scope_type);
        $this->assertSame(1, DB::table('plan_levels')->where('plan_id', $levelsPlan->id)->count());
        $trackPlan = SubscriptionPlan::query()->where('slug', 'example-track-plan')->firstOrFail();
        $this->assertSame('track', $trackPlan->scope_type);
        $this->assertSame($exampleTrack->id, (int) $trackPlan->track_id);
        $allPlan = SubscriptionPlan::query()->where('slug', 'example-all-levels-plan')->firstOrFail();
        $this->assertSame('all', $allPlan->scope_type);
        $this->assertNull($allPlan->level_id);

        // Multi-level + track-slug import with real slugs.
        $this->actingAs($this->makeUser('root'))->postJson('/api/admin/bulk-import/plans', ['items' => [
            [
                'name_en' => 'SSC Gen Sci Import', 'name_bn' => 'আমদানি', 'slug' => 'ssc-gen-sci-import',
                'price' => 500, 'duration_days' => 30, 'scope_type' => 'levels',
                'level_slugs' => ['ssc-general', 'ssc-science'],
            ],
            [
                'name_en' => 'HSC Track Import', 'name_bn' => 'আমদানি', 'slug' => 'hsc-track-import',
                'price' => 500, 'duration_days' => 30, 'scope_type' => 'track', 'track_slug' => 'hsc',
            ],
        ]])->assertOk();
        $imported = SubscriptionPlan::query()->where('slug', 'ssc-gen-sci-import')->firstOrFail();
        $this->assertSame(
            [(int) $this->levels['ssc_general']->id, (int) $this->levels['ssc_science']->id],
            DB::table('plan_levels')->where('plan_id', $imported->id)
                ->pluck('level_id')->map(fn ($id) => (int) $id)->sort()->values()->all());
        $this->assertNull($imported->level_id);
        $hscPlan = SubscriptionPlan::query()->where('slug', 'hsc-track-import')->firstOrFail();
        $this->assertSame('track', $hscPlan->scope_type);
        $this->assertSame($this->hsc->id, (int) $hscPlan->track_id);
    }
}
