<?php

namespace Tests\Feature;

use App\Models\AttemptQuestion;
use App\Models\AuditLog;
use App\Models\Chapter;
use App\Models\Exam;
use App\Models\ExamAttempt;
use App\Models\Favourite;
use App\Models\Level;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\QuestionReport;
use App\Models\Subject;
use App\Models\Track;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Taxonomy delete semantics: full scoped usage counts, in-use rows
 * deactivate (archived), unused rows delete, root-only force cascade
 * with step-up, force blocked when questions were attempted, and
 * reactivation via PUT {is_active: true}.
 */
class TaxonomyDeleteTest extends TestCase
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

    private function adminWith(string ...$permissions): User
    {
        $admin = $this->makeUser('admin');
        foreach ($permissions as $permission) {
            $this->grant($admin, $permission);
        }

        return $admin;
    }

    private function makeExam(array $overrides = []): Exam
    {
        return Exam::create(array_merge([
            'title_en' => 'Exam', 'mode' => 'practice', 'status' => 'active',
            'duration_minutes' => 30, 'question_count' => 10,
        ], $overrides));
    }

    /** Record that a student faced $question in an attempt. */
    private function attemptQuestion(User $student, Question $question): void
    {
        $attempt = ExamAttempt::create([
            'user_id' => $student->id, 'exam_id' => null, 'mode' => 'practice',
            'status' => 'submitted', 'started_at' => now()->subHour(),
            'deadline_at' => now()->addHour(), 'submitted_at' => now(),
        ]);
        AttemptQuestion::create([
            'attempt_id' => $attempt->id, 'question_id' => $question->id,
            'position' => 1, 'option_order' => [], 'is_correct' => true,
            'awarded_marks' => 1,
        ]);
    }

    public function test_in_use_track_deactivates_with_full_scoped_usage(): void
    {
        ['track' => $track, 'level' => $level, 'subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $other = $this->makeCatalog(); // unrelated tree must never be counted

        $inChapter = $this->makeQuestion($subject, ['chapter_id' => $chapter->id])['question'];
        $this->makeQuestion($subject); // subject-level, no chapter
        $otherQuestion = $this->makeQuestion($other['subject'], ['chapter_id' => $other['chapter']->id])['question'];

        $this->makeExam(['track_id' => $track->id]);
        $this->makeExam(['level_id' => $level->id]);
        $this->makeExam(['track_id' => $other['track']->id, 'level_id' => $other['level']->id]);
        $plan = $this->makePlan(500, 30, $level->id);
        $this->giveSubscription($this->makeUser(), $level->id, $plan->id);

        // Same question attempted twice still counts once (distinct).
        $student = $this->makeUser();
        $this->attemptQuestion($student, $inChapter);
        $this->attemptQuestion($this->makeUser(), $inChapter);
        $this->attemptQuestion($student, $otherQuestion);

        $admin = $this->adminWith('manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters');

        $trackUsage = [
            'levels' => 1, 'subjects' => 1, 'chapters' => 1, 'questions' => 2,
            'exams' => 1, 'subscription_plans' => 0, 'subscriptions' => 0, 'vouchers' => 0,
            'attempted_questions' => 1,
        ];
        $this->actingAs($admin)->getJson("/api/admin/tracks/{$track->id}")
            ->assertOk()
            ->assertJsonPath('data.usage', $trackUsage)
            ->assertJsonPath('data.counts', $trackUsage);

        // Index rows carry usage + counts too.
        $rows = $this->actingAs($admin)->getJson('/api/admin/tracks')->assertOk()->json('data');
        $row = collect($rows)->firstWhere('id', $track->id);
        $this->assertSame($trackUsage, $row['usage']);
        $this->assertSame($trackUsage, $row['counts']);

        $this->actingAs($admin)->getJson("/api/admin/levels/{$level->id}")
            ->assertOk()
            ->assertJsonPath('data.usage', [
                'subjects' => 1, 'chapters' => 1, 'questions' => 2, 'exams' => 1,
                'subscription_plans' => 1, 'subscriptions' => 1, 'attempted_questions' => 1,
            ]);
        $this->actingAs($admin)->getJson("/api/admin/subjects/{$subject->id}")
            ->assertOk()
            ->assertJsonPath('data.usage', ['chapters' => 1, 'questions' => 2, 'attempted_questions' => 1]);
        $this->actingAs($admin)->getJson("/api/admin/chapters/{$chapter->id}")
            ->assertOk()
            ->assertJsonPath('data.usage', ['questions' => 1, 'attempted_questions' => 1]);

        // Plain delete of an in-use track archives it, deleting nothing.
        $this->actingAs($admin)->deleteJson("/api/admin/tracks/{$track->id}")
            ->assertOk()
            ->assertJsonPath('archived', true)
            ->assertJsonPath('deleted', false)
            ->assertJsonPath('is_active', false)
            ->assertJsonPath('usage', $trackUsage)
            ->assertJsonPath('counts', $trackUsage)
            ->assertJsonPath('data.id', $track->id)
            ->assertJsonPath('data.is_active', false)
            ->assertJsonPath('data.usage', $trackUsage);

        $this->assertDatabaseHas('tracks', ['id' => $track->id, 'is_active' => false]);
        $this->assertDatabaseHas('levels', ['id' => $level->id]);
        $this->assertDatabaseHas('questions', ['id' => $inChapter->id]);
    }

    public function test_unused_rows_delete_with_zero_usage(): void
    {
        $admin = $this->adminWith('manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters');
        // A busy tree exists alongside: seeded questions under its chapter
        // are real use for THAT tree only and must not make empty siblings
        // (or an empty track) look in-use — no false positives at any level.
        ['track' => $track, 'level' => $level, 'subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $this->makeQuestion($subject, ['chapter_id' => $chapter->id]);

        $emptyChapter = Chapter::create([
            'subject_id' => $subject->id, 'name_en' => 'Empty', 'slug' => 'empty-chapter',
            'sort_order' => 9, 'is_active' => true,
        ]);
        $emptySubject = Subject::create([
            'level_id' => $level->id, 'name_en' => 'Empty Subject', 'slug' => 'empty-subject',
            'sort_order' => 9, 'is_active' => true,
        ]);
        $emptyLevel = Level::create([
            'track_id' => $track->id, 'name_en' => 'Empty Level', 'slug' => 'empty-level',
            'sort_order' => 9, 'is_free' => true, 'is_active' => true,
        ]);
        $emptyTrack = Track::create([
            'name_en' => 'Empty Track', 'slug' => 'empty-track', 'sort_order' => 9, 'is_active' => true,
        ]);

        // Leaf chapter with no questions hard-deletes.
        $this->actingAs($admin)->deleteJson("/api/admin/chapters/{$emptyChapter->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('archived', false)
            ->assertJsonPath('usage', ['questions' => 0, 'attempted_questions' => 0])
            ->assertJsonPath('counts', ['questions' => 0, 'attempted_questions' => 0]);
        $this->assertDatabaseMissing('chapters', ['id' => $emptyChapter->id]);

        // Leaf subject with no chapters/questions hard-deletes.
        $this->actingAs($admin)->deleteJson("/api/admin/subjects/{$emptySubject->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('archived', false)
            ->assertJsonPath('usage', ['chapters' => 0, 'questions' => 0, 'attempted_questions' => 0]);
        $this->assertDatabaseMissing('subjects', ['id' => $emptySubject->id]);

        // Leaf level with no subjects/exams/plans/subscriptions hard-deletes.
        $this->actingAs($admin)->deleteJson("/api/admin/levels/{$emptyLevel->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('archived', false)
            ->assertJsonPath('usage', [
                'subjects' => 0, 'chapters' => 0, 'questions' => 0, 'exams' => 0,
                'subscription_plans' => 0, 'subscriptions' => 0, 'attempted_questions' => 0,
            ]);
        $this->assertDatabaseMissing('levels', ['id' => $emptyLevel->id]);

        // Leaf track with nothing under it hard-deletes.
        $this->actingAs($admin)->deleteJson("/api/admin/tracks/{$emptyTrack->id}")
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('archived', false)
            ->assertJsonPath('usage', [
                'levels' => 0, 'subjects' => 0, 'chapters' => 0, 'questions' => 0,
                'exams' => 0, 'subscription_plans' => 0, 'subscriptions' => 0, 'vouchers' => 0,
                'attempted_questions' => 0,
            ]);
        $this->assertDatabaseMissing('tracks', ['id' => $emptyTrack->id]);

        // The busy tree was never touched.
        $this->assertDatabaseHas('tracks', ['id' => $track->id, 'is_active' => true]);
        $this->assertDatabaseHas('chapters', ['id' => $chapter->id, 'is_active' => true]);
    }

    public function test_in_use_children_archive_with_explaining_counts(): void
    {
        $admin = $this->adminWith('manage_levels', 'manage_subjects', 'manage_chapters');
        ['level' => $level, 'subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        // Seeded question under the chapter = real use; counts must say so.
        $question = $this->makeQuestion($subject, ['chapter_id' => $chapter->id])['question'];

        // Chapter: archived because questions=1.
        $this->actingAs($admin)->deleteJson("/api/admin/chapters/{$chapter->id}")
            ->assertOk()
            ->assertJsonPath('archived', true)
            ->assertJsonPath('deleted', false)
            ->assertJsonPath('is_active', false)
            ->assertJsonPath('usage', ['questions' => 1, 'attempted_questions' => 0])
            ->assertJsonPath('data.is_active', false);
        $this->assertDatabaseHas('chapters', ['id' => $chapter->id, 'is_active' => false]);
        $this->assertDatabaseHas('questions', ['id' => $question->id]);

        // Subject: archived because chapters=1, questions=1.
        $this->actingAs($admin)->deleteJson("/api/admin/subjects/{$subject->id}")
            ->assertOk()
            ->assertJsonPath('archived', true)
            ->assertJsonPath('deleted', false)
            ->assertJsonPath('usage', ['chapters' => 1, 'questions' => 1, 'attempted_questions' => 0]);
        $this->assertDatabaseHas('subjects', ['id' => $subject->id, 'is_active' => false]);

        // Level: archived because subjects/chapters/questions below it.
        $this->actingAs($admin)->deleteJson("/api/admin/levels/{$level->id}")
            ->assertOk()
            ->assertJsonPath('archived', true)
            ->assertJsonPath('deleted', false)
            ->assertJsonPath('usage', [
                'subjects' => 1, 'chapters' => 1, 'questions' => 1, 'exams' => 0,
                'subscription_plans' => 0, 'subscriptions' => 0, 'attempted_questions' => 0,
            ]);
        $this->assertDatabaseHas('levels', ['id' => $level->id, 'is_active' => false]);
        $this->assertDatabaseHas('questions', ['id' => $question->id]);
    }

    public function test_non_root_force_delete_is_forbidden(): void
    {
        ['track' => $track, 'subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $admin = $this->adminWith('manage_tracks');

        $error = $this->assertErrorEnvelope(
            $this->actingAs($admin)->deleteJson("/api/admin/tracks/{$track->id}", [
                'force' => true, 'current_password' => 'password1234',
            ]),
            403, 'force_delete_forbidden',
        );
        $this->assertSame(1, $error['usage']['questions']);

        $this->assertDatabaseHas('tracks', ['id' => $track->id, 'is_active' => true]);
        $this->assertSame(1, Question::count());
    }

    public function test_root_force_cascades_unattempted_tree(): void
    {
        ['track' => $track, 'level' => $level, 'subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $other = $this->makeCatalog();
        $question = $this->makeQuestion($subject, ['chapter_id' => $chapter->id])['question'];
        $otherQuestion = $this->makeQuestion($other['subject'])['question'];
        $student = $this->makeUser();
        Favourite::create(['user_id' => $student->id, 'question_id' => $question->id]);
        QuestionReport::create(['user_id' => $student->id, 'question_id' => $question->id, 'reason' => 'typo']);
        $exam = $this->makeExam(['track_id' => $track->id, 'level_id' => $level->id]);
        $plan = $this->makePlan(500, 30, $level->id);
        $subscription = $this->giveSubscription($student, $level->id, $plan->id);
        $root = $this->makeUser('root');

        // Step-up: stale confirmation + wrong password is refused.
        $this->assertErrorEnvelope(
            $this->withSession(['auth_confirmed_at' => time() - 1000])
                ->actingAs($root)->deleteJson("/api/admin/tracks/{$track->id}", [
                    'force' => true, 'current_password' => 'not-the-password',
                ]),
            403, 'step_up_required',
        );
        $this->assertDatabaseHas('tracks', ['id' => $track->id]);

        $usage = [
            'levels' => 1, 'subjects' => 1, 'chapters' => 1, 'questions' => 1,
            'exams' => 1, 'subscription_plans' => 0, 'subscriptions' => 0, 'vouchers' => 0,
            'attempted_questions' => 0,
        ];
        $this->withSession(['auth_confirmed_at' => time() - 1000])
            ->actingAs($root)->deleteJson("/api/admin/tracks/{$track->id}", [
                'force' => true, 'current_password' => 'password1234',
            ])
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('forced', true)
            ->assertJsonPath('archived', false)
            ->assertJsonPath('usage', $usage)
            ->assertJsonPath('counts', $usage);

        $this->assertDatabaseMissing('tracks', ['id' => $track->id]);
        $this->assertDatabaseMissing('levels', ['id' => $level->id]);
        $this->assertDatabaseMissing('subjects', ['id' => $subject->id]);
        $this->assertDatabaseMissing('chapters', ['id' => $chapter->id]);
        $this->assertDatabaseMissing('questions', ['id' => $question->id]);
        $this->assertSame(0, QuestionOption::where('question_id', $question->id)->count());
        $this->assertSame(0, Favourite::where('question_id', $question->id)->count());
        $this->assertSame(0, QuestionReport::where('question_id', $question->id)->count());

        // nullOnDelete references survive, unlinked.
        $this->assertDatabaseHas('exams', ['id' => $exam->id, 'track_id' => null, 'level_id' => null]);
        $this->assertDatabaseHas('subscription_plans', ['id' => $plan->id, 'level_id' => null]);
        $this->assertDatabaseHas('subscriptions', ['id' => $subscription->id, 'level_id' => null]);

        // Unrelated tree untouched.
        $this->assertDatabaseHas('tracks', ['id' => $other['track']->id]);
        $this->assertDatabaseHas('questions', ['id' => $otherQuestion->id]);

        $log = AuditLog::query()->where('action', 'taxonomy.force_deleted')
            ->where('subject_id', $track->id)->first();
        $this->assertNotNull($log);
        $meta = is_array($log->meta) ? $log->meta : (array) json_decode((string) $log->meta, true);
        $this->assertSame('tracks', $meta['resource']);
        $this->assertSame($track->name_en, $meta['name']);
        $this->assertSame($usage, $meta['usage']);
    }

    public function test_root_force_via_query_string_on_chapter(): void
    {
        ['subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $question = $this->makeQuestion($subject, ['chapter_id' => $chapter->id])['question'];
        $root = $this->makeUser('root');

        $this->actingAs($root)
            ->deleteJson("/api/admin/chapters/{$chapter->id}?force=true", ['current_password' => 'password1234'])
            ->assertOk()
            ->assertJsonPath('deleted', true)
            ->assertJsonPath('forced', true)
            ->assertJsonPath('usage', ['questions' => 1, 'attempted_questions' => 0]);

        $this->assertDatabaseMissing('chapters', ['id' => $chapter->id]);
        $this->assertDatabaseMissing('questions', ['id' => $question->id]);
        $this->assertDatabaseHas('subjects', ['id' => $subject->id]);
    }

    public function test_root_force_blocked_when_questions_attempted(): void
    {
        ['track' => $track, 'level' => $level, 'subject' => $subject, 'chapter' => $chapter] = $this->makeCatalog();
        $question = $this->makeQuestion($subject, ['chapter_id' => $chapter->id])['question'];
        $this->attemptQuestion($this->makeUser(), $question);
        $root = $this->makeUser('root');

        $error = $this->assertErrorEnvelope(
            $this->actingAs($root)->deleteJson("/api/admin/tracks/{$track->id}", [
                'force' => true, 'current_password' => 'password1234',
            ]),
            409, 'force_delete_blocked_attempted',
        );
        $this->assertSame(1, $error['usage']['attempted_questions']);
        $this->assertSame(1, $error['counts']['attempted_questions']);

        // Nothing deleted, not even deactivated; results history intact.
        $this->assertDatabaseHas('tracks', ['id' => $track->id, 'is_active' => true]);
        $this->assertDatabaseHas('levels', ['id' => $level->id]);
        $this->assertDatabaseHas('subjects', ['id' => $subject->id]);
        $this->assertDatabaseHas('chapters', ['id' => $chapter->id]);
        $this->assertDatabaseHas('questions', ['id' => $question->id]);
        $this->assertSame(1, AttemptQuestion::where('question_id', $question->id)->count());
    }

    public function test_reactivate_via_put_is_active(): void
    {
        ['track' => $track, 'subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $admin = $this->adminWith('manage_tracks');

        $this->actingAs($admin)->deleteJson("/api/admin/tracks/{$track->id}")
            ->assertOk()->assertJsonPath('archived', true);
        $this->assertDatabaseHas('tracks', ['id' => $track->id, 'is_active' => false]);

        $this->actingAs($admin)->putJson("/api/admin/tracks/{$track->id}", ['is_active' => true])
            ->assertOk()
            ->assertJsonPath('data.id', $track->id)
            ->assertJsonPath('data.is_active', true)
            ->assertJsonPath('data.usage.questions', 1);
        $this->assertDatabaseHas('tracks', ['id' => $track->id, 'is_active' => true]);
    }
}
