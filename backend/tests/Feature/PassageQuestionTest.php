<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\AiImportController;
use App\Jobs\ProcessAiImportJob;
use App\Models\Exam;
use App\Models\FeatureFlag;
use App\Models\Question;
use App\Services\ScoringService;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Passage (stimulus) questions + canonical types:
 * single_choice / multiple_choice / true_false / numeric / passage.
 * Children are never served standalone; counts count children.
 */
class PassageQuestionTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    private array $cat;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        config(['services.gemini.api_key' => null]);
        $this->cat = $this->makeCatalog();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    /** Passage payload with mixed children (single/multiple/true_false/numeric). */
    private function passagePayload(array $overrides = []): array
    {
        return array_merge([
            'subject_id' => $this->cat['subject']->id,
            'chapter_id' => $this->cat['chapter']->id,
            'type' => 'passage',
            'difficulty' => 'hard',
            'access_scope' => 'free',
            'status' => 'published',
            'passage_title_en' => 'The River',
            'passage_title_bn' => 'নদী',
            'passage_en' => 'The river rose by 3 metres. The school closed for 2 days.',
            'passage_bn' => 'নদীর পানি ৩ মিটার বেড়েছিল। স্কুল ২ দিন বন্ধ ছিল।',
            'body_en' => 'Read the passage and answer.',
            'body_bn' => 'উদ্দীপকটি পড়ে উত্তর দিন।',
            'questions' => [
                [
                    'type' => 'mcq', // legacy alias -> single_choice
                    'body_en' => 'How much did the river rise?', 'body_bn' => 'পানি কত বেড়েছিল?',
                    'marks' => 2, 'negative_marks' => 0.5,
                    'explanation_en' => '3 metres.', 'explanation_bn' => '৩ মিটার।',
                    'options' => [
                        ['body_en' => '3 metres', 'body_bn' => '৩ মিটার', 'is_correct' => true],
                        ['body_en' => '2 metres', 'body_bn' => '২ মিটার', 'is_correct' => false],
                    ],
                ],
                [
                    'type' => 'multiple_choice',
                    'body_en' => 'What happened?', 'body_bn' => 'কী ঘটেছিল?',
                    'marks' => 2,
                    'options' => [
                        ['body_en' => 'River rose', 'body_bn' => 'পানি বেড়েছিল', 'is_correct' => true],
                        ['body_en' => 'School closed', 'body_bn' => 'স্কুল বন্ধ', 'is_correct' => true],
                        ['body_en' => 'Bridge fell', 'body_bn' => 'সেতু ভেঙেছে', 'is_correct' => false],
                    ],
                ],
                [
                    'type' => 'true_false',
                    'body_en' => 'The school closed for 2 days.', 'body_bn' => 'স্কুল ২ দিন বন্ধ ছিল।',
                    'options' => [
                        ['body_en' => 'True', 'body_bn' => 'সত্য', 'is_correct' => true],
                        ['body_en' => 'False', 'body_bn' => 'মিথ্যা', 'is_correct' => false],
                    ],
                ],
                [
                    'type' => 'numeric',
                    'body_en' => 'Days closed?', 'body_bn' => 'কত দিন বন্ধ?',
                    'numeric_answer' => 25, 'numeric_tolerance' => 0.5, 'numeric_unit' => 'days',
                    'marks' => 1,
                ],
            ],
        ], $overrides);
    }

    private function createPassage(array $overrides = []): array
    {
        $res = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions', $this->passagePayload($overrides));
        $res->assertCreated();

        return $res->json('data');
    }

    public function test_admin_create_passage_nested_children_with_cascade_defaults(): void
    {
        $data = $this->createPassage();

        $this->assertSame('passage', $data['type']);
        $this->assertNull($data['parent_id']);
        $this->assertSame('The River', $data['passage_title_en']);
        $this->assertSame(4, $data['child_count']);
        $this->assertEquals(6.0, $data['total_marks']); // 2+2+1(default)+1
        $children = $data['questions'];
        $this->assertSame($children, $data['children']);
        $this->assertSame(
            ['single_choice', 'multiple_choice', 'true_false', 'numeric'],
            collect($children)->pluck('type')->all());
        foreach ($children as $i => $child) {
            $this->assertSame($data['id'], $child['parent_id']);
            $this->assertSame($i, $child['sort_order']);
            // Cascade defaults inherited from the parent.
            $this->assertSame($this->cat['subject']->id, $child['subject_id']);
            $this->assertSame($this->cat['chapter']->id, $child['chapter_id']);
            $this->assertSame('hard', $child['difficulty']);
            $this->assertSame('free', $child['access_scope']);
            $this->assertSame('published', $child['status']);
            $this->assertSame('The River', $child['passage']['passage_title_en']);
        }
        $this->assertTrue($children[0]['options'][0]['is_correct']);
        $this->assertEquals(0.5, $children[3]['numeric_tolerance']);
        $this->assertSame('days', $children[3]['numeric_unit']);
        $this->assertSame(5, Question::count());

        // Admin list shows the group once, not its children.
        $list = $this->actingAs($this->makeUser('root'))->getJson('/api/admin/questions');
        $list->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.child_count', 4);
    }

    public function test_passage_validation_errors_point_at_child(): void
    {
        $payload = $this->passagePayload();
        $payload['questions'][1]['options'] = [
            ['body_en' => 'Only', 'body_bn' => 'একটি', 'is_correct' => false],
        ];
        $payload['questions'][3]['numeric_answer'] = null;
        unset($payload['questions'][3]['numeric_answer']);

        $res = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions', $payload);
        $res->assertStatus(422);
        $errors = $res->json('error.errors') ?? $res->json('errors') ?? [];
        $keys = array_keys(is_array($errors) ? $errors : []);
        $this->assertContains('questions.1.options', $keys, json_encode($res->json()));
        $this->assertContains('questions.3.numeric_answer', $keys);
        $this->assertSame(0, Question::count());

        // Passage without children / without passage text is refused.
        $this->actingAs($this->makeUser('root'))->postJson('/api/admin/questions',
            $this->passagePayload(['questions' => []]))->assertStatus(422);
        $noText = $this->passagePayload();
        unset($noText['passage_en'], $noText['passage_bn']);
        $this->actingAs($this->makeUser('root'))->postJson('/api/admin/questions', $noText)
            ->assertStatus(422);
        // Children on a non-passage are refused.
        $this->actingAs($this->makeUser('root'))->postJson('/api/admin/questions', [
            'subject_id' => $this->cat['subject']->id, 'type' => 'single_choice',
            'body_en' => 'Q?', 'questions' => [['body_en' => 'child']],
            'options' => [
                ['body_en' => 'A', 'is_correct' => true],
                ['body_en' => 'B', 'is_correct' => false],
            ],
        ])->assertStatus(422);
    }

    public function test_import_passage_and_preview_child_error_path(): void
    {
        $item = $this->passagePayload();
        unset($item['subject_id'], $item['chapter_id']);
        $defaults = [
            'track_id' => $this->cat['track']->id, 'level_id' => $this->cat['level']->id,
            'subject_id' => $this->cat['subject']->id, 'chapter_id' => $this->cat['chapter']->id,
        ];

        $bad = $item;
        $bad['questions'][0]['options'][1]['is_correct'] = true; // two correct on single
        $preview = $this->actingAs($this->makeUser('root'))->postJson(
            '/api/admin/questions/import/preview',
            ['questions' => [$bad], 'defaults' => $defaults]);
        $preview->assertOk()->assertJsonPath('valid', 0)->assertJsonPath('invalid', 1);
        $paths = collect($preview->json('errors'))->pluck('path')->all();
        $this->assertContains('questions.0.questions.0.options', $paths, json_encode($paths));
        $this->assertSame(0, Question::count(), 'preview must not write');

        $import = $this->actingAs($this->makeUser('root'))->postJson(
            '/api/admin/questions/import',
            ['questions' => [$item], 'defaults' => $defaults]);
        $import->assertCreated()
            ->assertJsonPath('imported', 1)
            ->assertJsonPath('children_imported', 4);
        $parent = Question::query()->where('type', 'passage')->first();
        $this->assertSame(4, $parent->children()->count());
        $this->assertSame($this->cat['subject']->id, $parent->children()->first()->subject_id);
    }

    public function test_bulk_template_all_types_validates_and_imports(): void
    {
        $root = $this->makeUser('root');
        $template = $this->actingAs($root)
            ->getJson('/api/admin/bulk-import/templates/questions')
            ->assertOk()->json('template');
        $types = collect($template['questions'])->pluck('type')->all();
        $this->assertSame(
            ['single_choice', 'multiple_choice', 'true_false', 'numeric', 'passage'], $types);
        $childTypes = collect($template['questions'][4]['questions'])->pluck('type')->all();
        $this->assertSame(
            ['single_choice', 'multiple_choice', 'true_false', 'numeric'], $childTypes);

        // Multi-chapter template: defaults carry track/level/subject
        // (chapter null), each question carries chapter 1 or 2 — map
        // both onto real chapters of the catalog subject.
        $chapter2 = \App\Models\Chapter::create([
            'subject_id' => $this->cat['subject']->id, 'name_en' => 'Template Ch 2',
            'name_bn' => 'টেমপ্লেট অধ্যায় ২', 'slug' => 'template-ch-2-'.uniqid(),
            'sort_order' => 2, 'is_active' => true,
        ]);
        $template['defaults'] = [
            'track_id' => $this->cat['track']->id, 'level_id' => $this->cat['level']->id,
            'subject_id' => $this->cat['subject']->id, 'chapter_id' => null,
        ];
        foreach ($template['questions'] as &$q) {
            $q['subject_id'] = $this->cat['subject']->id;
            $q['track_id'] = $this->cat['track']->id;
            $q['level_id'] = $this->cat['level']->id;
            $q['chapter_id'] = ($q['chapter_id'] ?? 1) === 2
                ? $chapter2->id : $this->cat['chapter']->id;
        }
        unset($q);
        $this->actingAs($this->makeUser('root'))->postJson(
            '/api/admin/questions/import/preview', $template)
            ->assertOk()->assertJsonPath('valid', 5)->assertJsonPath('invalid', 0)
            ->assertJsonPath('errors', []);
        $this->actingAs($this->makeUser('root'))->postJson(
            '/api/admin/questions/import', $template)
            ->assertCreated()->assertJsonPath('imported', 5)
            ->assertJsonPath('children_imported', 4);
        $this->assertSame(9, Question::count());
    }

    public function test_exam_expansion_scoring_and_numeric_tolerance(): void
    {
        $data = $this->createPassage();
        $children = collect($data['questions'])->keyBy('type');
        $this->makeQuestion($this->cat['subject'], ['chapter_id' => $this->cat['chapter']->id]);
        $student = $this->makeUser();

        // Eligible count counts children (4) + standalone (1), not the parent.
        $this->actingAs($student)->getJson(
            '/api/exams/eligible-count?subject_id='.$this->cat['subject']->id)
            ->assertOk()->assertJsonPath('eligible_count', 5);

        $res = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'mode' => 'practice', 'subject_id' => $this->cat['subject']->id,
            'question_count' => 5, 'duration_minutes' => 30,
        ])->assertCreated();
        $questions = collect($res->json('attempt.questions'));
        $this->assertCount(5, $questions);
        $passageQuestions = $questions->where('parent_id', $data['id']);
        $this->assertCount(4, $passageQuestions);
        // Children stay together in sort_order.
        $positions = $passageQuestions->pluck('position')->all();
        $this->assertSame(range(min($positions), min($positions) + 3), $positions);
        foreach ($passageQuestions as $q) {
            $this->assertSame($data['id'], $q['passage']['parent_id']);
            $this->assertStringContainsString('river rose', $q['passage']['passage_en']);
        }
        $this->assertCount(1, $res->json('attempt.passages'));
        $this->assertSame($data['id'], $res->json('attempt.passages.0.parent_id'));
        $this->assertNoKeysRecursive($res->json(),
            ['is_correct', 'correct_option_ids', 'correct_numeric_answer', 'explanation_en']);
        $numeric = $questions->firstWhere('type', 'numeric');
        $this->assertSame('days', $numeric['numeric_unit']);
        $this->assertEquals(0.5, $numeric['numeric_tolerance']);

        $attemptId = $res->json('attempt.id');
        $single = $children['single_choice'];
        $multiple = $children['multiple_choice'];
        $correctSingle = collect($single['options'])->firstWhere('is_correct', true)['id'];
        $correctMultiple = collect($multiple['options'])->where('is_correct', true)->pluck('id')->all();
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/autosave", [
            'answers' => [
                ['question_id' => $single['id'], 'selected_option_ids' => [$correctSingle]],
                ['question_id' => $multiple['id'], 'selected_option_ids' => $correctMultiple],
                // 25.4 is within the 0.5 tolerance (default tolerance would fail).
                ['question_id' => $children['numeric']['id'], 'numeric_answer' => 25.4],
            ],
        ])->assertOk();

        $submit = $this->actingAs($student)
            ->postJson("/api/exams/attempts/{$attemptId}/submit", [])->assertOk();
        $graded = collect($submit->json('attempt.questions'))->keyBy('id');
        $this->assertTrue($graded[$single['id']]['is_correct']);
        $this->assertTrue($graded[$multiple['id']]['is_correct']);
        $this->assertTrue($graded[$children['numeric']['id']]['is_correct']);
        $this->assertEquals(25.0, $graded[$children['numeric']['id']]['correct_numeric_answer']);
        $this->assertSame($data['id'], $graded[$single['id']]['passage']['parent_id']);

        // Pure tolerance semantics: explicit tolerance wins both ways.
        $this->assertTrue(ScoringService::evaluate('numeric', [], null, 25.4, 25, 0.5)['is_correct']);
        $this->assertFalse(ScoringService::evaluate('numeric', [], null, 25.6, 25, 0.5)['is_correct']);
        $this->assertFalse(ScoringService::evaluate('numeric', [], null, 25.4, 25, 0)['is_correct']);
        $this->assertFalse(ScoringService::evaluate('numeric', [], null, 25.4, 25)['is_correct']);
    }

    public function test_bank_grouped_and_reveal_gating(): void
    {
        $data = $this->createPassage();
        $student = $this->makeUser();

        $bank = $this->actingAs($student)->getJson(
            '/api/question-bank?subject_id='.$this->cat['subject']->id)->assertOk();
        $this->assertCount(1, $bank->json('data'));
        $row = $bank->json('data.0');
        $this->assertSame('passage', $row['type']);
        $this->assertCount(4, $row['questions']);
        $this->assertSame(4, $row['child_count']);
        $this->assertNoKeysRecursive($bank->json(),
            ['is_correct', 'correct_option_ids', 'correct_numeric_answer', 'explanation_en']);

        // Reveal by parent id expands to children.
        $reveal = $this->actingAs($student)->postJson('/api/question-bank/reveal',
            ['ids' => [$data['id']]])->assertOk();
        $this->assertCount(4, $reveal->json('data'));
        $this->assertSame($data['id'], $reveal->json('data.0.parent_id'));
        $this->assertNotEmpty($reveal->json('data.0.correct_option_ids'));

        // While an attempt containing the children is running, reveal
        // of those children is withheld (no answer oracle).
        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'mode' => 'practice', 'subject_id' => $this->cat['subject']->id,
            'question_count' => 4, 'duration_minutes' => 30,
        ])->assertCreated();
        $blocked = $this->actingAs($student)->postJson('/api/question-bank/reveal',
            ['ids' => [$data['id']]])->assertOk();
        $this->assertSame([], $blocked->json('data'));

        $this->actingAs($student)->postJson(
            '/api/exams/attempts/'.$attempt->json('attempt.id').'/submit', [])->assertOk();
        $after = $this->actingAs($student)->postJson('/api/question-bank/reveal',
            ['ids' => [$data['questions'][0]['id']]])->assertOk();
        $this->assertCount(1, $after->json('data'));
    }

    public function test_fixed_exam_passage_expands_and_scheduled_review_gates(): void
    {
        $data = $this->createPassage();
        $exam = Exam::create([
            'title_en' => 'Fixed Passage Exam', 'title_bn' => 'পরীক্ষা',
            'mode' => 'scheduled', 'level_id' => $this->cat['level']->id,
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHour(),
            'duration_minutes' => 60, 'question_count' => 1, // group count
            'negative_marking' => false, 'leaderboard_enabled' => true,
            'attempt_limit' => 1, 'status' => 'active',
        ]);
        DB::table('exam_questions')->insert([
            'exam_id' => $exam->id, 'question_id' => $data['id'], 'position' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $student = $this->makeUser();

        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'exam_id' => $exam->id,
        ])->assertCreated();
        $this->assertCount(4, $attempt->json('attempt.questions'));
        $this->assertNoKeysRecursive($attempt->json(),
            ['is_correct', 'correct_option_ids', 'correct_numeric_answer']);

        $attemptId = $attempt->json('attempt.id');
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/submit", [])
            ->assertOk();

        // Before the window ends: no answers anywhere in review.
        $early = $this->actingAs($student)->getJson("/api/exams/scheduled/{$exam->id}/review");
        $this->assertErrorEnvelope($early, 403, 'review_not_available');
        $this->assertStringNotContainsString('correct_option_ids', $early->getContent());

        $exam->forceFill(['ends_at' => now()->subMinute()])->save();
        $review = $this->actingAs($student)->getJson("/api/exams/scheduled/{$exam->id}/review")
            ->assertOk();
        $questions = collect($review->json('questions'));
        $this->assertCount(4, $questions);
        $this->assertSame($data['id'], $questions[0]['passage']['parent_id']);
        $this->assertArrayHasKey('correct_option_ids', $questions[0]);
    }

    public function test_delete_archive_reactivate_group_together(): void
    {
        $data = $this->createPassage();
        $student = $this->makeUser();
        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'mode' => 'practice', 'subject_id' => $this->cat['subject']->id,
            'question_count' => 4, 'duration_minutes' => 30,
        ])->assertCreated();
        $this->actingAs($student)->postJson(
            '/api/exams/attempts/'.$attempt->json('attempt.id').'/submit', [])->assertOk();

        // Attempted group archives together instead of deleting.
        $root = $this->makeUser('root');
        $this->actingAs($root)->deleteJson("/api/admin/questions/{$data['id']}")
            ->assertOk()->assertJsonPath('archived', true)->assertJsonPath('deleted', false);
        $this->assertSame(5, Question::query()->where('status', 'archived')->count());

        // Force delete is blocked by child attempts.
        $force = $this->actingAs($root)->deleteJson("/api/admin/questions/{$data['id']}", [
            'force' => true, 'current_password' => 'password1234',
        ]);
        $this->assertErrorEnvelope($force, 409, 'force_delete_blocked_attempted');
        $this->assertSame(5, Question::count());

        // Reactivating the parent reactivates the children.
        $this->actingAs($root)->putJson("/api/admin/questions/{$data['id']}", [
            'status' => 'published',
        ])->assertOk();
        $this->assertSame(5, Question::query()->where('status', 'published')->count());

        // Unattempted group hard-deletes together.
        $second = $this->createPassage(['passage_title_en' => 'Second']);
        $this->actingAs($this->makeUser('root'))
            ->deleteJson("/api/admin/questions/{$second['id']}")
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertSame(5, Question::count());
        $this->assertSame(0, Question::query()->where('parent_id', $second['id'])->count());
    }

    public function test_wrong_and_favourites_grouped(): void
    {
        $data = $this->createPassage();
        $student = $this->makeUser();
        $attempt = $this->actingAs($student)->postJson('/api/exams/attempts', [
            'mode' => 'practice', 'subject_id' => $this->cat['subject']->id,
            'question_count' => 4, 'duration_minutes' => 30,
        ])->assertCreated();
        $single = $data['questions'][0];
        $wrongOption = collect($single['options'])->firstWhere('is_correct', false)['id'];
        $attemptId = $attempt->json('attempt.id');
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/autosave", [
            'answers' => [['question_id' => $single['id'], 'selected_option_ids' => [$wrongOption]]],
        ])->assertOk();
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/submit", [])
            ->assertOk();

        $wrong = $this->actingAs($student)->getJson('/api/wrong-questions')->assertOk();
        $row = collect($wrong->json('data'))->firstWhere('id', $single['id']);
        $this->assertNotNull($row);
        $this->assertSame($data['id'], $row['parent_id']);
        $this->assertSame('The River', $row['passage']['passage_title_en']);
        $this->assertNotEmpty($row['correct_option_ids']);

        $this->actingAs($student)->postJson('/api/favourites',
            ['question_id' => $data['id']])->assertCreated();
        $favourites = $this->actingAs($student)->getJson('/api/favourites')->assertOk();
        $question = $favourites->json('data.0.question');
        $this->assertSame('passage', $question['type']);
        $this->assertCount(4, $question['questions']);
        $this->assertNoKeysRecursive($favourites->json(),
            ['is_correct', 'correct_option_ids', 'correct_numeric_answer']);
    }

    public function test_ai_proposal_and_draft_passage(): void
    {
        FeatureFlag::query()->where('key', 'ai_import')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
        config(['services.gemini.api_key' => 'test-key']);
        Queue::fake(); // async AI import: drive the job explicitly
        $root = $this->makeUser('root');

        // Generalized proposal: passage + numeric + multiple_choice.
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode(['items' => [
                    [
                        'type' => 'passage', 'body_en' => 'Read.', 'body_bn' => 'পড়ুন।',
                        'passage_en' => 'Stimulus text.', 'passage_bn' => 'উদ্দীপক।',
                        'passage_title_en' => 'Stimulus', 'passage_title_bn' => 'উদ্দীপক',
                        'questions' => [
                            ['type' => 'multiple_choice', 'body_en' => 'Pick?', 'body_bn' => 'বাছুন?',
                                'options' => [
                                    ['body_en' => 'A', 'body_bn' => 'ক', 'is_correct' => true],
                                    ['body_en' => 'B', 'body_bn' => 'খ', 'is_correct' => true],
                                    ['body_en' => 'C', 'body_bn' => 'গ', 'is_correct' => false],
                                ]],
                            ['type' => 'numeric', 'body_en' => 'How many?', 'body_bn' => 'কত?',
                                'numeric_answer' => 7, 'numeric_tolerance' => 0.1, 'numeric_unit' => 'items'],
                        ],
                    ],
                    ['type' => 'true_false', 'body_en' => 'Sky is blue.', 'body_bn' => 'আকাশ নীল।',
                        'options' => [
                            ['body_en' => 'True', 'body_bn' => 'সত্য', 'is_correct' => true],
                            ['body_en' => 'False', 'body_bn' => 'মিথ্যা', 'is_correct' => false],
                        ]],
                ]])]]]]],
            ], 200),
        ]);
        $queued = $this->actingAs($root)->postJson('/api/admin/ai-import/questions', [
            'text' => 'Stimulus text with questions',
            'defaults' => ['subject_id' => $this->cat['subject']->id,
                'chapter_id' => $this->cat['chapter']->id],
        ])->assertStatus(202)->assertJsonPath('status', 'queued');
        (new ProcessAiImportJob($queued->json('import_id')))->handle(app(AiImportController::class));
        $proposal = $this->actingAs($root)
            ->getJson('/api/admin/imports/'.$queued->json('import_id'))->assertOk()
            ->assertJsonPath('status', 'pending');
        $proposal->assertJsonPath('counts.valid', 2)
            ->assertJsonPath('proposal.items.0.type', 'passage')
            ->assertJsonPath('proposal.items.0.questions.0.type', 'multiple_choice')
            ->assertJsonPath('proposal.items.0.questions.1.numeric_answer', 7)
            ->assertJsonPath('proposal.items.1.type', 'true_false');

    }

    public function test_ai_draft_passage_approves_into_group(): void
    {
        FeatureFlag::query()->where('key', 'ai_import')->update(['is_enabled' => true]);
        app(SettingsService::class)->forget();
        config(['services.gemini.api_key' => 'test-key']);
        Queue::fake(); // async AI import: drive the job explicitly
        $root = $this->makeUser('root');
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [['content' => ['parts' => [['text' => json_encode([[
                    'type' => 'passage', 'body_en' => 'Read.', 'body_bn' => 'পড়ুন।',
                    'passage_en' => 'Draft stimulus.', 'passage_bn' => 'খসড়া উদ্দীপক।',
                    'questions' => [[
                        'type' => 'single_choice', 'body_en' => 'Q?', 'body_bn' => 'প্রশ্ন?',
                        'options' => [
                            ['body_en' => 'A', 'body_bn' => 'ক', 'is_correct' => true],
                            ['body_en' => 'B', 'body_bn' => 'খ', 'is_correct' => false],
                        ],
                    ]],
                ]])]]]]],
            ], 200),
        ]);
        $draft = $this->actingAs($root)->postJson('/api/admin/questions/ai-import', [
            'subject_id' => $this->cat['subject']->id,
            'chapter_id' => $this->cat['chapter']->id,
            'text' => 'Draft stimulus with one question',
        ])->assertStatus(202)->assertJsonPath('status', 'queued');
        $batchId = $draft->json('import_batch.id');
        (new ProcessAiImportJob($batchId))->handle(app(AiImportController::class));
        $this->actingAs($root)->postJson("/api/admin/imports/{$batchId}/approve", [])
            ->assertOk();
        $parent = Question::query()->where('type', 'passage')->first();
        $this->assertNotNull($parent);
        $this->assertSame(1, $parent->children()->count());
        $this->assertSame('single_choice', $parent->children()->first()->type);
    }
}
