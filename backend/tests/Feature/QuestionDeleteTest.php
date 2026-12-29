<?php

namespace Tests\Feature;

use App\Models\AttemptQuestion;
use App\Models\AuditLog;
use App\Models\ExamAttempt;
use App\Models\Favourite;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Question delete semantics: unattempted hard-deletes, attempted
 * archives with usage counts, root-only force delete with step-up,
 * force blocked (409) when attempted so attempt snapshots/results
 * survive, and unarchive via PUT {status}.
 */
class QuestionDeleteTest extends TestCase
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

    private function admin(): User
    {
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_questions');

        return $admin;
    }

    /** Record that a student faced $question in an attempt. */
    private function attemptQuestion(User $student, Question $question): AttemptQuestion
    {
        $attempt = ExamAttempt::create([
            'user_id' => $student->id, 'exam_id' => null, 'mode' => 'practice',
            'status' => 'submitted', 'started_at' => now()->subHour(),
            'deadline_at' => now()->addHour(), 'submitted_at' => now(),
        ]);

        return AttemptQuestion::create([
            'attempt_id' => $attempt->id, 'question_id' => $question->id,
            'position' => 1, 'option_order' => [], 'is_correct' => true,
            'awarded_marks' => 1,
        ]);
    }

    public function test_unattempted_question_hard_deletes_with_usage(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($subject);
        $student = $this->makeUser('student');
        Favourite::create(['user_id' => $student->id, 'question_id' => $question->id]);
        QuestionReport::create(['user_id' => $student->id, 'question_id' => $question->id,
            'reason' => 'typo', 'status' => 'open']);

        $this->actingAs($this->admin())
            ->deleteJson("/api/admin/questions/{$question->id}")
            ->assertOk()
            ->assertJsonPath('archived', false)
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('usage.attempts', 0)
            ->assertJsonPath('usage.favourites', 1)
            ->assertJsonPath('usage.reports', 1)
            ->assertJsonPath('counts.favourites', 1);

        $this->assertDatabaseMissing('questions', ['id' => $question->id]);
        $this->assertSame(0, QuestionOption::where('question_id', $question->id)->count());
        $this->assertSame(0, Favourite::where('question_id', $question->id)->count());
        $this->assertSame(0, QuestionReport::where('question_id', $question->id)->count());
    }

    public function test_attempted_question_archives_with_usage(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($subject);
        $student = $this->makeUser('student');
        $this->attemptQuestion($student, $question);
        $this->attemptQuestion($this->makeUser('student'), $question);
        Favourite::create(['user_id' => $student->id, 'question_id' => $question->id]);

        $this->actingAs($this->admin())
            ->deleteJson("/api/admin/questions/{$question->id}")
            ->assertOk()
            ->assertJsonPath('archived', true)
            ->assertJsonPath('deleted', false)
            ->assertJsonPath('usage.attempts', 2)
            ->assertJsonPath('usage.favourites', 1)
            ->assertJsonPath('usage.reports', 0)
            ->assertJsonPath('counts.attempts', 2)
            ->assertJsonPath('data.status', 'archived');

        $this->assertSame('archived', $question->refresh()->status);
        $this->assertSame(2, AttemptQuestion::where('question_id', $question->id)->count());
    }

    public function test_non_root_force_delete_is_forbidden(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($subject);

        $this->actingAs($this->admin())
            ->deleteJson("/api/admin/questions/{$question->id}", [
                'force' => true, 'current_password' => 'password1234',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'force_delete_forbidden')
            ->assertJsonPath('error.usage.attempts', 0);

        $this->assertDatabaseHas('questions', ['id' => $question->id]);
    }

    public function test_root_force_deletes_unattempted_question(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($subject);
        $student = $this->makeUser('student');
        Favourite::create(['user_id' => $student->id, 'question_id' => $question->id]);
        $root = $this->makeUser('root');

        // Wrong step-up password blocks even root.
        $this->actingAs($root)
            ->deleteJson("/api/admin/questions/{$question->id}", [
                'force' => true, 'current_password' => 'not-the-password',
            ])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'step_up_required');
        $this->assertDatabaseHas('questions', ['id' => $question->id]);

        $this->actingAs($root)
            ->deleteJson("/api/admin/questions/{$question->id}", [
                'force' => true, 'current_password' => 'password1234',
            ])
            ->assertOk()
            ->assertJsonPath('archived', false)
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('forced', true)
            ->assertJsonPath('usage.favourites', 1);

        $this->assertDatabaseMissing('questions', ['id' => $question->id]);
        $this->assertSame(0, QuestionOption::where('question_id', $question->id)->count());
        $this->assertSame(0, Favourite::where('question_id', $question->id)->count());
        $this->assertTrue(AuditLog::query()
            ->where('action', 'questions.force_deleted')
            ->where('subject_id', $question->id)->exists());
    }

    public function test_root_force_on_attempted_question_is_blocked_and_deletes_nothing(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($subject, ['status' => 'published']);
        $student = $this->makeUser('student');
        $snapshot = $this->attemptQuestion($student, $question);
        Favourite::create(['user_id' => $student->id, 'question_id' => $question->id]);
        QuestionReport::create(['user_id' => $student->id, 'question_id' => $question->id,
            'reason' => 'wrong key', 'status' => 'open']);

        $this->actingAs($this->makeUser('root'))
            ->deleteJson("/api/admin/questions/{$question->id}", [
                'force' => true, 'current_password' => 'password1234',
            ])
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'force_delete_blocked_attempted')
            ->assertJsonPath('error.usage.attempts', 1)
            ->assertJsonPath('error.usage.favourites', 1)
            ->assertJsonPath('error.counts.reports', 1);

        // Nothing deleted, nothing archived: results history intact.
        $this->assertSame('published', $question->refresh()->status);
        $this->assertDatabaseHas('attempt_questions', ['id' => $snapshot->id]);
        $this->assertSame(2, QuestionOption::where('question_id', $question->id)->count());
        $this->assertSame(1, Favourite::where('question_id', $question->id)->count());
        $this->assertSame(1, QuestionReport::where('question_id', $question->id)->count());
    }

    public function test_archived_question_unarchives_via_put_status(): void
    {
        ['subject' => $subject] = $this->makeCatalog();
        ['question' => $question] = $this->makeQuestion($subject);
        $this->attemptQuestion($this->makeUser('student'), $question);
        $admin = $this->admin();

        $this->actingAs($admin)->deleteJson("/api/admin/questions/{$question->id}")
            ->assertOk()->assertJsonPath('archived', true);
        $this->assertSame('archived', $question->refresh()->status);

        $this->actingAs($admin)
            ->putJson("/api/admin/questions/{$question->id}", ['status' => 'published'])
            ->assertOk()
            ->assertJsonPath('data.status', 'published');
        $this->assertSame('published', $question->refresh()->status);

        // Archive again, restore to active the same way.
        $this->actingAs($admin)->deleteJson("/api/admin/questions/{$question->id}")
            ->assertOk()->assertJsonPath('archived', true);
        $this->actingAs($admin)
            ->putJson("/api/admin/questions/{$question->id}", ['status' => 'active'])
            ->assertOk()
            ->assertJsonPath('data.status', 'active');
        $this->assertSame('active', $question->refresh()->status);
    }
}
