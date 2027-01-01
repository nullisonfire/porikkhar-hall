<?php

namespace Tests\Feature;

use App\Models\Announcement;
use App\Models\AuditLog;
use App\Models\CannedReply;
use App\Models\Chapter;
use App\Models\EmailTemplate;
use App\Models\Exam;
use App\Models\ImportBatch;
use App\Models\Level;
use App\Models\PaymentAccount;
use App\Models\Policy;
use App\Models\Subject;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use App\Models\User;
use App\Models\Voucher;
use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class BulkImportTest extends TestCase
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

    /** Fresh root per call: bulk-import shares the 5/min ai-import limiter. */
    private function postImport(string $kind, array $body, bool $preview = false, ?User $user = null)
    {
        $user ??= $this->makeUser('root');

        return $this->actingAs($user)->postJson(
            '/api/admin/bulk-import/'.$kind.($preview ? '/preview' : ''), $body);
    }

    private function taxonomyPayload(): array
    {
        return ['tracks' => [[
            'name_en' => 'School', 'name_bn' => 'স্কুল', 'slug' => 'school', 'sort_order' => 1,
            'levels' => [[
                'name_en' => 'Class 10', 'name_bn' => 'দশম শ্রেণি', 'slug' => 'class-10', 'is_free' => true,
                'subjects' => [[
                    'name_en' => 'Math', 'name_bn' => 'গণিত', 'slug' => 'math',
                    'chapters' => [
                        ['name_en' => 'Algebra', 'name_bn' => 'বীজগণিত', 'slug' => 'algebra'],
                        ['name_en' => 'Geometry', 'name_bn' => 'জ্যামিতি', 'slug' => 'geometry'],
                    ],
                ]],
            ]],
        ]]];
    }

    public function test_taxonomy_nested_preview_commit_and_idempotent_reimport(): void
    {
        $preview = $this->postImport('taxonomy', $this->taxonomyPayload(), preview: true);
        $preview->assertOk()->assertJson(['preview' => true, 'created' => 5, 'updated' => 0, 'skipped' => 0, 'errors' => []]);
        $this->assertSame(1, Track::count()); // only the fixture track; preview wrote nothing

        $commit = $this->postImport('taxonomy', $this->taxonomyPayload());
        $commit->assertOk()->assertJson(['preview' => false, 'created' => 5, 'updated' => 0, 'skipped' => 0]);
        $this->assertCount(5, $commit->json('ids'));
        $this->assertSame(2, Chapter::where('slug', 'like', '%geometry')->orWhere('slug', 'algebra')->count());
        $chapter = Chapter::where('slug', 'algebra')->first();
        $this->assertSame('math', $chapter->subject->slug);
        $this->assertSame('school', $chapter->subject->level->track->slug);
        $this->assertTrue((bool) $chapter->subject->level->is_free);

        // Idempotent: identical re-import creates nothing.
        $again = $this->postImport('taxonomy', $this->taxonomyPayload());
        $again->assertOk()->assertJson(['created' => 0, 'updated' => 0, 'skipped' => 5]);
        $this->assertSame(2, Track::count());

        // Changed field updates exactly that node.
        $changed = $this->taxonomyPayload();
        $changed['tracks'][0]['levels'][0]['subjects'][0]['chapters'][0]['name_bn'] = 'বীজগণিত-২';
        $this->postImport('taxonomy', $changed)->assertOk()
            ->assertJson(['created' => 0, 'updated' => 1, 'skipped' => 4]);
        $this->assertSame('বীজগণিত-২', Chapter::where('slug', 'algebra')->value('name_bn'));

        $batch = ImportBatch::where('source', 'json:taxonomy')->latest('id')->first();
        $this->assertNotNull($batch);
        $this->assertSame('committed', $batch->status);
        $this->assertTrue(AuditLog::where('action', 'bulk_import.committed')->exists());
    }

    public function test_templates_are_listed_and_each_template_imports(): void
    {
        $root = $this->makeUser('root');
        $list = $this->actingAs($root)->getJson('/api/admin/bulk-import/templates');
        $list->assertOk();
        $kinds = collect($list->json('data'))->pluck('kind')->all();
        $this->assertSame(
            ['taxonomy', 'tracks', 'levels', 'subjects', 'chapters', 'questions', 'exams', 'plans', 'payment-accounts',
                'vouchers', 'announcements', 'canned-replies', 'email-templates', 'policies', 'users'],
            $kinds);

        // Student / ungranted admin cannot read templates; a granted
        // admin reads only templates for kinds they may import.
        $this->actingAs($this->makeUser('student'))->getJson('/api/admin/bulk-import/templates')->assertStatus(403);
        $this->actingAs($this->makeUser('admin'))->getJson('/api/admin/bulk-import/templates')->assertStatus(403);
        $granted = $this->makeUser('admin');
        $this->grant($granted, 'manage_tracks');
        $this->actingAs($granted)->getJson('/api/admin/bulk-import/templates')->assertOk();
        $this->actingAs($granted)->getJson('/api/admin/bulk-import/templates/tracks')->assertOk();
        $this->actingAs($granted)->getJson('/api/admin/bulk-import/templates/users')->assertStatus(403);

        // Questions template spans chapter 1 + 2 (defaults chapter
        // null, per-question chapter_id): map both to real chapters
        // of the catalog subject.
        $chapter2 = Chapter::create([
            'subject_id' => $this->catalog['subject']->id,
            'name_en' => 'Template Chapter Two', 'name_bn' => 'টেমপ্লেট অধ্যায় দুই',
            'slug' => 'template-chapter-two', 'sort_order' => 2, 'is_active' => true,
        ]);
        $idMap = [
            'track_id' => $this->catalog['track']->id,
            'level_id' => $this->catalog['level']->id,
            'subject_id' => $this->catalog['subject']->id,
            'target_level_id' => $this->catalog['level']->id,
        ];
        $chapterMap = [1 => $this->catalog['chapter']->id, 2 => $chapter2->id];
        $replace = function ($value) use (&$replace, $idMap, $chapterMap) {
            if (! is_array($value)) {
                return $value;
            }
            foreach ($value as $k => $v) {
                $value[$k] = $k === 'chapter_id' && isset($chapterMap[$v])
                    ? $chapterMap[$v]
                    : (isset($idMap[$k]) && $v === 1 ? $idMap[$k] : $replace($v));
            }

            return $value;
        };

        foreach ($kinds as $kind) {
            $one = $this->actingAs($this->makeUser('root'))
                ->getJson('/api/admin/bulk-import/templates/'.$kind);
            $one->assertOk()->assertJsonStructure(['kind', 'template', 'notes_en', 'notes_bn']);
            $body = $replace($one->json('template'));

            $preview = $this->postImport($kind, $body, preview: true);
            $preview->assertOk();
            $this->assertSame([], $preview->json('errors'), "template {$kind} preview errors");

            $commit = $this->postImport($kind, $body);
            $commit->assertOk();
            $this->assertSame([], $commit->json('errors'), "template {$kind} commit errors");
            $this->assertGreaterThanOrEqual(1, $commit->json('created') + $commit->json('updated') + $commit->json('skipped'));
        }
    }

    public function test_permission_denied_for_every_kind_without_grants(): void
    {
        $payloads = [
            'taxonomy' => $this->taxonomyPayload(),
            'tracks' => ['items' => [['name_en' => 'X Track']]],
            'levels' => ['items' => [['track_id' => $this->catalog['track']->id, 'name_en' => 'X Level']]],
            'subjects' => ['items' => [['level_id' => $this->catalog['level']->id, 'name_en' => 'X Subject']]],
            'chapters' => ['items' => [['subject_id' => $this->catalog['subject']->id, 'name_en' => 'X Chapter']]],
            'exams' => ['items' => [['title_en' => 'X Exam', 'mode' => 'practice']]],
            'plans' => ['items' => [['name_en' => 'X Plan', 'name_bn' => 'x', 'price' => 499, 'duration_days' => 30]]],
            'payment-accounts' => ['items' => [['method' => 'bkash', 'name_en' => 'x', 'name_bn' => 'x', 'account_number' => '01700000000']]],
            'vouchers' => ['items' => [['code' => 'DENIED-CODE-1', 'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 10, 'max_redemptions' => 5, 'per_user_limit' => 1]]],
            'announcements' => ['items' => [['title_en' => 'x', 'title_bn' => 'x', 'body_en' => 'x', 'body_bn' => 'x']]],
            'canned-replies' => ['items' => [['title' => 'x', 'body_en' => 'x', 'body_bn' => 'x']]],
            'email-templates' => ['items' => [['key' => 'x_key', 'name_en' => 'x', 'subject_en' => 'x', 'body_en' => 'x']]],
            'policies' => ['items' => [['kind' => 'xkind', 'title_en' => 'x', 'title_bn' => 'x', 'body_en' => 'x', 'body_bn' => 'x']]],
            'users' => ['items' => [['name' => 'X User', 'email' => 'x-user@example.com']]],
        ];
        foreach ($payloads as $kind => $body) {
            $admin = $this->makeUser('admin'); // no grants
            $this->assertErrorEnvelope($this->postImport($kind, $body, user: $admin), 403, 'forbidden');
            $student = $this->makeUser('student');
            $this->assertErrorEnvelope($this->postImport($kind, $body, preview: true, user: $student), 403, 'forbidden');
        }
        // Taxonomy needs all four taxonomy grants, not just manage_tracks.
        $partial = $this->makeUser('admin');
        $this->grant($partial, 'manage_tracks');
        $this->assertErrorEnvelope($this->postImport('taxonomy', $this->taxonomyPayload(), user: $partial), 403, 'forbidden');
        // ...but that grant alone suffices for flat tracks.
        $this->postImport('tracks', ['items' => [['name_en' => 'Granted Track', 'slug' => 'granted-track']]], user: $partial)
            ->assertOk()->assertJson(['created' => 1]);
    }

    public function test_invalid_item_aborts_whole_commit_for_every_kind(): void
    {
        $cases = [
            'taxonomy' => [
                'body' => ['tracks' => [['name_en' => 'Good Track', 'slug' => 'good-track', 'levels' => [['name_bn' => '', 'name_en' => '']]]]],
                'count' => fn () => Track::where('slug', 'good-track')->count(),
            ],
            'tracks' => [
                'body' => ['items' => [['name_en' => 'Good Track 2', 'slug' => 'good-track-2'], ['name_en' => 'Bad', 'slug' => 'BAD SLUG!']]],
                'count' => fn () => Track::where('slug', 'good-track-2')->count(),
            ],
            'levels' => [
                'body' => ['items' => [['track_id' => $this->catalog['track']->id, 'name_en' => 'Good Level', 'slug' => 'good-level'], ['track_id' => 999999, 'name_en' => 'Bad Level']]],
                'count' => fn () => Level::where('slug', 'good-level')->count(),
            ],
            'subjects' => [
                'body' => ['items' => [['level_id' => $this->catalog['level']->id, 'name_en' => 'Good Subject', 'slug' => 'good-subject'], ['level_slug' => 'no-such-level', 'name_en' => 'Bad']]],
                'count' => fn () => Subject::where('slug', 'good-subject')->count(),
            ],
            'chapters' => [
                'body' => ['items' => [['subject_id' => $this->catalog['subject']->id, 'name_en' => 'Good Chapter', 'slug' => 'good-chapter'], ['subject_id' => $this->catalog['subject']->id, 'name_en' => 'Bad', 'unknown_field' => 1]]],
                'count' => fn () => Chapter::where('slug', 'good-chapter')->count(),
            ],
            'exams' => [
                'body' => ['items' => [['title_en' => 'Good Exam', 'mode' => 'practice'], ['title_en' => 'Bad Exam', 'mode' => 'scheduled']]],
                'count' => fn () => Exam::where('title_en', 'Good Exam')->count(),
            ],
            'plans' => [
                'body' => ['items' => [
                    ['name_en' => 'Good Plan', 'name_bn' => 'x', 'slug' => 'good-plan', 'price' => 499, 'duration_days' => 30],
                    ['name_en' => 'Bad Plan', 'name_bn' => 'x', 'price' => 100, 'promo_price' => 100, 'duration_days' => 30],
                ]],
                'count' => fn () => SubscriptionPlan::where('slug', 'good-plan')->count(),
            ],
            'payment-accounts' => [
                'body' => ['items' => [
                    ['method' => 'nagad', 'name_en' => 'x', 'name_bn' => 'x', 'account_number' => '01800000000'],
                    ['method' => 'BAD METHOD!', 'name_en' => 'x', 'name_bn' => 'x', 'account_number' => '01900000000'],
                ]],
                'count' => fn () => PaymentAccount::where('account_number', '01800000000')->count(),
            ],
            'vouchers' => [
                'body' => ['items' => [
                    ['code' => 'GOOD-CODE-2026', 'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 10, 'max_redemptions' => 5, 'per_user_limit' => 1],
                    ['code' => 'short', 'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 10],
                ]],
                'count' => fn () => Voucher::where('code_hash', Voucher::hashCode('GOOD-CODE-2026'))->count(),
            ],
            'announcements' => [
                'body' => ['items' => [
                    ['title_en' => 'Good Announcement', 'title_bn' => 'x', 'body_en' => 'x', 'body_bn' => 'x'],
                    ['title_en' => 'Bad', 'title_bn' => 'x', 'body_en' => 'x', 'body_bn' => 'x', 'target_type' => 'level'],
                ]],
                'count' => fn () => Announcement::where('title_en', 'Good Announcement')->count(),
            ],
            'canned-replies' => [
                'body' => ['items' => [['title' => 'Good Reply', 'body_en' => 'x', 'body_bn' => 'x'], ['title' => 'Bad Reply']]],
                'count' => fn () => CannedReply::where('title', 'Good Reply')->count(),
            ],
            'email-templates' => [
                'body' => ['items' => [
                    ['key' => 'good_key', 'name_en' => 'x', 'subject_en' => 'x', 'body_en' => 'x'],
                    ['key' => 'BAD-KEY', 'name_en' => 'x', 'subject_en' => 'x', 'body_en' => 'x'],
                ]],
                'count' => fn () => EmailTemplate::where('key', 'good_key')->count(),
            ],
            'policies' => [
                'body' => ['items' => [
                    ['kind' => 'goodkind', 'title_en' => 'x', 'title_bn' => 'x', 'body_en' => 'x', 'body_bn' => 'x'],
                    ['kind' => 'BAD KIND', 'title_en' => 'x', 'title_bn' => 'x', 'body_en' => 'x', 'body_bn' => 'x'],
                ]],
                'count' => fn () => Policy::where('kind', 'goodkind')->count(),
            ],
            'users' => [
                'body' => ['items' => [['name' => 'Good User', 'email' => 'good-user@example.com'], ['name' => 'Bad User', 'email' => 'not-an-email']]],
                'count' => fn () => User::where('email', 'good-user@example.com')->count(),
            ],
        ];
        foreach ($cases as $kind => $case) {
            $preview = $this->postImport($kind, $case['body'], preview: true);
            $preview->assertOk();
            $this->assertNotSame([], $preview->json('errors'), "{$kind} preview should report errors");
            $this->assertSame(0, ($case['count'])(), "{$kind} preview wrote rows");

            $commit = $this->postImport($kind, $case['body']);
            $commit->assertStatus(422);
            $this->assertNotSame([], $commit->json('errors'), "{$kind} commit should report errors");
            $this->assertSame(0, ($case['count'])(), "{$kind} commit was not all-or-nothing");
        }
    }

    public function test_flat_kinds_happy_paths_and_slug_parents(): void
    {
        $trackSlug = $this->catalog['track']->slug;
        $this->postImport('levels', [['track_slug' => $trackSlug, 'name_en' => 'Flat Level', 'slug' => 'flat-level']])
            ->assertOk()->assertJson(['created' => 1]);
        $this->postImport('subjects', ['subjects' => [['level_slug' => 'flat-level', 'name_en' => 'Flat Subject', 'slug' => 'flat-subject']]])
            ->assertOk()->assertJson(['created' => 1]);
        $this->postImport('chapters', ['items' => [['subject_slug' => 'flat-subject', 'name_en' => 'Flat Chapter', 'slug' => 'flat-chapter']]])
            ->assertOk()->assertJson(['created' => 1]);

        // Ambiguous parent slug is an error, not a guess.
        $other = $this->makeCatalog();
        Level::create(['track_id' => $other['track']->id, 'name_en' => 'Flat Level 2', 'slug' => 'flat-level']);
        $ambiguous = $this->postImport('subjects', ['items' => [['level_slug' => 'flat-level', 'name_en' => 'Ambiguous']]], preview: true);
        $ambiguous->assertOk();
        $this->assertNotSame([], $ambiguous->json('errors'));
    }

    public function test_exams_attach_question_ids_and_skip_duplicates(): void
    {
        ['question' => $q1] = $this->makeQuestion($this->catalog['subject']);
        ['question' => $q2] = $this->makeQuestion($this->catalog['subject']);
        $body = ['items' => [[
            'title_en' => 'Fixed Set Exam', 'mode' => 'practice', 'status' => 'draft',
            'question_ids' => [$q1->id, $q2->id],
        ]]];
        $this->postImport('exams', $body)->assertOk()->assertJson(['created' => 1]);
        $exam = Exam::where('title_en', 'Fixed Set Exam')->first();
        $this->assertSame([$q1->id, $q2->id], $exam->questions()->pluck('questions.id')->all());
        $this->assertSame(2, (int) $exam->question_count);

        $this->postImport('exams', $body)->assertOk()->assertJson(['created' => 0, 'skipped' => 1]);
        $this->assertSame(1, Exam::where('title_en', 'Fixed Set Exam')->count());

        $bad = $this->postImport('exams', ['items' => [[
            'title_en' => 'Bad Q Exam', 'mode' => 'practice', 'question_ids' => [999999],
        ]]], preview: true);
        $this->assertNotSame([], $bad->json('errors'));
    }

    public function test_vouchers_hashed_and_existing_code_skipped(): void
    {
        $body = ['items' => [[
            'code' => 'SECRET-CODE-99', 'type' => 'discount', 'discount_type' => 'percent',
            'discount_value' => 15, 'max_redemptions' => 10, 'per_user_limit' => 1,
        ]]];
        $this->postImport('vouchers', $body)->assertOk()->assertJson(['created' => 1]);
        $voucher = Voucher::first();
        $this->assertSame(Voucher::hashCode('SECRET-CODE-99'), $voucher->code_hash);
        $this->assertStringNotContainsString('SECRET-CODE-99', json_encode($voucher->getAttributes()));

        $this->postImport('vouchers', $body)->assertOk()->assertJson(['created' => 0, 'skipped' => 1]);
        $this->assertSame(1, Voucher::count());
    }

    public function test_users_import_is_safe(): void
    {
        $existing = $this->makeUser('student');
        $body = ['items' => [
            ['name' => 'New Student', 'email' => 'new-student@example.com', 'role' => 'student'],
            // Existing email with escalated role: skipped, never modified.
            ['name' => 'Escalate Me', 'email' => $existing->email, 'role' => 'admin'],
        ]];
        $this->postImport('users', $body)->assertOk()->assertJson(['created' => 1, 'skipped' => 1]);
        $this->assertSame('student', $existing->fresh()->role);
        $created = User::where('email', 'new-student@example.com')->first();
        $this->assertSame('active', $created->status);
        $this->assertTrue(DB::table('password_reset_tokens')->where('email', $created->email)->exists());
        $this->assertTrue(DB::table('email_logs')->where('to_email', $created->email)->exists());

        // Admin items: manage_students admin cannot, root can (with preset).
        $manager = $this->makeUser('admin');
        $this->grant($manager, 'manage_students');
        $adminBody = ['items' => [['name' => 'New Admin', 'email' => 'new-admin@example.com', 'role' => 'admin']]];
        $denied = $this->postImport('users', $adminBody, user: $manager);
        $denied->assertStatus(422);
        $this->assertSame(0, User::where('email', 'new-admin@example.com')->count());

        $this->postImport('users', $adminBody)->assertOk()->assertJson(['created' => 1]);
        $admin = User::where('email', 'new-admin@example.com')->first();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue($admin->hasPermission('manage_support'));

        // Passwords are never importable (unknown field).
        $withPassword = $this->postImport('users', ['items' => [[
            'name' => 'Pw User', 'email' => 'pw-user@example.com', 'password' => 'hunter2hunter2',
        ]]], preview: true);
        $this->assertNotSame([], $withPassword->json('errors'));
    }

    public function test_plans_announcements_policies_semantics(): void
    {
        // Non-root cannot import a free plan.
        $manager = $this->makeUser('admin');
        $this->grant($manager, 'manage_plans');
        $free = $this->postImport('plans', ['items' => [[
            'name_en' => 'Free Plan', 'name_bn' => 'x', 'price' => 0, 'duration_days' => 30,
        ]]], user: $manager);
        $free->assertStatus(422);
        $this->assertSame(0, SubscriptionPlan::where('name_en', 'Free Plan')->count());

        $announcement = ['items' => [[
            'title_en' => 'Dup Announcement', 'title_bn' => 'x', 'body_en' => 'x', 'body_bn' => 'x',
            'published_at' => '2027-02-01T00:00:00+06:00',
        ]]];
        $this->postImport('announcements', $announcement)->assertOk()->assertJson(['created' => 1]);
        $this->postImport('announcements', $announcement)->assertOk()->assertJson(['created' => 0, 'skipped' => 1]);

        $policy = ['items' => [[
            'kind' => 'terms', 'title_en' => 'Terms', 'title_bn' => 'x',
            'body_en' => 'v1 body', 'body_bn' => 'x', 'status' => 'published',
        ]]];
        $this->postImport('policies', $policy)->assertOk()->assertJson(['created' => 1]);
        $this->postImport('policies', $policy)->assertOk()->assertJson(['created' => 0, 'skipped' => 1]);
        $policy['items'][0]['body_en'] = 'v2 body';
        $this->postImport('policies', $policy)->assertOk()->assertJson(['created' => 1]);
        $this->assertSame([1, 2, 3], Policy::where('kind', 'terms')->orderBy('version')->pluck('version')->all());
        $this->assertSame('archived', Policy::where('kind', 'terms')->where('version', 2)->value('status'));
        $this->assertSame('published', Policy::where('kind', 'terms')->where('version', 3)->value('status'));
    }

    public function test_caps_and_envelope_shapes(): void
    {
        $many = ['items' => array_map(fn ($i) => ['title' => 'Reply '.$i, 'body_en' => 'x', 'body_bn' => 'x'], range(1, 201))];
        $capped = $this->postImport('canned-replies', $many, preview: true);
        $capped->assertOk();
        $this->assertNotSame([], $capped->json('errors'));

        $empty = $this->postImport('canned-replies', ['items' => []], preview: true);
        $this->assertNotSame([], $empty->json('errors'));

        $unknownKind = $this->actingAs($this->makeUser('root'))
            ->postJson('/api/admin/bulk-import/nope', ['items' => [['x' => 1]]]);
        $unknownKind->assertStatus(404);
    }
}
