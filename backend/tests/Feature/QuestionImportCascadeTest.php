<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AiImportController;
use App\Jobs\ProcessAiImportJob;
use App\Models\Chapter;
use App\Models\FeatureFlag;
use App\Models\ImportBatch;
use App\Models\Level;
use App\Models\Question;
use App\Models\Subject;
use App\Models\Track;
use App\Services\ExamService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Question import cascade: UI-selected track/level/subject/chapter ride
 * as `defaults`, explicit item ids must belong to that cascade, slugs
 * resolve inside it, the serializer derives track/level, and status
 * "published" is live everywhere "active" is.
 */
class QuestionImportCascadeTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    private array $a;

    private array $b;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        config(['services.gemini.api_key' => null]);
        $this->a = $this->makeCatalog();
        $this->b = $this->makeCatalog();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    private function item(array $overrides = []): array
    {
        return array_merge([
            'body_en' => 'Cascade question?',
            'body_bn' => 'ক্যাসকেড প্রশ্ন?',
            'type' => 'single_choice',
            'difficulty' => 'medium',
            'access_scope' => 'subscription',
            'status' => 'published',
            'options' => [
                ['body_en' => 'Right', 'body_bn' => 'ঠিক', 'is_correct' => true],
                ['body_en' => 'Wrong', 'body_bn' => 'ভুল', 'is_correct' => false],
            ],
        ], $overrides);
    }

    /** Fresh root per call: import shares the 5/min ai-import limiter. */
    private function postImport(array $body, bool $preview = false)
    {
        return $this->actingAs($this->makeUser('root'))->postJson(
            '/api/admin/questions/import'.($preview ? '/preview' : ''), $body);
    }

    private function defaultsA(array $overrides = []): array
    {
        return array_merge([
            'track_id' => $this->a['track']->id,
            'level_id' => $this->a['level']->id,
            'subject_id' => null,
            'chapter_id' => null,
        ], $overrides);
    }

    public function test_defaults_track_level_accept_explicit_subject_chapter_and_slug(): void
    {
        // The reported bug: track+level picked in the UI, pasted items
        // carry subject_id/chapter_id (+chapter_slug), published +
        // subscription. Preview resolves, import stores, editor data
        // carries derived track/level.
        $body = [
            'questions' => [$this->item([
                'subject_id' => $this->a['subject']->id,
                'chapter_id' => $this->a['chapter']->id,
                'chapter_slug' => $this->a['chapter']->slug,
            ])],
            'defaults' => $this->defaultsA(),
        ];

        $preview = $this->postImport($body, preview: true);
        $preview->assertOk()
            ->assertJsonPath('preview', true)
            ->assertJsonPath('total', 1)
            ->assertJsonPath('valid', 1)
            ->assertJsonPath('invalid', 0)
            ->assertJsonPath('errors', [])
            ->assertJsonPath('defaults.track_id', $this->a['track']->id)
            ->assertJsonPath('defaults.level_id', $this->a['level']->id)
            ->assertJsonPath('resolved.0.index', 0)
            ->assertJsonPath('resolved.0.track_id', $this->a['track']->id)
            ->assertJsonPath('resolved.0.level_id', $this->a['level']->id)
            ->assertJsonPath('resolved.0.subject_id', $this->a['subject']->id)
            ->assertJsonPath('resolved.0.chapter_id', $this->a['chapter']->id);
        $this->assertSame(0, Question::count(), 'preview must not write');

        $import = $this->postImport($body);
        $import->assertCreated()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('defaults.track_id', $this->a['track']->id)
            ->assertJsonPath('resolved.0.subject_id', $this->a['subject']->id);
        $id = $import->json('ids.0');
        $this->assertDatabaseHas('questions', [
            'id' => $id, 'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
            'status' => 'published', 'access_scope' => 'subscription',
        ]);

        $show = $this->actingAs($this->makeUser('root'))->getJson("/api/admin/questions/{$id}");
        $show->assertOk()
            ->assertJsonPath('data.track_id', $this->a['track']->id)
            ->assertJsonPath('data.level_id', $this->a['level']->id)
            ->assertJsonPath('data.track_name_en', $this->a['track']->name_en)
            ->assertJsonPath('data.level_name_bn', $this->a['level']->name_bn)
            ->assertJsonPath('data.subject_name_en', $this->a['subject']->name_en)
            ->assertJsonPath('data.chapter_name_en', $this->a['chapter']->name_en);
    }

    public function test_defaults_subject_chapter_fill_missing_item_fields(): void
    {
        $body = [
            'items' => [$this->item()],
            'defaults' => $this->defaultsA([
                'subject_id' => $this->a['subject']->id,
                'chapter_id' => $this->a['chapter']->id,
            ]),
        ];
        $this->postImport($body, preview: true)->assertOk()
            ->assertJsonPath('valid', 1)
            ->assertJsonPath('resolved.0.subject_id', $this->a['subject']->id)
            ->assertJsonPath('resolved.0.chapter_id', $this->a['chapter']->id);
        $this->assertSame(0, Question::count());

        $this->postImport($body)->assertCreated()->assertJsonPath('imported', 1);
        $this->assertDatabaseHas('questions', [
            'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
        ]);
    }

    public function test_bare_array_import_still_works_and_derives_resolved(): void
    {
        $res = $this->postImport([$this->item(['subject_id' => $this->a['subject']->id])]);
        $res->assertCreated()->assertJsonPath('imported', 1)
            ->assertJsonPath('defaults.track_id', null)
            ->assertJsonPath('resolved.0.track_id', $this->a['track']->id)
            ->assertJsonPath('resolved.0.level_id', $this->a['level']->id);
    }

    public function test_item_outside_selected_track_level_is_blocked_per_index(): void
    {
        $body = [
            'questions' => [
                $this->item(['subject_id' => $this->a['subject']->id]),
                $this->item(['subject_id' => $this->b['subject']->id,
                    'chapter_id' => $this->b['chapter']->id]),
            ],
            'defaults' => $this->defaultsA(),
        ];

        $preview = $this->postImport($body, preview: true);
        $preview->assertOk()
            ->assertJsonPath('total', 2)
            ->assertJsonPath('valid', 1)
            ->assertJsonPath('invalid', 1);
        $errors = collect($preview->json('errors'));
        $this->assertTrue($errors->contains(
            fn ($e) => $e['index'] === 1 && $e['field'] === 'subject_id'),
            'preview must flag questions.1.subject_id: '.json_encode($errors));
        $this->assertSame(0, Question::count());

        $import = $this->postImport($body);
        $import->assertStatus(422);
        $bag = $import->json('error.errors');
        $this->assertArrayHasKey('questions.1.subject_id', $bag);
        $this->assertSame(0, Question::count(), 'all-or-nothing: even the valid item is not imported');
    }

    public function test_item_disagreeing_with_default_subject_is_blocked_but_chapter_overrides(): void
    {
        $otherSubject = Subject::create([
            'level_id' => $this->a['level']->id, 'name_en' => 'Other', 'name_bn' => 'অন্য',
            'slug' => 'other-'.uniqid(), 'sort_order' => 1, 'is_active' => true,
        ]);
        $otherChapter = Chapter::create([
            'subject_id' => $this->a['subject']->id, 'name_en' => 'Other ch', 'name_bn' => 'অন্য',
            'slug' => 'other-ch-'.uniqid(), 'sort_order' => 1, 'is_active' => true,
        ]);
        $defaults = $this->defaultsA([
            'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
        ]);

        $preview = $this->postImport([
            'questions' => [$this->item(['subject_id' => $otherSubject->id])],
            'defaults' => $defaults,
        ], preview: true);
        $this->assertTrue(collect($preview->json('errors'))->contains(
            fn ($e) => $e['index'] === 0 && $e['field'] === 'subject_id'));

        // Chapter default is fallback-only: a per-question chapter of
        // the same subject overrides the picked default chapter.
        $preview = $this->postImport([
            'questions' => [$this->item([
                'subject_id' => $this->a['subject']->id,
                'chapter_id' => $otherChapter->id,
            ])],
            'defaults' => $defaults,
        ], preview: true);
        $preview->assertOk()->assertJsonPath('valid', 1)
            ->assertJsonPath('resolved.0.chapter_id', $otherChapter->id);
        $this->assertSame(0, Question::count());
    }

    public function test_multi_chapter_one_file_with_subject_defaults(): void
    {
        // Exact user shape: track/level/subject defaults, no chapter
        // default, chapter_id on each question spanning chapters.
        $ch2 = Chapter::create([
            'subject_id' => $this->a['subject']->id, 'name_en' => 'Chapter Two',
            'name_bn' => 'অধ্যায় দুই', 'slug' => 'ch-two-'.uniqid(),
            'sort_order' => 2, 'is_active' => true,
        ]);
        $body = [
            'defaults' => [
                'track_id' => $this->a['track']->id,
                'level_id' => $this->a['level']->id,
                'subject_id' => $this->a['subject']->id,
                'chapter_id' => null,
            ],
            'questions' => [
                $this->item(['chapter_id' => $this->a['chapter']->id]),
                $this->item(['chapter_id' => $ch2->id]),
                $this->item(['chapter_slug' => $ch2->slug]),
                // No chapter anywhere: fallback absent, still imports
                // chapterless under the default subject.
                $this->item(),
            ],
        ];
        $preview = $this->postImport($body, preview: true);
        $preview->assertOk()->assertJsonPath('valid', 4)->assertJsonPath('invalid', 0)
            ->assertJsonPath('resolved.0.chapter_id', $this->a['chapter']->id)
            ->assertJsonPath('resolved.1.chapter_id', $ch2->id)
            ->assertJsonPath('resolved.1.chapter_name_en', 'Chapter Two')
            ->assertJsonPath('resolved.2.chapter_id', $ch2->id)
            ->assertJsonPath('resolved.3.chapter_id', null);
        $counts = collect($preview->json('chapters'))->keyBy('chapter_id');
        $this->assertSame(1, $counts[$this->a['chapter']->id]['count']);
        $this->assertSame(2, $counts[$ch2->id]['count']);

        $import = $this->postImport($body);
        $import->assertCreated()->assertJsonPath('imported', 4);
        $this->assertSame(2, Question::where('chapter_id', $ch2->id)->count());
        $this->assertSame(1, Question::where('chapter_id', $this->a['chapter']->id)->count());

        // Chapter of another subject: per-index mismatch error.
        $bad = $body;
        $bad['questions'] = [$this->item(['chapter_id' => $this->b['chapter']->id])];
        $preview = $this->postImport($bad, preview: true);
        $preview->assertOk()->assertJsonPath('invalid', 1);
        $this->assertTrue(collect($preview->json('errors'))->contains(
            fn ($e) => $e['index'] === 0 && $e['field'] === 'chapter_id'));
        $this->postImport($bad)->assertStatus(422);
    }

    public function test_incoherent_or_unknown_defaults_are_rejected(): void
    {
        $preview = $this->postImport([
            'questions' => [$this->item(['subject_id' => $this->a['subject']->id])],
            'defaults' => ['track_id' => $this->a['track']->id, 'level_id' => $this->b['level']->id],
        ], preview: true);
        $preview->assertOk()->assertJsonPath('valid', 0);
        $this->assertTrue(collect($preview->json('errors'))->contains(
            fn ($e) => $e['field'] === 'defaults.level_id'));

        $import = $this->postImport([
            'questions' => [$this->item()],
            'defaults' => ['subject_id' => 999999],
        ]);
        $import->assertStatus(422);
        $this->assertArrayHasKey('defaults.subject_id', $import->json('error.errors'));
        $this->assertSame(0, Question::count());
    }

    public function test_slug_resolution_scoped_by_defaults_and_ambiguous_slug_errors(): void
    {
        // Same subject/chapter slugs in both cascades.
        $this->a['subject']->update(['slug' => 'shared-subject']);
        $this->b['subject']->update(['slug' => 'shared-subject']);
        $this->a['chapter']->update(['slug' => 'shared-chapter']);
        $this->b['chapter']->update(['slug' => 'shared-chapter']);

        // Scoped by the selected level: resolves inside A.
        $scoped = $this->postImport([
            'questions' => [$this->item([
                'subject_slug' => 'shared-subject',
                'chapter_slug' => 'shared-chapter',
            ])],
            'defaults' => $this->defaultsA(),
        ], preview: true);
        $scoped->assertOk()->assertJsonPath('valid', 1)
            ->assertJsonPath('resolved.0.subject_id', $this->a['subject']->id)
            ->assertJsonPath('resolved.0.chapter_id', $this->a['chapter']->id);

        // Unscoped: ambiguous, never guessed.
        $ambiguous = $this->postImport([
            'questions' => [$this->item(['subject_slug' => 'shared-subject'])],
        ], preview: true);
        $ambiguous->assertOk()->assertJsonPath('valid', 0)->assertJsonPath('invalid', 1);
        $this->assertTrue(collect($ambiguous->json('errors'))->contains(
            fn ($e) => $e['index'] === 0 && $e['field'] === 'subject_slug'));

        // Unknown slug inside the selected cascade.
        $unknown = $this->postImport([
            'questions' => [$this->item(['chapter_slug' => 'no-such-chapter'])],
            'defaults' => $this->defaultsA(['subject_id' => $this->a['subject']->id]),
        ], preview: true);
        $this->assertTrue(collect($unknown->json('errors'))->contains(
            fn ($e) => $e['index'] === 0 && $e['field'] === 'chapter_slug'));
        $this->assertSame(0, Question::count());
    }

    public function test_index_filters_by_track_and_level_with_derived_names(): void
    {
        $qa = $this->makeQuestion($this->a['subject'], ['chapter_id' => $this->a['chapter']->id])['question'];
        $this->makeQuestion($this->b['subject'], ['chapter_id' => $this->b['chapter']->id]);

        $root = $this->makeUser('root');
        $byTrack = $this->actingAs($root)->getJson(
            '/api/admin/questions?track_id='.$this->a['track']->id);
        $byTrack->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.id', $qa->id)
            ->assertJsonPath('data.0.track_id', $this->a['track']->id)
            ->assertJsonPath('data.0.level_id', $this->a['level']->id)
            ->assertJsonPath('data.0.subject_name_en', $this->a['subject']->name_en)
            ->assertJsonPath('data.0.chapter_name_bn', $this->a['chapter']->name_bn);

        $byLevel = $this->actingAs($root)->getJson(
            '/api/admin/questions?level_id='.$this->b['level']->id);
        $byLevel->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.level_id', $this->b['level']->id);

        $mismatch = $this->actingAs($root)->getJson(
            '/api/admin/questions?track_id='.$this->a['track']->id.'&level_id='.$this->b['level']->id);
        $mismatch->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_store_update_validate_track_level_ancestry(): void
    {
        $root = $this->makeUser('root');
        $payload = $this->item([
            'track_id' => $this->a['track']->id,
            'level_id' => $this->a['level']->id,
            'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
        ]);
        $created = $this->actingAs($root)->postJson('/api/admin/questions', $payload);
        $created->assertCreated()
            ->assertJsonPath('data.track_id', $this->a['track']->id)
            ->assertJsonPath('data.level_id', $this->a['level']->id);
        $id = $created->json('data.id');

        // Subject outside the picked level.
        $bad = $payload;
        $bad['subject_id'] = $this->b['subject']->id;
        $bad['chapter_id'] = $this->b['chapter']->id;
        $this->actingAs($root)->postJson('/api/admin/questions', $bad)
            ->assertStatus(422)
            ->assertJsonStructure(['error' => ['errors' => ['subject_id']]]);

        // Update claiming another track for the stored subject.
        $this->actingAs($root)->patchJson("/api/admin/questions/{$id}", [
            'track_id' => $this->b['track']->id,
        ])->assertStatus(422);

        // Coherent update still works and returns derived cascade.
        $this->actingAs($root)->patchJson("/api/admin/questions/{$id}", [
            'track_id' => $this->a['track']->id,
            'level_id' => $this->a['level']->id,
            'difficulty' => 'hard',
        ])->assertOk()
            ->assertJsonPath('data.track_id', $this->a['track']->id)
            ->assertJsonPath('data.difficulty', 'hard');
    }

    public function test_published_questions_are_live_in_exam_catalog_and_learning(): void
    {
        // Already-imported published + subscription question, no reimport.
        $published = $this->makeQuestion($this->a['subject'], [
            'chapter_id' => $this->a['chapter']->id,
            'status' => 'published',
            'access_scope' => 'subscription',
        ])['question'];
        $draft = $this->makeQuestion($this->a['subject'], ['status' => 'draft'])['question'];

        $this->assertTrue(Question::query()->active()->whereKey($published->id)->exists());
        $this->assertFalse(Question::query()->active()->whereKey($draft->id)->exists());

        // Catalog counts include published, exclude draft.
        $this->getJson('/api/catalog/subjects/'.$this->a['subject']->id)
            ->assertOk()
            ->assertJsonPath('data.counts.questions_count', 1)
            ->assertJsonPath('data.counts.subscription_questions_count', 1);
        $this->getJson('/api/catalog/levels/'.$this->a['level']->id)
            ->assertOk()->assertJsonPath('data.counts.questions_count', 1);
        $this->getJson('/api/catalog/tracks/'.$this->a['track']->id)
            ->assertOk()->assertJsonPath('data.counts.questions_count', 1);

        // Entitled learning surfaces + exam pool by level/subject.
        $student = $this->makeUser('student');
        $this->giveSubscription($student, $this->a['level']->id);
        $this->actingAs($student)
            ->getJson('/api/exams/eligible-count?level_id='.$this->a['level']->id)
            ->assertOk()->assertJsonPath('eligible_count', 1);
        $bank = $this->actingAs($student)->getJson('/api/question-bank?level_id='.$this->a['level']->id);
        $bank->assertOk();
        $this->assertContains($published->id, collect($bank->json('data'))->pluck('id')->all());

        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'mode' => 'practice',
            'level_id' => $this->a['level']->id,
            'subject_id' => $this->a['subject']->id,
            'question_count' => 1,
        ]);
        $attempt->assertCreated();
        $attemptQuestionIds = DB::table('attempt_questions')
            ->where('attempt_id', $attempt->json('attempt.id'))
            ->pluck('question_id')->map(fn ($id) => (int) $id)->all();
        $this->assertSame([$published->id], $attemptQuestionIds);

        // startFromQuestions (wrong-question drill path) too.
        $drillStudent = $this->makeUser('student');
        $drill = app(ExamService::class)->startFromQuestions($drillStudent, [$published->id]);
        $this->assertSame([$published->id], DB::table('attempt_questions')
            ->where('attempt_id', $drill->id)->pluck('question_id')
            ->map(fn ($id) => (int) $id)->all());
    }

    public function test_bulk_questions_template_and_delegated_preview_import(): void
    {
        $root = $this->makeUser('root');
        $list = $this->actingAs($root)->getJson('/api/admin/bulk-import/templates');
        $list->assertOk();
        $this->assertContains('questions', collect($list->json('data'))->pluck('kind')->all());

        $template = $this->actingAs($root)->getJson('/api/admin/bulk-import/templates/questions');
        $template->assertOk()
            ->assertJsonPath('kind', 'questions')
            ->assertJsonPath('permission', 'import_questions')
            ->assertJsonPath('template.defaults.track_id', 1);
        $this->assertStringContainsString('published', $template->json('notes_en'));
        $this->assertStringContainsString('defaults', $template->json('notes_bn'));

        $body = [
            'defaults' => $this->defaultsA([
                'subject_id' => $this->a['subject']->id,
                'chapter_id' => $this->a['chapter']->id,
            ]),
            'questions' => [$this->item()],
        ];
        $preview = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/bulk-import/questions/preview', $body);
        $preview->assertOk()
            ->assertJsonPath('kind', 'questions')
            ->assertJsonPath('preview', true)
            ->assertJsonPath('created', 1)
            ->assertJsonPath('errors', [])
            ->assertJsonPath('resolved.0.subject_id', $this->a['subject']->id);
        $this->assertSame(0, Question::count());

        $commit = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/bulk-import/questions', $body);
        $commit->assertOk()
            ->assertJsonPath('created', 1)
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('errors', []);
        $this->assertSame(1, Question::count());
        $this->assertNotNull($commit->json('import_batch_id'));

        // Mismatch through the bulk path: 422 bulk shape, no writes.
        $bad = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/bulk-import/questions', [
                'defaults' => $this->defaultsA(),
                'questions' => [$this->item(['subject_id' => $this->b['subject']->id])],
            ]);
        $bad->assertStatus(422)->assertJsonPath('kind', 'questions');
        $this->assertTrue(collect($bad->json('errors'))->contains(
            fn ($e) => $e['index'] === 0 && $e['field'] === 'subject_id'));
        $this->assertSame(1, Question::count());
    }

    // ---- AI import ------------------------------------------------------

    private function enableAi(): void
    {
        FeatureFlag::query()->where('key', 'ai_import')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
        config(['services.gemini.api_key' => 'test-key']);
        Queue::fake(); // async AI import: drive the job explicitly
    }

    private function runAiJob(int $importId): void
    {
        (new ProcessAiImportJob($importId))->handle(app(AiImportController::class));
    }

    private function fakeAi(string $text): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => $text]]]]],
            ], 200),
        ]);
    }

    public function test_ai_import_track_level_ancestry_and_batch_meta(): void
    {
        $this->enableAi();
        $this->fakeAi(json_encode([[
            'body_en' => 'AI cascade?', 'body_bn' => 'AI?',
            'options' => [
                ['body_en' => 'Yes', 'body_bn' => 'হ্যাঁ', 'is_correct' => true],
                ['body_en' => 'No', 'body_bn' => 'না', 'is_correct' => false],
            ],
        ]]));

        // Subject outside the picked track: rejected before approval,
        // no batch stored.
        $bad = $this->actingAs($this->makeUser('root'))->postJson('/api/admin/questions/ai-import', [
            'track_id' => $this->b['track']->id,
            'level_id' => $this->b['level']->id,
            'subject_id' => $this->a['subject']->id,
            'text' => 'Source',
        ]);
        $bad->assertStatus(422);
        $this->assertSame(0, ImportBatch::count());

        $ok = $this->actingAs($this->makeUser('root'))->postJson('/api/admin/questions/ai-import', [
            'track_id' => $this->a['track']->id,
            'level_id' => $this->a['level']->id,
            'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
            'text' => 'Source',
        ]);
        $ok->assertStatus(202)->assertJsonPath('status', 'queued')
            ->assertJsonPath('import_batch.track_id', $this->a['track']->id)
            ->assertJsonPath('import_batch.level_id', $this->a['level']->id)
            ->assertJsonPath('import_batch.defaults.subject_id', $this->a['subject']->id);
        $this->runAiJob($ok->json('import_id'));
        $batch = ImportBatch::find($ok->json('import_batch.id'));
        $this->assertSame('pending_review', $batch->status);
        $this->assertSame($this->a['track']->id, $batch->meta['defaults']['track_id']);

        $this->actingAs($this->makeUser('root'))
            ->postJson("/api/admin/imports/{$batch->id}/approve", ['status' => 'published'])
            ->assertOk()->assertJsonPath('imported', 1);
        $this->assertDatabaseHas('questions', [
            'subject_id' => $this->a['subject']->id, 'status' => 'published',
        ]);
    }

    public function test_ai_approve_rejects_draft_outside_batch_cascade(): void
    {
        $batch = ImportBatch::create([
            'user_id' => $this->makeUser('root')->id,
            'source' => 'ai',
            'status' => 'pending_review',
            'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
            'draft_questions' => json_encode([[
                'subject_id' => $this->b['subject']->id,
                'chapter_id' => $this->b['chapter']->id,
                'body_en' => 'Tampered?', 'body_bn' => 'ট্যাম্পার?',
                'options' => [
                    ['body_en' => 'Yes', 'body_bn' => 'হ্যাঁ', 'is_correct' => true],
                    ['body_en' => 'No', 'body_bn' => 'না', 'is_correct' => false],
                ],
            ]]),
            'question_count' => 1,
            'meta' => ['defaults' => $this->defaultsA([
                'subject_id' => $this->a['subject']->id,
                'chapter_id' => $this->a['chapter']->id,
            ])],
        ]);

        $res = $this->actingAs($this->makeUser('root'))
            ->postJson("/api/admin/imports/{$batch->id}/approve", []);
        $res->assertStatus(422);
        $this->assertArrayHasKey('questions.0.subject_id', $res->json('error.errors'));
        $this->assertSame(0, Question::count());
        $this->assertSame('pending_review', $batch->refresh()->status);
    }

    public function test_ai_questions_proposal_defaults_applied_validated_and_kept_on_approve(): void
    {
        $this->enableAi();
        $defaults = $this->defaultsA([
            'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
        ]);
        $this->fakeAi(json_encode(['items' => [
            [
                'body_en' => 'No subject in item?', 'body_bn' => 'বিষয় নেই?',
                'options' => [
                    ['body_en' => '4', 'body_bn' => '৪', 'is_correct' => true],
                    ['body_en' => '5', 'body_bn' => '৫', 'is_correct' => false],
                ],
            ],
            [
                'subject_id' => $this->b['subject']->id,
                'body_en' => 'Wrong cascade?', 'body_bn' => 'ভুল?',
                'options' => [
                    ['body_en' => '4', 'body_bn' => '৪', 'is_correct' => true],
                    ['body_en' => '5', 'body_bn' => '৫', 'is_correct' => false],
                ],
            ],
        ]]));

        $res = $this->actingAs($this->makeUser('root'))->postJson('/api/admin/ai-import/questions', [
            'text' => 'What is 2+2? 4',
            'defaults' => $defaults,
        ]);
        $res->assertStatus(202)->assertJsonPath('status', 'queued')
            ->assertJsonPath('defaults.level_id', $this->a['level']->id);
        $importId = $res->json('import_id');
        $this->runAiJob($importId);
        $poll = $this->actingAs($this->makeUser('root'))
            ->getJson("/api/admin/imports/{$importId}")->assertOk()
            ->assertJsonPath('status', 'pending')
            ->assertJsonPath('counts.valid', 1)
            ->assertJsonPath('counts.invalid', 1)
            ->assertJsonPath('proposal.items.0.subject_id', $this->a['subject']->id)
            ->assertJsonPath('proposal.items.0.chapter_id', $this->a['chapter']->id)
            ->assertJsonPath('proposal.defaults.track_id', $this->a['track']->id)
            ->assertJsonPath('defaults.level_id', $this->a['level']->id);
        $this->assertTrue(collect($poll->json('errors'))->contains(
            fn ($e) => $e['index'] === 1 && $e['field'] === 'subject_id'));
        $this->assertSame(0, Question::count());
        $batch = ImportBatch::find($importId);
        $this->assertSame($this->a['track']->id, $batch->meta['defaults']['track_id']);

        $approve = $this->actingAs($this->makeUser('root'))
            ->postJson("/api/admin/imports/{$importId}/approve", []);
        $approve->assertOk()
            ->assertJsonPath('status', 'approved')
            ->assertJsonPath('defaults.subject_id', $this->a['subject']->id)
            ->assertJsonPath('proposal.defaults.chapter_id', $this->a['chapter']->id)
            ->assertJsonPath('proposal.items.0.subject_id', $this->a['subject']->id);

        // The handed-back proposal commits through question import as-is.
        $commit = $this->postImport($approve->json('proposal'));
        $commit->assertCreated()->assertJsonPath('imported', 1);
        $this->assertDatabaseHas('questions', [
            'subject_id' => $this->a['subject']->id,
            'chapter_id' => $this->a['chapter']->id,
        ]);
    }
}
