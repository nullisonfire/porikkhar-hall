<?php

namespace Tests\Feature;

use App\Models\Question;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Single-language content (Bangla-only or English-only) must import,
 * preview and edit cleanly. Regression: a 44-question Bangla-only
 * JSON file (body_en: "") 500'd with PDO 1048 "Column 'body_en'
 * cannot be null" because ConvertEmptyStringsToNull turned the
 * blank English side into null against a NOT NULL column.
 */
class SingleLanguageImportTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    private array $catalog;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        $this->seed(PermissionSeeder::class);
        $this->catalog = $this->makeCatalog();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    private function defaults(): array
    {
        return [
            'track_id' => $this->catalog['track']->id,
            'level_id' => $this->catalog['level']->id,
            'subject_id' => $this->catalog['subject']->id,
            'chapter_id' => $this->catalog['chapter']->id,
        ];
    }

    /** Exact shape of the user's failing file: 44 Bangla-only MCQs. */
    private function banglaOnlyFile(): array
    {
        $questions = [];
        for ($i = 1; $i <= 44; $i++) {
            $questions[] = [
                'body_en' => '',
                'body_bn' => "অব্যবসায়ী প্রতিষ্ঠান প্রশ্ন {$i}?",
                'type' => 'single_choice',
                'difficulty' => 'medium',
                'access_scope' => 'subscription',
                'status' => 'published',
                'explanation_en' => '',
                'explanation_bn' => "ব্যাখ্যা {$i}।",
                'marks' => 1.0,
                'negative_marks' => 0.0,
                'options' => [
                    ['body_en' => '', 'body_bn' => 'সঠিক উত্তর', 'is_correct' => true],
                    ['body_en' => '', 'body_bn' => 'ভুল উত্তর ক', 'is_correct' => false],
                    ['body_en' => '', 'body_bn' => 'ভুল উত্তর খ', 'is_correct' => false],
                    ['body_en' => '', 'body_bn' => 'ভুল উত্তর গ', 'is_correct' => false],
                ],
            ];
        }

        return ['defaults' => $this->defaults(), 'questions' => $questions];
    }

    public function test_bangla_only_44_question_file_previews_and_imports(): void
    {
        $preview = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions/import/preview', $this->banglaOnlyFile());
        $preview->assertOk()->assertJson(['valid' => 44, 'invalid' => 0, 'errors' => []]);
        $this->assertSame(0, Question::count());

        $commit = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions/import', $this->banglaOnlyFile());
        $commit->assertCreated()->assertJson(['imported' => 44]);
        $this->assertSame(44, Question::count());

        $first = Question::query()->orderBy('id')->first();
        $this->assertSame('', $first->body_en);
        $this->assertSame('', $first->explanation_en);
        $this->assertStringContainsString('প্রশ্ন 1', $first->body_bn);
        foreach ($first->options as $option) {
            $this->assertSame('', $option->body_en);
            $this->assertNotSame('', trim((string) $option->body_bn));
        }
        // No nulls snuck into the formerly NOT NULL columns.
        $this->assertSame(0, DB::table('questions')->whereNull('body_en')->count());
        $this->assertSame(0, DB::table('question_options')->whereNull('body_en')->count());
    }

    public function test_english_only_and_both_empty_questions(): void
    {
        $englishOnly = ['defaults' => $this->defaults(), 'questions' => [[
            'body_en' => 'ICAB question in English only?',
            'body_bn' => '',
            'type' => 'single_choice', 'status' => 'published',
            'explanation_en' => 'Because reasons.', 'explanation_bn' => '',
            'options' => [
                ['body_en' => 'Right', 'body_bn' => '', 'is_correct' => true],
                ['body_en' => 'Wrong', 'body_bn' => '', 'is_correct' => false],
            ],
        ]]];
        $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions/import', $englishOnly)
            ->assertCreated()->assertJson(['imported' => 1]);
        $this->assertSame('', Question::first()->body_bn);

        $bothEmpty = ['defaults' => $this->defaults(), 'questions' => [[
            'body_en' => '', 'body_bn' => '', 'type' => 'single_choice',
            'options' => [
                ['body_en' => 'A', 'is_correct' => true],
                ['body_en' => 'B', 'is_correct' => false],
            ],
        ]]];
        $preview = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions/import/preview', $bothEmpty);
        $preview->assertOk()->assertJson(['valid' => 0, 'invalid' => 1]);
        $this->assertSame(0, $preview->json('errors.0.index'));
        $this->assertSame('body_en', $preview->json('errors.0.field'));

        $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions/import', $bothEmpty)
            ->assertStatus(422);
        $this->assertSame(1, Question::count()); // all-or-nothing
    }

    public function test_editor_create_and_update_single_language(): void
    {
        $root = $this->makeUser('root');
        $created = $this->actingAs($root)->postJson('/api/admin/questions', [
            'subject_id' => $this->catalog['subject']->id,
            'chapter_id' => $this->catalog['chapter']->id,
            'type' => 'single_choice', 'status' => 'published',
            'body_en' => null, 'body_bn' => 'শুধু বাংলা প্রশ্ন?',
            'explanation_en' => null, 'explanation_bn' => 'ব্যাখ্যা।',
            'options' => [
                ['body_en' => null, 'body_bn' => 'সঠিক', 'is_correct' => true],
                ['body_en' => null, 'body_bn' => 'ভুল', 'is_correct' => false],
            ],
        ]);
        $created->assertCreated();
        $id = $created->json('data.id');
        $this->assertSame('', Question::find($id)->body_en);

        // Clearing both languages on update is a typed 422, never 500.
        $this->actingAs($root)->patchJson("/api/admin/questions/{$id}", [
            'body_en' => '', 'body_bn' => '',
        ])->assertStatus(422);
        $this->assertSame('শুধু বাংলা প্রশ্ন?', Question::find($id)->body_bn);

        // Switching to English-only works.
        $this->actingAs($root)->patchJson("/api/admin/questions/{$id}", [
            'body_en' => 'English only now?', 'body_bn' => '',
        ])->assertOk();
        $this->assertSame('', Question::find($id)->body_bn);
    }

    public function test_bangla_only_passage_import(): void
    {
        $payload = ['defaults' => $this->defaults(), 'questions' => [[
            'type' => 'passage', 'status' => 'published',
            'passage_title_en' => '', 'passage_title_bn' => 'উদ্দীপক',
            'passage_en' => '', 'passage_bn' => 'নদীর পানি বেড়েছিল।',
            'body_en' => '', 'body_bn' => 'পড়ে উত্তর দিন।',
            'questions' => [[
                'type' => 'single_choice', 'body_en' => '', 'body_bn' => 'কী বেড়েছিল?',
                'options' => [
                    ['body_en' => '', 'body_bn' => 'পানি', 'is_correct' => true],
                    ['body_en' => '', 'body_bn' => 'মাটি', 'is_correct' => false],
                ],
            ]],
        ]]];
        $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions/import', $payload)
            ->assertCreated()->assertJson(['imported' => 1, 'children_imported' => 1]);
        $parent = Question::where('type', 'passage')->first();
        $this->assertSame('', $parent->body_en);
        $this->assertSame('', $parent->children()->first()->body_en);
    }

    public function test_bangla_only_bulk_kinds_import(): void
    {
        $cases = [
            'taxonomy' => ['tracks' => [[
                'name_en' => '', 'name_bn' => 'শুধু বাংলা ট্র্যাক', 'slug' => 'bn-only-track',
            ]]],
            'exams' => ['items' => [[
                'title_en' => '', 'title_bn' => 'শুধু বাংলা পরীক্ষা', 'mode' => 'practice',
            ]]],
            'plans' => ['items' => [[
                'name_en' => '', 'name_bn' => 'শুধু বাংলা প্ল্যান', 'slug' => 'bn-only-plan',
                'price' => 499, 'duration_days' => 30, 'scope_type' => 'all',
            ]]],
            'payment-accounts' => ['items' => [[
                'method' => 'bkash', 'name_en' => '', 'name_bn' => 'বিকাশ',
                'account_number' => '01700000001',
            ]]],
            'announcements' => ['items' => [[
                'title_en' => '', 'title_bn' => 'ঘোষণা',
                'body_en' => '', 'body_bn' => 'ঘোষণার বিবরণ।',
            ]]],
            'canned-replies' => ['items' => [[
                'title' => 'BN reply', 'body_en' => '', 'body_bn' => 'ধন্যবাদ।',
            ]]],
            'email-templates' => ['items' => [[
                'key' => 'bn_only_key', 'name_en' => '', 'name_bn' => 'নাম',
                'subject_en' => '', 'subject_bn' => 'বিষয়',
                'body_en' => '', 'body_bn' => 'বিবরণ।',
            ]]],
            'policies' => ['items' => [[
                'kind' => 'bnonly', 'title_en' => '', 'title_bn' => 'নীতিমালা',
                'body_en' => '', 'body_bn' => 'নীতিমালার বিবরণ।', 'status' => 'draft',
            ]]],
        ];
        foreach ($cases as $kind => $body) {
            $preview = $this->actingAs($this->makeUser('root'))
                ->postJson("/api/admin/bulk-import/{$kind}/preview", $body);
            $preview->assertOk();
            $this->assertSame([], $preview->json('errors'), "{$kind} preview errors");

            $commit = $this->actingAs($this->makeUser('root'))
                ->postJson("/api/admin/bulk-import/{$kind}", $body);
            $commit->assertOk();
            $this->assertSame([], $commit->json('errors'), "{$kind} commit errors");
            $this->assertGreaterThanOrEqual(1, $commit->json('created'));
        }

        // Both languages blank is a per-index error, not a 500.
        $bad = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/bulk-import/announcements/preview', ['items' => [[
                'title_en' => '', 'title_bn' => '', 'body_en' => '', 'body_bn' => '',
            ]]]);
        $bad->assertOk();
        $this->assertNotSame([], $bad->json('errors'));
        $this->assertSame(0, $bad->json('errors.0.index'));
    }

    public function test_question_template_carries_all_supported_keys(): void
    {
        $root = $this->makeUser('root');
        $template = $this->actingAs($root)
            ->getJson('/api/admin/bulk-import/templates/questions')
            ->assertOk()->json('template');

        $this->assertSame(
            ['track_id', 'level_id', 'subject_id', 'chapter_id'],
            array_keys($template['defaults']));
        $types = [];
        foreach ($template['questions'] as $item) {
            $types[] = $item['type'];
            foreach (['subject_id', 'chapter_id', 'subject_slug', 'chapter_slug',
                'track_id', 'level_id', 'type', 'difficulty', 'access_scope', 'status',
                'body_en', 'body_bn', 'source', 'tags', 'image_url',
                'image_attachment_id', 'sort_order'] as $key) {
                $this->assertArrayHasKey($key, $item, "question template missing {$key}");
            }
        }
        $this->assertSame(
            ['single_choice', 'multiple_choice', 'true_false', 'numeric', 'passage'], $types);
        $numeric = collect($template['questions'])->firstWhere('type', 'numeric');
        foreach (['numeric_answer', 'numeric_tolerance', 'numeric_unit',
            'explanation_en', 'explanation_bn', 'marks', 'negative_marks'] as $key) {
            $this->assertArrayHasKey($key, $numeric);
        }
        $passage = collect($template['questions'])->firstWhere('type', 'passage');
        foreach (['passage_title_en', 'passage_title_bn', 'passage_en', 'passage_bn'] as $key) {
            $this->assertArrayHasKey($key, $passage);
        }
        $child = $passage['questions'][0];
        foreach (['difficulty', 'access_scope', 'status', 'source', 'tags',
            'image_url', 'sort_order', 'explanation_en', 'explanation_bn'] as $key) {
            $this->assertArrayHasKey($key, $child, "passage child template missing {$key}");
        }
        $this->assertArrayHasKey('sort_order', $template['questions'][0]['options'][0]);

        // Slug/scope alternatives on the other kinds.
        $expect = [
            'levels' => 'track_slug', 'subjects' => 'level_slug',
            'chapters' => 'subject_slug', 'exams' => 'track_slug',
            'plans' => 'level_slugs', 'vouchers' => 'track_slug',
            'payment-accounts' => 'branch', 'policies' => 'version',
        ];
        foreach ($expect as $kind => $key) {
            $t = $this->actingAs($this->makeUser('root'))
                ->getJson("/api/admin/bulk-import/templates/{$kind}")
                ->assertOk()->json('template');
            $this->assertArrayHasKey($key, $t['items'][0], "{$kind} template missing {$key}");
        }
    }
}
