<?php

namespace Tests\Feature;

use App\Models\FeatureFlag;
use App\Models\ImportBatch;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/** Generalized AI import: POST /admin/ai-import/{kind} proposals only. */
class AiImportGeneralizeTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        config(['services.gemini.api_key' => null]);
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

    private function enableAi(string $key = 'test-key'): void
    {
        FeatureFlag::query()->where('key', 'ai_import')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
        config(['services.gemini.api_key' => $key]);
    }

    private function fakeAi(string $text): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            ], 200),
        ]);
    }

    public function test_disabled_or_unconfigured_returns_typed_501(): void
    {
        $admin = $this->adminWith(['manage_plans']);

        // Flag off (default) -> 501 ai_not_configured, even with a key.
        config(['services.gemini.api_key' => 'test-key']);
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', ['text' => 'Monthly 500']),
            501, 'ai_not_configured');

        // Flag on, key unset -> same typed 501.
        $this->enableAi('');
        config(['services.gemini.api_key' => null]);
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', ['text' => 'Monthly 500']),
            501, 'ai_not_configured');
        $this->assertSame(0, ImportBatch::query()->count());
    }

    public function test_unsupported_kinds_return_ai_not_supported(): void
    {
        $this->enableAi();
        $root = $this->makeUser('root');
        foreach (['users', 'vouchers', 'payment-accounts', 'whatever'] as $kind) {
            $this->assertErrorEnvelope(
                $this->actingAs($root)->postJson("/api/admin/ai-import/{$kind}", ['text' => 'x']),
                422, 'ai_not_supported');
        }
    }

    public function test_permission_is_per_kind(): void
    {
        $this->enableAi();
        $plansAdmin = $this->adminWith(['manage_plans']);
        $this->assertErrorEnvelope(
            $this->actingAs($plansAdmin)->postJson('/api/admin/ai-import/exams', ['text' => 'x']),
            403, 'forbidden');
        $student = $this->makeUser();
        $this->assertErrorEnvelope(
            $this->actingAs($student)->postJson('/api/admin/ai-import/plans', ['text' => 'x']),
            403, 'forbidden');
    }

    public function test_proposal_stored_pending_never_committed_until_approve_commits_via_bulk(): void
    {
        $this->enableAi();
        $admin = $this->adminWith(['manage_plans']);
        $this->fakeAi(json_encode(['items' => [
            ['name_en' => 'Monthly', 'name_bn' => 'মাসিক', 'price' => 500, 'duration_days' => 30, 'evil' => 'strip-me'],
            ['name_en' => 'Broken', 'price' => -5],
        ]]));

        $res = $this->actingAs($admin)->postJson('/api/admin/ai-import/plans', [
            'text' => 'Monthly plan 500 taka for 30 days', 'locale' => 'bn',
        ])->assertCreated()
            ->assertJsonPath('kind', 'plans')
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('counts.valid', 1)
            ->assertJsonPath('counts.invalid', 1)
            ->assertJsonPath('proposal.items.0.name_en', 'Monthly');
        $this->assertArrayNotHasKey('evil', $res->json('proposal.items.0'));
        $this->assertNotEmpty($res->json('errors'));

        $importId = $res->json('import_id');
        $this->assertDatabaseHas('import_batches', [
            'id' => $importId, 'source' => 'ai:plans', 'status' => 'pending',
        ]);
        // Nothing committed to the domain table.
        $this->assertSame(0, DB::table('subscription_plans')->where('name_en', 'Monthly')->count());

        // Approve commits through bulk-import logic.
        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/approve", [])
            ->assertOk()
            ->assertJsonPath('status', 'committed')
            ->assertJsonPath('kind', 'plans')
            ->assertJsonPath('created', 1)
            ->assertJsonPath('bulk_import_endpoint', '/api/admin/bulk-import/plans')
            ->assertJsonPath('proposal.items.0.price', 500);
        $this->assertDatabaseHas('import_batches', ['id' => $importId, 'status' => 'committed']);
        $this->assertSame(1, DB::table('subscription_plans')->where('name_en', 'Monthly')->count());

        // Second decision is refused.
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/approve", []),
            422, 'import_not_pending');
    }

    public function test_taxonomy_proposal_nested_counts_and_reject(): void
    {
        $this->enableAi();
        $admin = $this->adminWith(['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters']);
        $this->fakeAi(json_encode(['tracks' => [[
            'name_en' => 'School', 'name_bn' => 'স্কুল',
            'levels' => [[
                'name_en' => 'Class 10', 'name_bn' => 'দশম শ্রেণি',
                'subjects' => [[
                    'name_en' => 'Math', 'name_bn' => 'গণিত',
                    'chapters' => [['name_en' => 'Algebra', 'name_bn' => 'বীজগণিত']],
                ]],
            ]],
        ]]]));

        $res = $this->actingAs($admin)->postJson('/api/admin/ai-import/taxonomy', ['text' => 'School > Class 10 > Math > Algebra'])
            ->assertCreated()
            ->assertJsonPath('counts.tracks', 1)
            ->assertJsonPath('counts.levels', 1)
            ->assertJsonPath('counts.subjects', 1)
            ->assertJsonPath('counts.chapters', 1)
            ->assertJsonPath('proposal.tracks.0.levels.0.subjects.0.chapters.0.name_en', 'Algebra');
        $this->assertSame(0, DB::table('tracks')->where('name_en', 'School')->count());

        $importId = $res->json('import_id');
        // History is visible to the kind's manager, hidden from others.
        $this->actingAs($admin)->getJson('/api/admin/imports?source=ai:taxonomy')
            ->assertOk()->assertJsonPath('data.0.id', $importId);
        $other = $this->adminWith(['manage_plans']);
        $this->actingAs($other)->getJson('/api/admin/imports')
            ->assertOk()->assertJsonPath('meta.total', 0);
        $this->assertErrorEnvelope(
            $this->actingAs($other)->postJson("/api/admin/imports/{$importId}/reject", []),
            403, 'forbidden');

        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/reject", [])->assertOk();
        $this->assertDatabaseHas('import_batches', ['id' => $importId, 'status' => 'rejected']);
    }

    public function test_invalid_ai_json_handled_without_batch(): void
    {
        $this->enableAi();
        $admin = $this->adminWith(['manage_announcements']);
        $this->fakeAi('Sorry, I cannot do that.');

        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson('/api/admin/ai-import/announcements', ['text' => 'Exam tomorrow']),
            422, 'ai_invalid_response');
        $this->assertSame(0, ImportBatch::query()->count());

        // Valid JSON but no valid items -> same typed error, no batch.
        $this->fakeAi(json_encode(['items' => [['title_en' => 'Only title']]]));
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson('/api/admin/ai-import/announcements', ['text' => 'Exam tomorrow']),
            422, 'ai_invalid_response');
        $this->assertSame(0, ImportBatch::query()->count());
    }

    public function test_approve_bulk_validation_failure_keeps_batch_pending(): void
    {
        $this->enableAi();
        $admin = $this->adminWith(['manage_plans']);
        $this->fakeAi(json_encode(['items' => [[
            'name_en' => 'Orphan', 'name_bn' => 'অনাথ', 'price' => 500,
            'duration_days' => 30, 'level_slug' => 'no-such-level',
        ]]]));
        $importId = $this->actingAs($admin)
            ->postJson('/api/admin/ai-import/plans', ['text' => 'Orphan plan'])
            ->assertCreated()->json('import_id');

        $this->actingAs($admin)->postJson("/api/admin/imports/{$importId}/approve", [])
            ->assertStatus(422)
            ->assertJsonPath('status', 'pending');
        $this->assertDatabaseHas('import_batches', ['id' => $importId, 'status' => 'pending']);
        $this->assertSame(0, DB::table('subscription_plans')->where('name_en', 'Orphan')->count());
    }

    public function test_questions_kind_uses_import_questions_permission(): void
    {
        $this->enableAi();
        $admin = $this->adminWith(['import_questions']);
        $this->fakeAi(json_encode(['items' => [[
            'body_en' => '2+2?', 'body_bn' => '২+২?',
            'options' => [
                ['body_en' => '4', 'body_bn' => '৪', 'is_correct' => true],
                ['body_en' => '5', 'body_bn' => '৫', 'is_correct' => false],
            ],
        ]]]));

        $this->actingAs($admin)->postJson('/api/admin/ai-import/questions', ['text' => 'What is 2+2? 4'])
            ->assertCreated()
            ->assertJsonPath('counts.valid', 1)
            ->assertJsonPath('proposal.items.0.options.0.is_correct', true);
        $this->assertSame(0, DB::table('questions')->where('body_en', '2+2?')->count());
    }
}
