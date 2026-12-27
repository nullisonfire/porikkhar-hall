<?php

namespace Tests\Feature;

use App\Models\ExamAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class ExamFlowTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    /** Keys that must never appear before grading (exact key names). */
    private array $answerKeys = [
        'is_correct', 'explanation', 'explanation_en', 'explanation_bn',
        'numeric_answer', 'correct_numeric_answer', 'correct_option_ids',
        'awarded_marks',
    ];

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

    public function test_create_attempt_response_contains_no_answer_keys_anywhere(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject, ['numeric_answer' => 42]);
        $this->makeQuestion($subject, ['type' => 'numeric', 'numeric_answer' => 30], []);
        $user = $this->makeUser();

        $response = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'mode' => 'practice',
            'subject_id' => $subject->id,
            'question_count' => 2,
            'duration_minutes' => 10,
        ]);

        $response->assertCreated()
            ->assertJsonPath('attempt.status', 'in_progress')
            ->assertJsonPath('attempt.question_count', 2);
        $this->assertNoKeysRecursive($response->json(), $this->answerKeys);
        // Explanation text must not leak as a value either.
        $this->assertStringNotContainsString('Because reasons', $response->getContent());

        // Resuming the in-progress attempt is equally safe.
        $attemptId = $response->json('attempt.id');
        $show = $this->actingAs($user)->getJson("/api/exams/attempts/{$attemptId}");
        $show->assertOk();
        $this->assertNoKeysRecursive($show->json(), $this->answerKeys);
    }

    public function test_subscription_questions_excluded_without_and_included_with_subscription(): void
    {
        ['level' => $level, 'subject' => $subject] = $this->makeCatalog();
        ['question' => $paid] = $this->makeQuestion($subject, ['access_scope' => 'subscription']);
        $user = $this->makeUser();

        // Only a subscription question exists: nothing available for free.
        $this->assertErrorEnvelope($this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 5,
        ]), 422, 'no_questions_available');

        $this->giveSubscription($user, levelId: $level->id);

        $response = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 5,
        ]);
        $response->assertCreated();
        $ids = collect($response->json('attempt.questions'))->pluck('id')->all();
        $this->assertContains($paid->id, $ids);
    }

    public function test_single_active_attempt_conflict_409(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $user = $this->makeUser();

        $first = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 1, 'duration_minutes' => 30,
        ]);
        $first->assertCreated();

        $error = $this->assertErrorEnvelope($this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 1,
        ]), 409, 'active_attempt_exists');
        $this->assertSame($first->json('attempt.id'), $error['attempt_id'] ?? null);
        $this->assertSame(1, ExamAttempt::where('user_id', $user->id)->count());
    }

    public function test_autosave_after_deadline_is_rejected_and_attempt_auto_graded(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question, 'options' => $options] = $this->makeQuestion($subject);
        $user = $this->makeUser();

        $attemptId = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 1, 'duration_minutes' => 1,
        ])->assertCreated()->json('attempt.id');

        $this->travel(2)->minutes();

        $this->assertErrorEnvelope($this->actingAs($user)->postJson(
            "/api/exams/attempts/{$attemptId}/autosave",
            ['answers' => [[
                'question_id' => $question->id,
                'selected_option_ids' => [$options[0]->id],
            ]]],
        ), 422, 'attempt_expired');

        $this->assertSame('graded', ExamAttempt::find($attemptId)->status);
    }

    public function test_submit_scoring_negative_marking_multiple_choice_exact_set_and_numeric(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        // +2 when correct
        $q1 = $this->makeQuestion($subject, ['marks' => 2, 'negative_marks' => 0.5]);
        // answered wrong: -0.25
        $q2 = $this->makeQuestion($subject, ['marks' => 1, 'negative_marks' => 0.25]);
        // multiple_choice exact set: +2
        $q3 = $this->makeQuestion($subject,
            ['type' => 'multiple_choice', 'marks' => 2, 'negative_marks' => 0.5],
            [['A', true], ['B', true], ['C', false]]);
        // multiple_choice partial set (missing one correct): wrong, -0.5
        $q4 = $this->makeQuestion($subject,
            ['type' => 'multiple_choice', 'marks' => 1, 'negative_marks' => 0.5],
            [['A', true], ['B', true], ['C', false]]);
        // numeric within tolerance: +1
        $q5 = $this->makeQuestion($subject,
            ['type' => 'numeric', 'marks' => 1, 'negative_marks' => 0.25, 'numeric_answer' => 30],
            []);
        $user = $this->makeUser();

        $attemptId = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 5, 'duration_minutes' => 30,
        ])->assertCreated()->json('attempt.id');

        $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/autosave", [
            'answers' => [
                ['question_id' => $q1['question']->id, 'selected_option_ids' => [$q1['options'][0]->id]],
                ['question_id' => $q2['question']->id, 'selected_option_ids' => [$q2['options'][1]->id]],
                ['question_id' => $q3['question']->id, 'selected_option_ids' => [$q3['options'][1]->id, $q3['options'][0]->id]],
                ['question_id' => $q4['question']->id, 'selected_option_ids' => [$q4['options'][0]->id]],
                ['question_id' => $q5['question']->id, 'numeric_answer' => 30.0005],
            ],
        ])->assertOk();

        $submit = $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/submit", [
            'idempotency_key' => 'submit-key-1',
        ]);
        $submit->assertOk()
            ->assertJsonPath('attempt.status', 'graded')
            ->assertJsonPath('attempt.correct_count', 3)
            ->assertJsonPath('attempt.wrong_count', 2)
            ->assertJsonPath('attempt.skipped_count', 0);
        $this->assertEqualsWithDelta(4.25, $submit->json('attempt.score'), 0.001);
        $this->assertEqualsWithDelta(7.0, $submit->json('attempt.max_score'), 0.001);
    }

    public function test_idempotent_submit_same_score_and_review_contains_explanations(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        $q = $this->makeQuestion($subject, ['marks' => 2, 'negative_marks' => 0.5]);
        $user = $this->makeUser();

        $attemptId = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 1, 'duration_minutes' => 30,
        ])->assertCreated()->json('attempt.id');

        $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/autosave", [
            'answers' => [[
                'question_id' => $q['question']->id,
                'selected_option_ids' => [$q['options'][1]->id], // wrong
            ]],
        ])->assertOk();

        $first = $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/submit", [
            'idempotency_key' => 'key-a',
        ])->assertOk();
        $this->assertEqualsWithDelta(-0.5, $first->json('attempt.score'), 0.001);

        // Resubmit (even with a different key) returns the same graded result.
        $second = $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/submit", [
            'idempotency_key' => 'key-b',
        ])->assertOk();
        $this->assertSame($first->json('attempt.score'), $second->json('attempt.score'));
        $this->assertSame($first->json('attempt.correct_count'), $second->json('attempt.correct_count'));
        $this->assertSame($first->json('attempt.wrong_count'), $second->json('attempt.wrong_count'));

        // Review after grading exposes explanations and correct answers.
        $review = $this->actingAs($user)->getJson("/api/exams/attempts/{$attemptId}");
        $review->assertOk()->assertJsonPath('attempt.status', 'graded');
        $question = collect($review->json('attempt.questions'))->firstWhere('id', $q['question']->id);
        $this->assertSame('Because reasons.', $question['explanation_en']);
        $this->assertFalse($question['is_correct']);
        $this->assertContains($q['options'][0]->id, $question['correct_option_ids']);
        $correctFlags = collect($question['options'])->pluck('is_correct', 'id');
        $this->assertTrue($correctFlags[$q['options'][0]->id]);
        $this->assertFalse($correctFlags[$q['options'][1]->id]);
    }

    public function test_attempt_ownership_idor_returns_404(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($subject);
        $owner = $this->makeUser();
        $other = $this->makeUser();

        $attemptId = $this->actingAs($owner)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 1, 'duration_minutes' => 30,
        ])->assertCreated()->json('attempt.id');

        $this->assertErrorEnvelope(
            $this->actingAs($other)->getJson("/api/exams/attempts/{$attemptId}"),
            404, 'attempt_not_found',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($other)->postJson("/api/exams/attempts/{$attemptId}/autosave", [
                'answers' => [['question_id' => $question->id, 'selected_option_ids' => []]],
            ]),
            404, 'attempt_not_found',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($other)->postJson("/api/exams/attempts/{$attemptId}/submit"),
            404, 'attempt_not_found',
        );
        $this->assertSame('in_progress', ExamAttempt::find($attemptId)->status);
    }

    public function test_history_lists_only_own_graded_attempts_and_favourites_are_safe(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        $q = $this->makeQuestion($subject);
        $user = $this->makeUser();
        $other = $this->makeUser();

        $attemptId = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'subject_id' => $subject->id, 'question_count' => 1, 'duration_minutes' => 30,
        ])->assertCreated()->json('attempt.id');

        // In-progress attempts are not history yet.
        $this->actingAs($user)->getJson('/api/exams/history')
            ->assertOk()->assertJsonPath('meta.total', 0);

        $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/submit")->assertOk();

        $history = $this->actingAs($user)->getJson('/api/exams/history');
        $history->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertSame($attemptId, $history->json('data.0.id'));

        $this->actingAs($other)->getJson('/api/exams/history')
            ->assertOk()->assertJsonPath('meta.total', 0);

        // Favourites: add, list (no answer keys), remove.
        $this->actingAs($user)->postJson('/api/favourites', ['question_id' => $q['question']->id])
            ->assertCreated();
        $favourites = $this->actingAs($user)->getJson('/api/favourites');
        $favourites->assertOk()->assertJsonPath('meta.total', 1);
        $this->assertNoKeysRecursive($favourites->json(), $this->answerKeys);

        $this->actingAs($user)->deleteJson('/api/favourites/'.$q['question']->id)->assertOk();
        $this->actingAs($user)->getJson('/api/favourites')
            ->assertOk()->assertJsonPath('meta.total', 0);
    }
}
