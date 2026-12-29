<?php

namespace Tests\Feature;

use App\Models\Question;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Live regression (2026-12-29): import sent defaults
 * {track_id, level_id, subject_id} with chapter-only items, response
 * resolved the full cascade, 60 published+subscription questions
 * imported — yet editor/exam still did not recognize them.
 */
class CascadeRecognitionTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    private array $a;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        $this->a = $this->makeCatalog();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    private function importChapterOnly(int $count = 3): array
    {
        $items = [];
        for ($i = 0; $i < $count; $i++) {
            $items[] = [
                'chapter_id' => $this->a['chapter']->id,
                'body_en' => "Accounting question {$i}?",
                'body_bn' => 'হিসাববিজ্ঞান প্রশ্ন?',
                'type' => 'single_choice',
                'difficulty' => 'easy',
                'access_scope' => 'subscription',
                'status' => 'published',
                'marks' => 1,
                'negative_marks' => 0,
                'options' => [
                    ['body_en' => 'Right', 'body_bn' => 'ঠিক', 'is_correct' => true],
                    ['body_en' => 'Wrong', 'body_bn' => 'ভুল', 'is_correct' => false],
                ],
            ];
        }

        $response = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/questions/import', [
                'questions' => $items,
                'defaults' => [
                    'track_id' => $this->a['track']->id,
                    'level_id' => $this->a['level']->id,
                    'subject_id' => $this->a['subject']->id,
                ],
            ]);
        $response->assertCreated()->assertJsonPath('imported', $count);

        return $response->json('ids');
    }

    public function test_editor_and_bank_recognize_imported_cascade(): void
    {
        $ids = $this->importChapterOnly();
        $root = $this->makeUser('root');

        $show = $this->actingAs($root)->getJson("/api/admin/questions/{$ids[0]}");
        $show->assertOk()
            ->assertJsonPath('data.track_id', $this->a['track']->id)
            ->assertJsonPath('data.level_id', $this->a['level']->id)
            ->assertJsonPath('data.subject_id', $this->a['subject']->id)
            ->assertJsonPath('data.chapter_id', $this->a['chapter']->id);

        foreach (['track_id' => $this->a['track']->id, 'level_id' => $this->a['level']->id] as $param => $value) {
            $list = $this->actingAs($root)->getJson("/api/admin/questions?{$param}={$value}&per_page=100");
            $list->assertOk();
            $this->assertEqualsCanonicalizing(
                $ids,
                collect($list->json('data'))->pluck('id')->all(),
                "bank filter {$param} must contain imported questions",
            );
            $row = collect($list->json('data'))->firstWhere('id', $ids[0]);
            $this->assertSame($this->a['track']->id, $row['track_id']);
            $this->assertSame($this->a['level']->id, $row['level_id']);
        }
    }

    public function test_root_exam_recognizes_subscription_questions_without_plan(): void
    {
        $ids = $this->importChapterOnly();
        $root = $this->makeUser('root');

        $this->actingAs($root)
            ->getJson('/api/exams/eligible-count?level_id='.$this->a['level']->id
                .'&subject_id='.$this->a['subject']->id)
            ->assertOk()
            ->assertJsonPath('eligible_count', count($ids))
            ->assertJsonPath('locked_count', 0);

        $attempt = $this->actingAs($root)->postJson('/api/exams/attempts', [
            'mode' => 'practice',
            'level_id' => $this->a['level']->id,
            'subject_id' => $this->a['subject']->id,
            'question_count' => count($ids),
        ]);
        $attempt->assertCreated();
        $picked = DB::table('attempt_questions')
            ->where('attempt_id', $attempt->json('attempt.id'))
            ->pluck('question_id')->map(fn ($id) => (int) $id)->all();
        $this->assertEqualsCanonicalizing($ids, $picked);
    }

    public function test_student_without_plan_sees_locked_count_not_silent_zero(): void
    {
        $ids = $this->importChapterOnly();
        $student = $this->makeUser('student');

        $this->actingAs($student)
            ->getJson('/api/exams/eligible-count?level_id='.$this->a['level']->id
                .'&subject_id='.$this->a['subject']->id)
            ->assertOk()
            ->assertJsonPath('eligible_count', 0)
            ->assertJsonPath('locked_count', count($ids));
    }

    public function test_published_import_reactivates_deactivated_ancestry(): void
    {
        // Earlier delete attempts deactivated the taxonomy rows; a
        // published import into them must not silently produce
        // questions the exam pool then excludes as inactive.
        foreach (['track', 'level', 'subject', 'chapter'] as $key) {
            $this->a[$key]->forceFill(['is_active' => false])->save();
        }

        $ids = $this->importChapterOnly(2);

        foreach (['track', 'level', 'subject', 'chapter'] as $key) {
            $this->assertTrue(
                (bool) $this->a[$key]->fresh()->is_active,
                "{$key} must be reactivated by published import",
            );
        }

        $root = $this->makeUser('root');
        $this->actingAs($root)
            ->getJson('/api/exams/eligible-count?level_id='.$this->a['level']->id)
            ->assertOk()
            ->assertJsonPath('eligible_count', count($ids));
        $this->assertSame(count($ids), Question::whereIn('id', $ids)->count());
    }
}
