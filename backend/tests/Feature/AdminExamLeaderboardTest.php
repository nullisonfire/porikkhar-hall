<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\ExamAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class AdminExamLeaderboardTest extends TestCase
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

    private function examPayload(array $overrides = []): array
    {
        return array_merge([
            'title_en' => 'SSC Model Test 1',
            'title_bn' => 'এসএসসি মডেল টেস্ট ১',
            'mode' => 'scheduled',
            'starts_at' => now()->subHour()->toIso8601String(),
            'ends_at' => now()->addDay()->toIso8601String(),
            'duration_minutes' => 30,
            'question_count' => 2,
            'leaderboard_enabled' => true,
            'attempt_limit' => 1,
            'status' => 'active',
        ], $overrides);
    }

    public function test_admin_exam_crud_requires_manage_exams_permission(): void
    {
        $student = $this->makeUser();
        $this->assertErrorEnvelope(
            $this->actingAs($student)->postJson('/api/admin/exams', $this->examPayload()),
            403, 'forbidden',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($student)->getJson('/api/admin/exams'),
            403, 'forbidden',
        );

        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_exams');

        $created = $this->actingAs($admin)->postJson('/api/admin/exams', $this->examPayload());
        $created->assertCreated()->assertJsonPath('exam.mode', 'scheduled')
            ->assertJsonPath('exam.is_open', true);
        $id = $created->json('exam.id');

        $this->actingAs($admin)->getJson('/api/admin/exams?mode=scheduled')
            ->assertOk()->assertJsonPath('meta.total', 1);

        $this->actingAs($admin)->patchJson("/api/admin/exams/{$id}", [
            'title_en' => 'SSC Model Test 1 (revised)', 'leaderboard_enabled' => false,
        ])->assertOk()->assertJsonPath('exam.title_en', 'SSC Model Test 1 (revised)')
            ->assertJsonPath('exam.leaderboard_enabled', false);

        // Scheduled exam without a window is rejected.
        $this->actingAs($admin)->postJson('/api/admin/exams', $this->examPayload([
            'starts_at' => null, 'ends_at' => null,
        ]))->assertStatus(422);
    }

    public function test_student_available_list_and_window_and_attempt_limit_enforcement(): void
    {
        ['level' => $level, 'subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $this->makeQuestion($subject);
        $student = $this->makeUser();

        $open = Exam::create($this->examPayload(['level_id' => $level->id, 'created_by' => $student->id]));
        $upcoming = Exam::create($this->examPayload([
            'title_en' => 'Future exam', 'level_id' => $level->id,
            'starts_at' => now()->addDay(), 'ends_at' => now()->addDays(2),
        ]));
        Exam::create($this->examPayload([
            'title_en' => 'Ended exam', 'level_id' => $level->id,
            'starts_at' => now()->subDays(2), 'ends_at' => now()->subDay(),
        ]));
        Exam::create($this->examPayload([
            'title_en' => 'Draft exam', 'level_id' => $level->id, 'status' => 'draft',
        ]));

        $list = $this->actingAs($student)->getJson('/api/exams/available')->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->all();
        $this->assertContains($open->id, $ids);
        $this->assertContains($upcoming->id, $ids);
        $this->assertCount(2, $ids); // ended + draft excluded
        $openRow = collect($list->json('data'))->firstWhere('id', $open->id);
        $this->assertTrue($openRow['is_open']);
        $this->assertSame(1, $openRow['attempts_remaining']);

        // Upcoming exam cannot be started.
        $this->assertErrorEnvelope(
            $this->actingAs($student)->postJson('/api/exams/attempts', ['exam_id' => $upcoming->id]),
            422, 'exam_not_started',
        );

        // Open exam starts, grades, then the attempt limit blocks a second run.
        $attemptId = $this->actingAs($student)->postJson('/api/exams/attempts', ['exam_id' => $open->id])
            ->assertCreated()->assertJsonPath('attempt.mode', 'scheduled')->json('attempt.id');
        $this->actingAs($student)->postJson("/api/exams/attempts/{$attemptId}/submit", [])
            ->assertOk()->assertJsonPath('attempt.status', 'graded');

        $this->assertErrorEnvelope(
            $this->actingAs($student)->postJson('/api/exams/attempts', ['exam_id' => $open->id]),
            422, 'attempt_limit_reached',
        );
    }

    public function test_leaderboard_disabled_is_403_and_missing_is_404(): void
    {
        $student = $this->makeUser();
        $exam = Exam::create($this->examPayload(['leaderboard_enabled' => false]));

        $this->assertErrorEnvelope(
            $this->actingAs($student)->getJson("/api/exams/{$exam->id}/leaderboard"),
            403, 'leaderboard_disabled',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($student)->getJson('/api/exams/999999/leaderboard'),
            404, 'exam_not_found',
        );
    }

    public function test_leaderboard_orders_best_attempt_per_student_with_privacy(): void
    {
        $exam = Exam::create($this->examPayload());
        $slow = $this->makeUser(); $slow->forceFill(['name' => 'Slow Topper'])->save();
        $fast = $this->makeUser(); $fast->forceFill(['name' => 'Fast Topper'])->save();
        $low = $this->makeUser(); $low->forceFill(['name' => 'Low Scorer'])->save();

        $mk = fn ($user, float $score, int $minutes) => ExamAttempt::create([
            'user_id' => $user->id, 'exam_id' => $exam->id, 'mode' => 'scheduled',
            'status' => 'graded', 'started_at' => now()->subMinutes($minutes + 5),
            'deadline_at' => now()->addMinutes(30), 'submitted_at' => now()->subMinutes(5),
            'score' => $score, 'max_score' => 10, 'correct_count' => (int) $score,
            'wrong_count' => 0, 'skipped_count' => 0,
        ]);
        $mk($slow, 9, 20);
        $mk($fast, 9, 10);          // same score, faster => rank 1
        $mk($fast, 4, 5);           // worse attempt ignored (best per student)
        $mk($low, 3, 5);
        // In-progress attempt must not appear.
        ExamAttempt::create([
            'user_id' => $low->id, 'exam_id' => $exam->id, 'mode' => 'scheduled',
            'status' => 'in_progress', 'started_at' => now(), 'deadline_at' => now()->addMinutes(30),
            'score' => 10, 'max_score' => 10,
        ]);

        $response = $this->actingAs($fast)->getJson("/api/exams/{$exam->id}/leaderboard?per_page=2")
            ->assertOk()->assertJsonPath('meta.total', 3)->assertJsonPath('meta.last_page', 2);

        $rows = $response->json('data');
        $this->assertSame(['Fast Topper', 'Slow Topper'], array_column($rows, 'display_name'));
        $this->assertSame([1, 2], array_column($rows, 'rank'));
        $this->assertTrue($rows[0]['is_me']);
        $this->assertSame(600, $rows[0]['time_seconds']);
        // Privacy: no email / user id anywhere in the payload rows.
        foreach ($rows as $row) {
            $this->assertArrayNotHasKey('email', $row);
            $this->assertArrayNotHasKey('user_id', $row);
        }
        $this->assertStringNotContainsString('@example.com', $response->getContent());

        $page2 = $this->actingAs($fast)->getJson("/api/exams/{$exam->id}/leaderboard?per_page=2&page=2")
            ->assertOk()->json('data');
        $this->assertSame('Low Scorer', $page2[0]['display_name']);
        $this->assertSame(3, $page2[0]['rank']);
    }

    public function test_force_close_archives_exam_and_grades_in_progress_attempts(): void
    {
        ['level' => $level, 'subject' => $subject] = $this->makeCatalog();
        $this->makeQuestion($subject);
        $this->makeQuestion($subject);
        $student = $this->makeUser();
        $exam = Exam::create($this->examPayload(['level_id' => $level->id]));

        $attemptId = $this->actingAs($student)->postJson('/api/exams/attempts', ['exam_id' => $exam->id])
            ->assertCreated()->json('attempt.id');
        $abandoned = ExamAttempt::create([
            'user_id' => $student->id, 'exam_id' => $exam->id, 'mode' => 'scheduled',
            'status' => 'abandoned', 'started_at' => now(), 'deadline_at' => now()->addMinutes(30),
        ]);

        // Permission gate: student and ungranted admin are refused.
        $this->assertErrorEnvelope(
            $this->actingAs($student)->postJson("/api/admin/exams/{$exam->id}/force-close"),
            403, 'forbidden',
        );
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_exams');

        $this->actingAs($admin)->postJson("/api/admin/exams/{$exam->id}/force-close")
            ->assertOk()
            ->assertJsonPath('graded_attempts', 1)
            ->assertJsonPath('exam.status', 'archived');

        $this->assertSame('graded', ExamAttempt::findOrFail($attemptId)->status);
        $this->assertSame('abandoned', $abandoned->refresh()->status);
        $this->assertTrue($exam->refresh()->ends_at->isPast());
        $this->assertDatabaseHas('audit_logs', ['action' => 'exam.force_closed']);

        // Idempotent: second close grades nobody new; new attempts refused.
        $this->actingAs($admin)->postJson("/api/admin/exams/{$exam->id}/force-close")
            ->assertOk()->assertJsonPath('graded_attempts', 0);
        $other = $this->makeUser();
        // Archived exam is not startable (404, no existence leak).
        $this->actingAs($other)->postJson('/api/exams/attempts', ['exam_id' => $exam->id])
            ->assertStatus(404);
    }
}
