<?php

namespace Tests\Feature;

use App\Models\Exam;
use App\Models\PlatformFont;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

/**
 * Root appearance (platform fonts + snowfall) and scheduled-exam answer
 * review release rules.
 */
class RootAppearanceScheduledReviewTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    private array $answerKeys = [
        'is_correct', 'explanation_en', 'explanation_bn',
        'correct_numeric_answer', 'correct_option_ids', 'awarded_marks',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        Storage::fake('public');
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    private function fontFile(string $name = 'MyFont.woff2', string $magic = 'wOF2', int $pad = 200): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, $magic.str_repeat("\x00", $pad));
    }

    // ---- Fonts -----------------------------------------------------------

    public function test_font_upload_activate_public_payload_and_delete_protection(): void
    {
        $root = $this->makeUser('root');

        // Defaults before any upload.
        $site = $this->getJson('/api/site')->assertOk();
        $site->assertJsonPath('fonts.bn.family', 'Hind Siliguri')
            ->assertJsonPath('fonts.bn.is_default', true)
            ->assertJsonPath('fonts.en.family', 'Inter')
            ->assertJsonPath('appearance.snowfall_enabled', false);

        $up = $this->actingAs($root)->post('/api/admin/root/fonts', [
            'language' => 'bn', 'name' => 'My Bangla', 'font' => $this->fontFile(),
        ], ['Accept' => 'application/json']);
        $up->assertCreated()->assertJsonPath('font.language', 'bn')
            ->assertJsonPath('font.is_active', false)
            ->assertJsonPath('font.disk', 'public');
        $fontId = $up->json('font.id');
        $family = $up->json('font.family');
        $this->assertStringStartsWith('PHF-', $family);
        Storage::disk('public')->assertExists(PlatformFont::find($fontId)->storage_key);

        // Inactive upload does not change the public payload.
        $this->getJson('/api/site')->assertJsonPath('fonts.bn.is_default', true);

        $this->actingAs($root)->postJson("/api/admin/root/fonts/{$fontId}/activate")
            ->assertOk()->assertJsonPath('font.is_active', true);
        $this->getJson('/api/site')
            ->assertJsonPath('fonts.bn.family', $family)
            ->assertJsonPath('fonts.bn.is_default', false)
            ->assertJsonPath('fonts.en.family', 'Inter');

        // Active font is delete-protected.
        $this->assertErrorEnvelope(
            $this->actingAs($root)->deleteJson("/api/admin/root/fonts/{$fontId}"),
            422, 'font_active',
        );

        // Second bn font: activating it deactivates the first.
        $up2 = $this->actingAs($root)->post('/api/admin/root/fonts', [
            'language' => 'bn', 'font' => $this->fontFile('Other.woff', 'wOFF'),
        ], ['Accept' => 'application/json'])->assertCreated();
        $id2 = $up2->json('font.id');
        $this->actingAs($root)->postJson("/api/admin/root/fonts/{$id2}/activate")->assertOk();
        $this->assertFalse((bool) PlatformFont::find($fontId)->is_active);
        $this->assertTrue((bool) PlatformFont::find($id2)->is_active);

        // Deactivate restores the bundled default; then delete works.
        $this->actingAs($root)->postJson("/api/admin/root/fonts/{$id2}/deactivate")->assertOk();
        $this->getJson('/api/site')->assertJsonPath('fonts.bn.family', 'Hind Siliguri');
        $this->actingAs($root)->deleteJson("/api/admin/root/fonts/{$id2}")
            ->assertOk()->assertJsonPath('deleted', true);
        $this->assertNull(PlatformFont::find($id2));

        // List shape: both language columns.
        $list = $this->actingAs($root)->getJson('/api/admin/root/fonts')->assertOk();
        $this->assertCount(1, $list->json('fonts.bn'));
        $this->assertCount(0, $list->json('fonts.en'));
    }

    public function test_font_upload_validation_rejects_bad_files(): void
    {
        $root = $this->makeUser('root');
        $post = fn (array $data) => $this->actingAs($root)
            ->post('/api/admin/root/fonts', $data, ['Accept' => 'application/json']);

        // Wrong extension.
        $post(['language' => 'en', 'font' => $this->fontFile('evil.php')])->assertStatus(422);
        // Right extension, wrong signature (script renamed to .woff2).
        $post(['language' => 'en', 'font' => UploadedFile::fake()
            ->createWithContent('evil.woff2', '<?php echo 1;'.str_repeat(' ', 100))])
            ->assertStatus(422);
        // Signature/format mismatch (woff bytes in a .ttf).
        $post(['language' => 'en', 'font' => $this->fontFile('x.ttf', 'wOFF')])->assertStatus(422);
        // Oversize (> 5 MB).
        $post(['language' => 'en', 'font' => UploadedFile::fake()
            ->createWithContent('big.woff2', 'wOF2'.str_repeat("\x00", 5 * 1024 * 1024))])
            ->assertStatus(422);
        // Bad language.
        $post(['language' => 'fr', 'font' => $this->fontFile()])->assertStatus(422);

        $this->assertSame(0, PlatformFont::count());

        // Valid ttf + otf signatures pass.
        $post(['language' => 'en', 'font' => $this->fontFile('a.ttf', "\x00\x01\x00\x00")])->assertCreated();
        $post(['language' => 'en', 'font' => $this->fontFile('b.otf', 'OTTO')])->assertCreated();
        $this->assertSame(2, PlatformFont::count());
    }

    /** Minimal TTF carrying only a cmap format-12 subtable. */
    private function ttfWithCmapGroups(array $groups): string
    {
        $subtable = pack('nnNNN', 12, 0, 16 + count($groups) * 12, 0, count($groups));
        foreach ($groups as [$start, $end, $glyph]) {
            $subtable .= pack('NNN', $start, $end, $glyph);
        }
        $cmap = pack('nn', 0, 1).pack('nnN', 3, 10, 12).$subtable;
        $header = pack('Nnnnn', 0x00010000, 1, 0, 0, 0);
        $record = 'cmap'.pack('NNN', 0, 28, strlen($cmap));

        return $header.$record.$cmap;
    }

    public function test_legacy_ansi_bn_font_warns_but_never_blocks(): void
    {
        $root = $this->makeUser('root');
        $post = fn (array $data) => $this->actingAs($root)
            ->post('/api/admin/root/fonts', $data, ['Accept' => 'application/json']);

        // Name heuristic: the live case ("kalpurush ANSI" active in bn).
        $ansi = $post([
            'language' => 'bn', 'name' => 'kalpurush ANSI',
            'font' => $this->fontFile('kalpurush-ansi.woff2'),
        ])->assertCreated();
        $ansi->assertJsonPath('font.legacy_ansi_warning', true);

        // ...and it keeps warning in the list for existing rows.
        $list = $this->actingAs($root)->getJson('/api/admin/root/fonts')->assertOk();
        $this->assertTrue($list->json('fonts.bn.0.legacy_ansi_warning'));

        // cmap check: Unicode-sounding name, but no Bengali block mapped.
        $latinOnly = UploadedFile::fake()->createWithContent(
            'KalpurushUnicode.ttf',
            $this->ttfWithCmapGroups([[0x20, 0x7E, 1]]),
        );
        $post(['language' => 'bn', 'name' => 'Kalpurush Unicode', 'font' => $latinOnly])
            ->assertCreated()->assertJsonPath('font.legacy_ansi_warning', true);

        // Real Unicode Bangla cmap: no warning.
        $unicode = UploadedFile::fake()->createWithContent(
            'KalpurushUnicode.ttf',
            $this->ttfWithCmapGroups([[0x20, 0x7E, 1], [0x980, 0x9FF, 100]]),
        );
        $post(['language' => 'bn', 'name' => 'Kalpurush Unicode', 'font' => $unicode])
            ->assertCreated()->assertJsonPath('font.legacy_ansi_warning', false);

        // English fonts are never flagged, ANSI name or not.
        $post([
            'language' => 'en', 'name' => 'kalpurush ANSI',
            'font' => $this->fontFile('kalpurush-ansi.woff2'),
        ])->assertCreated()->assertJsonPath('font.legacy_ansi_warning', false);
    }

    public function test_fonts_and_snowfall_are_root_only(): void
    {
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_settings');
        $student = $this->makeUser();

        foreach ([$admin, $student] as $user) {
            $this->actingAs($user)->getJson('/api/admin/root/fonts')->assertStatus(403);
            $this->actingAs($user)->post('/api/admin/root/fonts', [
                'language' => 'bn', 'font' => $this->fontFile(),
            ], ['Accept' => 'application/json'])->assertStatus(403);
            $this->actingAs($user)->getJson('/api/admin/root/appearance')->assertStatus(403);
            $this->actingAs($user)->putJson('/api/admin/root/appearance', [
                'snowfall_enabled' => true,
            ])->assertStatus(403);
        }

        // Admin with manage_settings cannot flip snowfall via generic settings.
        $this->actingAs($admin)->putJson('/api/admin/site-settings', [
            'settings' => ['appearance.snowfall_enabled' => true],
        ])->assertStatus(403);
        $this->actingAs($admin)->putJson('/api/admin/settings/appearance.snowfall_enabled', [
            'value' => true,
        ])->assertStatus(403);
        $this->getJson('/api/site')->assertJsonPath('appearance.snowfall_enabled', false);
    }

    public function test_snowfall_toggle_persists_to_public_payload(): void
    {
        $root = $this->makeUser('root');
        $this->actingAs($root)->putJson('/api/admin/root/appearance', [
            'snowfall_enabled' => true, 'snowfall_density' => 'medium',
        ])->assertOk()
            ->assertJsonPath('appearance.snowfall_enabled', true)
            ->assertJsonPath('appearance.snowfall_density', 'medium');
        $this->getJson('/api/site')
            ->assertJsonPath('appearance.snowfall_enabled', true)
            ->assertJsonPath('appearance.snowfall_density', 'medium');

        $this->actingAs($root)->putJson('/api/admin/root/appearance', [
            'snowfall_enabled' => false,
        ])->assertOk()->assertJsonPath('appearance.snowfall_enabled', false);
        $this->getJson('/api/site')->assertJsonPath('appearance.snowfall_enabled', false);

        $this->actingAs($root)->putJson('/api/admin/root/appearance', [
            'snowfall_enabled' => true, 'snowfall_density' => 'blizzard',
        ])->assertStatus(422);
    }

    public function test_font_upload_requires_step_up_when_session_is_stale(): void
    {
        $root = $this->makeUser('root');
        $this->actingAs($root)
            ->withSession(['auth_confirmed_at' => time() - 2000])
            ->post('/api/admin/root/fonts', [
                'language' => 'bn', 'font' => $this->fontFile(),
            ], ['Accept' => 'application/json'])
            ->assertStatus(403)
            ->assertJsonPath('error.code', 'step_up_required');
        $this->assertSame(0, PlatformFont::count());
    }

    // ---- Scheduled review --------------------------------------------------

    /** @return array{exam: Exam, question: mixed, right: mixed, wrong: mixed} */
    private function makeScheduledExam(int $endsInHours = 2): array
    {
        ['level' => $level, 'subject' => $subject] = $this->makeCatalog();
        ['question' => $question, 'options' => $options] = $this->makeQuestion($subject);
        $exam = Exam::create([
            'title_en' => 'Scheduled One', 'title_bn' => 'নির্ধারিত পরীক্ষা',
            'mode' => 'scheduled', 'level_id' => $level->id,
            'starts_at' => now()->subHour(), 'ends_at' => now()->addHours($endsInHours),
            'duration_minutes' => 30, 'question_count' => 1,
            'negative_marking' => false, 'leaderboard_enabled' => true,
            'attempt_limit' => 1, 'status' => 'active',
        ]);

        return ['exam' => $exam, 'question' => $question,
            'right' => $options[0], 'wrong' => $options[1]];
    }

    private function takeExam($user, Exam $exam, $question, $option): int
    {
        $start = $this->actingAs($user)->postJson('/api/exams/attempts', [
            'exam_id' => $exam->id,
        ])->assertCreated();
        $attemptId = $start->json('attempt.id');
        $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/autosave", [
            'answers' => [[
                'question_id' => $question->id,
                'selected_option_ids' => [$option->id],
            ]],
        ])->assertOk();
        $this->actingAs($user)->postJson("/api/exams/attempts/{$attemptId}/submit", [])
            ->assertOk()->assertJsonPath('attempt.status', 'graded');

        return (int) $attemptId;
    }

    public function test_scheduled_answers_hidden_before_deadline_everywhere(): void
    {
        ['exam' => $exam, 'question' => $question, 'wrong' => $wrong] = $this->makeScheduledExam();
        $student = $this->makeUser();
        $attemptId = $this->takeExam($student, $exam, $question, $wrong);

        // Review endpoint: blocked, countdown target, no answer keys/values.
        $review = $this->actingAs($student)->getJson("/api/exams/scheduled/{$exam->id}/review");
        $error = $this->assertErrorEnvelope($review, 403, 'review_not_available');
        $this->assertNotEmpty($error['review_available_at'] ?? null);
        $this->assertNoKeysRecursive($review->json(), $this->answerKeys);
        $this->assertStringNotContainsString('Because reasons', $review->getContent());

        // Attempt payload: result visible, answers withheld.
        $show = $this->actingAs($student)->getJson("/api/exams/attempts/{$attemptId}")->assertOk();
        $show->assertJsonPath('attempt.review_available', false);
        $this->assertNotEmpty($show->json('attempt.review_available_at'));
        $this->assertNoKeysRecursive($show->json(), $this->answerKeys);

        // Wrong-questions must not leak the scheduled answer early.
        $wrongList = $this->actingAs($student)->getJson('/api/wrong-questions')->assertOk();
        $this->assertSame([], $wrongList->json('data'));
        $this->assertStringNotContainsString('Because reasons', $wrongList->getContent());

        // Detail: result + rank visible now, review countdown present.
        $detail = $this->actingAs($student)->getJson("/api/exams/scheduled/{$exam->id}")
            ->assertOk();
        $detail->assertJsonPath('exam.participated', true)
            ->assertJsonPath('exam.review_available', false)
            ->assertJsonPath('exam.rank', 1);
        $this->assertNotEmpty($detail->json('exam.review_available_at'));
        $this->assertNoKeysRecursive($detail->json(), $this->answerKeys);
    }

    public function test_scheduled_review_after_deadline_participant_only(): void
    {
        ['exam' => $exam, 'question' => $question, 'right' => $right, 'wrong' => $wrong]
            = $this->makeScheduledExam();
        $student = $this->makeUser();
        $better = $this->makeUser();
        $outsider = $this->makeUser();
        $this->takeExam($student, $exam, $question, $wrong);
        $this->takeExam($better, $exam, $question, $right);

        // Window finishes.
        $exam->forceFill(['ends_at' => now()->subMinute()])->save();

        $review = $this->actingAs($student)->getJson("/api/exams/scheduled/{$exam->id}/review")
            ->assertOk();
        $review->assertJsonPath('review_available', true)
            ->assertJsonPath('rank', 2)
            ->assertJsonPath('questions.0.correct_option_ids.0', $right->id)
            ->assertJsonPath('questions.0.selected_option_ids.0', $wrong->id)
            ->assertJsonPath('questions.0.explanation_en', 'Because reasons.')
            ->assertJsonPath('questions.0.is_correct', false);
        $options = collect($review->json('questions.0.options'))->keyBy('id');
        $this->assertTrue($options[$right->id]['is_correct']);
        $this->assertFalse($options[$wrong->id]['is_correct']);

        // Finished exam stays in the participant's scheduled list.
        $list = $this->actingAs($student)->getJson('/api/exams/scheduled')->assertOk();
        $ids = collect($list->json('data'))->pluck('id')->all();
        $this->assertContains($exam->id, $ids);
        $row = collect($list->json('data'))->firstWhere('id', $exam->id);
        $this->assertTrue($row['window_finished']);
        $this->assertTrue($row['review_available']);
        $this->assertSame(2, $row['rank']);

        // Non-participant: blocked from review and finished detail, and
        // the exam is absent from their list.
        $this->assertErrorEnvelope(
            $this->actingAs($outsider)->getJson("/api/exams/scheduled/{$exam->id}/review"),
            403, 'review_participant_only',
        );
        $this->actingAs($outsider)->getJson("/api/exams/scheduled/{$exam->id}")
            ->assertStatus(403);
        $outsiderList = $this->actingAs($outsider)->getJson('/api/exams/scheduled')->assertOk();
        $this->assertNotContains($exam->id, collect($outsiderList->json('data'))->pluck('id')->all());

        // Wrong-questions now releases the answer too.
        $wrongList = $this->actingAs($student)->getJson('/api/wrong-questions')->assertOk();
        $this->assertCount(1, $wrongList->json('data'));
    }

    public function test_staff_can_review_scheduled_answers_anytime(): void
    {
        ['exam' => $exam, 'question' => $question, 'wrong' => $wrong] = $this->makeScheduledExam();
        $student = $this->makeUser();
        $attemptId = $this->takeExam($student, $exam, $question, $wrong);
        $admin = $this->makeUser('admin');

        // Before the window ends, staff targeting the attempt sees answers.
        $review = $this->actingAs($admin)
            ->getJson("/api/exams/scheduled/{$exam->id}/review?attempt_id={$attemptId}")
            ->assertOk();
        $review->assertJsonPath('questions.0.explanation_en', 'Because reasons.')
            ->assertJsonPath('questions.0.selected_option_ids.0', $wrong->id);

        // Staff detail works before the end as well.
        $this->actingAs($admin)->getJson("/api/exams/scheduled/{$exam->id}")->assertOk();
    }
}
