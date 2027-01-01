<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Middleware\PolicyGate;
use App\Models\Announcement;
use App\Models\CannedReply;
use App\Models\Chapter;
use App\Models\EmailTemplate;
use App\Models\Exam;
use App\Models\ImportBatch;
use App\Models\Level;
use App\Models\PaymentAccount;
use App\Models\Permission;
use App\Models\Policy;
use App\Models\PolicyAcceptance;
use App\Models\Question;
use App\Models\Subject;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use App\Models\User;
use App\Models\Voucher;
use App\Services\EmailService;
use App\Services\OrderService;
use App\Services\VoucherService;
use App\Support\AuditLogger;
use App\Support\ConfirmPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Bulk JSON import for admin-managed kinds.
 *
 * Contract:
 *   POST /admin/bulk-import/{kind}          commit (all-or-nothing)
 *   POST /admin/bulk-import/{kind}/preview  dry-run, no writes
 *   GET  /admin/bulk-import/templates       all templates (any bulk permission)
 *   GET  /admin/bulk-import/templates/{kind}
 *
 * Body: {"items":[...]} | bare [...] | {"<kind>":[...]} (taxonomy:
 * {"tracks":[{..., "levels":[{..., "subjects":[{..., "chapters":[...]}]}]}]}).
 * Response: {kind, preview, created, updated, skipped,
 *            errors:[{index,field,message}], ids, import_batch_id}.
 * Preview always 200 with the same validation; commit with any error
 * writes nothing and returns 422 with the same shape.
 *
 * Upsert by natural key where one exists; create-only kinds skip exact
 * duplicates. Unknown fields are rejected (allowlist). Caps: 200 items
 * (1000 taxonomy nodes), 2MB body. Commit records an ImportBatch
 * (source "json:{kind}") and an audit entry in the same transaction.
 */
class AdminBulkImportController extends Controller
{
    /** kind => permission(s) required (all of them; root bypasses). */
    private const PERMISSIONS = [
        // No manage_taxonomy key exists; nested taxonomy writes all
        // four levels, so all four grants are required.
        'taxonomy' => ['manage_tracks', 'manage_levels', 'manage_subjects', 'manage_chapters'],
        'tracks' => ['manage_tracks'],
        'levels' => ['manage_levels'],
        'subjects' => ['manage_subjects'],
        'chapters' => ['manage_chapters'],
        'questions' => ['import_questions'],
        'exams' => ['manage_exams'],
        'plans' => ['manage_plans'],
        'payment-accounts' => ['manage_payment_accounts'],
        'vouchers' => ['manage_vouchers'],
        'announcements' => ['manage_announcements'],
        'canned-replies' => ['manage_support'],
        'email-templates' => ['manage_email'],
        'policies' => ['manage_policies'],
        'users' => ['manage_students'],
    ];

    private const MAX_ITEMS = 200;

    private const MAX_TAXONOMY_NODES = 1000;

    private const MAX_BYTES = 2 * 1024 * 1024;

    /** Default preset granted to bulk-imported admins (mirrors usersStore). */
    private const DEFAULT_ADMIN_PERMISSIONS = ['manage_support', 'manage_students', 'view_analytics'];

    // ---- Templates -------------------------------------------------------

    public function templates(Request $request): JsonResponse
    {
        // Any bulk-import permission (root bypasses); ungranted admins
        // and students get nothing (route-matrix sweep).
        $user = $request->user();
        $allowed = $user !== null && collect(self::PERMISSIONS)->flatten()
            ->contains(fn (string $permission) => $user->hasPermission($permission));
        if (! $allowed) {
            throw new ApiException('forbidden', 403, 'You do not have permission to do this.', 'এটি করার অনুমতি আপনার নেই।');
        }
        $all = array_map(fn (string $kind) => $this->templatePayload($kind), array_keys(self::PERMISSIONS));

        return response()->json(['data' => $all, 'templates' => $all]);
    }

    public function template(Request $request, string $kind): JsonResponse
    {
        $this->assertKind($kind);
        $user = $request->user();
        foreach (self::PERMISSIONS[$kind] as $permission) {
            if ($user === null || ! $user->hasPermission($permission)) {
                throw new ApiException('forbidden', 403, 'You do not have permission to do this.', 'এটি করার অনুমতি আপনার নেই।');
            }
        }

        return response()->json($this->templatePayload($kind));
    }

    private function assertKind(string $kind): void
    {
        if (! isset(self::PERMISSIONS[$kind])) {
            throw new ApiException('not_found', 404, 'Unknown bulk-import kind.', 'অজানা আমদানির ধরন।');
        }
    }

    /** @return array{kind: string, permission: string, permissions: list<string>, template: array, notes_en: string, notes_bn: string} */
    private function templatePayload(string $kind): array
    {
        $t = self::TEMPLATES[$kind];

        return [
            'kind' => $kind,
            'permission' => self::PERMISSIONS[$kind][0],
            'permissions' => self::PERMISSIONS[$kind],
            'template' => $t['template'],
            'notes_en' => $t['notes_en'],
            'notes_bn' => $t['notes_bn'],
        ];
    }

    private const TEMPLATES = [
        'taxonomy' => [
            'template' => ['tracks' => [[
                'name_en' => 'Example Track', 'name_bn' => 'উদাহরণ ট্র্যাক', 'slug' => 'example-track',
                'sort_order' => 1, 'is_active' => true,
                'levels' => [[
                    'name_en' => 'Example Level', 'name_bn' => 'উদাহরণ লেভেল', 'slug' => 'example-level',
                    'is_free' => false, 'sort_order' => 1, 'is_active' => true,
                    'subjects' => [[
                        'name_en' => 'Example Subject', 'name_bn' => 'উদাহরণ বিষয়', 'slug' => 'example-subject',
                        'sort_order' => 1, 'is_active' => true,
                        'chapters' => [
                            ['name_en' => 'Example Chapter 1', 'name_bn' => 'উদাহরণ অধ্যায় ১', 'slug' => 'example-chapter-1', 'sort_order' => 1, 'is_active' => true],
                            ['name_en' => 'Example Chapter 2', 'name_bn' => 'উদাহরণ অধ্যায় ২', 'slug' => 'example-chapter-2', 'sort_order' => 2, 'is_active' => true],
                        ],
                    ]],
                ]],
            ]]],
            'notes_en' => 'Nested tracks > levels > subjects > chapters. Slug is optional (derived from name_en) and is the upsert key within the parent; re-importing updates instead of duplicating. Max 1000 nodes.',
            'notes_bn' => 'ট্র্যাক > লেভেল > বিষয় > অধ্যায় আকারে সাজানো। slug ঐচ্ছিক (name_en থেকে তৈরি হয়) এবং প্যারেন্টের মধ্যে আপসার্ট কী; আবার আমদানি করলে ডুপ্লিকেট না হয়ে হালনাগাদ হয়। সর্বোচ্চ ১০০০ নোড।',
        ],
        'tracks' => [
            'template' => ['items' => [['name_en' => 'Example Track', 'name_bn' => 'উদাহরণ ট্র্যাক', 'slug' => 'example-track', 'sort_order' => 1, 'is_active' => true]]],
            'notes_en' => 'Upsert by slug (derived from name_en when omitted), else by name_en.',
            'notes_bn' => 'slug দিয়ে আপসার্ট (না দিলে name_en থেকে তৈরি), নইলে name_en দিয়ে।',
        ],
        'levels' => [
            'template' => ['items' => [['track_id' => 1, 'track_slug' => null, 'name_en' => 'Example Level', 'name_bn' => 'উদাহরণ লেভেল', 'slug' => 'example-level', 'is_free' => false, 'sort_order' => 1, 'is_active' => true]]],
            'notes_en' => 'Replace track_id with a real track id, or use "track_slug" instead. Upsert by slug within the track.',
            'notes_bn' => 'track_id-তে আসল ট্র্যাকের আইডি বসান, অথবা "track_slug" ব্যবহার করুন। ট্র্যাকের মধ্যে slug দিয়ে আপসার্ট।',
        ],
        'subjects' => [
            'template' => ['items' => [['level_id' => 1, 'level_slug' => null, 'name_en' => 'Example Subject', 'name_bn' => 'উদাহরণ বিষয়', 'slug' => 'example-subject', 'sort_order' => 1, 'is_active' => true]]],
            'notes_en' => 'Replace level_id with a real level id, or use "level_slug" (must match exactly one level). Upsert by slug within the level.',
            'notes_bn' => 'level_id-তে আসল লেভেলের আইডি বসান, অথবা "level_slug" ব্যবহার করুন (ঠিক একটি লেভেলের সঙ্গে মিলতে হবে)। লেভেলের মধ্যে slug দিয়ে আপসার্ট।',
        ],
        'chapters' => [
            'template' => ['items' => [['subject_id' => 1, 'subject_slug' => null, 'name_en' => 'Example Chapter 1', 'name_bn' => 'উদাহরণ অধ্যায় ১', 'slug' => 'example-chapter-1', 'sort_order' => 1, 'is_active' => true]]],
            'notes_en' => 'Replace subject_id with a real subject id, or use "subject_slug" (must match exactly one subject). Upsert by slug within the subject.',
            'notes_bn' => 'subject_id-তে আসল বিষয়ের আইডি বসান, অথবা "subject_slug" ব্যবহার করুন (ঠিক একটি বিষয়ের সঙ্গে মিলতে হবে)। বিষয়ের মধ্যে slug দিয়ে আপসার্ট।',
        ],
        'questions' => [
            'template' => [
                'defaults' => ['track_id' => 1, 'level_id' => 1, 'subject_id' => 1, 'chapter_id' => null],
                'questions' => [
                    [
                        'subject_id' => 1, 'chapter_id' => 1,
                        'subject_slug' => null, 'chapter_slug' => null,
                        'track_id' => 1, 'level_id' => 1,
                        'source' => 'Example source (optional)', 'tags' => ['example', 'chapter-1'],
                        'image_url' => null, 'image_attachment_id' => null, 'sort_order' => 1,
                        'body_en' => 'Example single-choice question?', 'body_bn' => 'উদাহরণ একক-পছন্দ প্রশ্ন?',
                        'type' => 'single_choice', 'difficulty' => 'medium',
                        'access_scope' => 'subscription', 'status' => 'published',
                        'explanation_en' => 'Example explanation.', 'explanation_bn' => 'উদাহরণ ব্যাখ্যা।',
                        'marks' => 1, 'negative_marks' => 0,
                        'options' => [
                            ['body_en' => 'Correct option', 'body_bn' => 'সঠিক অপশন', 'is_correct' => true, 'sort_order' => 1],
                            ['body_en' => 'Wrong option', 'body_bn' => 'ভুল অপশন', 'is_correct' => false, 'sort_order' => 2],
                        ],
                    ],
                    [
'subject_id' => 1, 'chapter_id' => 2,
                        'subject_slug' => null, 'chapter_slug' => null,
                        'track_id' => 1, 'level_id' => 1,
                        'source' => 'Example source (optional)', 'tags' => ['example', 'chapter-1'],
                        'image_url' => null, 'image_attachment_id' => null, 'sort_order' => 1,
                                                'body_en' => 'Example multiple-choice question (select all that apply)?',
                        'body_bn' => 'উদাহরণ বহু-পছন্দ প্রশ্ন (প্রযোজ্য সবগুলো বাছুন)?',
                        'type' => 'multiple_choice', 'difficulty' => 'medium',
                        'access_scope' => 'subscription', 'status' => 'published',
                        'explanation_en' => 'Both marked options are correct.',
                        'explanation_bn' => 'চিহ্নিত দুটি অপশনই সঠিক।',
                        'marks' => 2, 'negative_marks' => 0,
                        'options' => [
                            ['body_en' => 'Correct option A', 'body_bn' => 'সঠিক অপশন ক', 'is_correct' => true],
                            ['body_en' => 'Correct option B', 'body_bn' => 'সঠিক অপশন খ', 'is_correct' => true],
                            ['body_en' => 'Wrong option', 'body_bn' => 'ভুল অপশন', 'is_correct' => false],
                        ],
                    ],
                    [
'subject_id' => 1, 'chapter_id' => 1,
                        'subject_slug' => null, 'chapter_slug' => null,
                        'track_id' => 1, 'level_id' => 1,
                        'source' => 'Example source (optional)', 'tags' => ['example', 'chapter-1'],
                        'image_url' => null, 'image_attachment_id' => null, 'sort_order' => 1,
                                                'body_en' => 'Example true/false statement.', 'body_bn' => 'উদাহরণ সত্য/মিথ্যা বক্তব্য।',
                        'type' => 'true_false', 'difficulty' => 'easy',
                        'access_scope' => 'free', 'status' => 'published',
                        'explanation_en' => 'The statement is true.', 'explanation_bn' => 'বক্তব্যটি সত্য।',
                        'marks' => 1, 'negative_marks' => 0,
                        'options' => [
                            ['body_en' => 'True', 'body_bn' => 'সত্য', 'is_correct' => true],
                            ['body_en' => 'False', 'body_bn' => 'মিথ্যা', 'is_correct' => false],
                        ],
                    ],
                    [
'subject_id' => 1, 'chapter_id' => 2,
                        'subject_slug' => null, 'chapter_slug' => null,
                        'track_id' => 1, 'level_id' => 1,
                        'source' => 'Example source (optional)', 'tags' => ['example', 'chapter-1'],
                        'image_url' => null, 'image_attachment_id' => null, 'sort_order' => 1,
                                                'body_en' => 'Example numeric question: what is 12.5 + 12.5?',
                        'body_bn' => 'উদাহরণ সংখ্যাগত প্রশ্ন: ১২.৫ + ১২.৫ = কত?',
                        'type' => 'numeric', 'difficulty' => 'easy',
                        'access_scope' => 'free', 'status' => 'published',
                        'explanation_en' => '12.5 + 12.5 = 25.', 'explanation_bn' => '১২.৫ + ১২.৫ = ২৫।',
                        'marks' => 1, 'negative_marks' => 0,
                        'numeric_answer' => 25, 'numeric_tolerance' => 0.5, 'numeric_unit' => 'units',
                    ],
                    [
                        'subject_id' => 1, 'chapter_id' => 1,
                        'subject_slug' => null, 'chapter_slug' => null,
                        'track_id' => 1, 'level_id' => 1,
                        'source' => 'Example source (optional)', 'tags' => ['example', 'chapter-1'],
                        'image_url' => null, 'image_attachment_id' => null, 'sort_order' => 1,
                        'type' => 'passage', 'difficulty' => 'medium',
                        'access_scope' => 'subscription', 'status' => 'published',
                        'passage_title_en' => 'Example passage title',
                        'passage_title_bn' => 'উদাহরণ উদ্দীপকের শিরোনাম',
                        'passage_en' => 'Example passage text. Read it carefully: the river rose by 3 metres after the rain, and the village school closed for two days.',
                        'passage_bn' => 'উদাহরণ উদ্দীপকের লেখা। মন দিয়ে পড়ুন: বৃষ্টির পর নদীর পানি ৩ মিটার বেড়েছিল এবং গ্রামের স্কুল দুই দিন বন্ধ ছিল।',
                        'body_en' => 'Read the passage and answer the questions.',
                        'body_bn' => 'উদ্দীপকটি পড়ে প্রশ্নগুলোর উত্তর দিন।',
                        'questions' => [
                            [
                                'difficulty' => 'medium', 'access_scope' => 'subscription', 'status' => 'published',
                                'source' => 'Example source (optional)', 'tags' => ['example'],
                                'image_url' => null, 'sort_order' => 1,
                                'body_en' => 'By how much did the river rise?',
                                'body_bn' => 'নদীর পানি কতটুকু বেড়েছিল?',
                                'type' => 'single_choice', 'marks' => 1, 'negative_marks' => 0,
                                'explanation_en' => 'The passage says 3 metres.',
                                'explanation_bn' => 'উদ্দীপকে ৩ মিটার বলা হয়েছে।',
                                'options' => [
                                    ['body_en' => '3 metres', 'body_bn' => '৩ মিটার', 'is_correct' => true, 'sort_order' => 1],
                                    ['body_en' => '2 metres', 'body_bn' => '২ মিটার', 'is_correct' => false, 'sort_order' => 2],
                                ],
                            ],
                            [
                                'body_en' => 'Which of these happened after the rain?',
                                'body_bn' => 'বৃষ্টির পর কোনগুলো ঘটেছিল?',
                                'type' => 'multiple_choice', 'marks' => 2, 'negative_marks' => 0,
                                'options' => [
                                    ['body_en' => 'The river rose', 'body_bn' => 'নদীর পানি বেড়েছিল', 'is_correct' => true],
                                    ['body_en' => 'The school closed', 'body_bn' => 'স্কুল বন্ধ ছিল', 'is_correct' => true],
                                    ['body_en' => 'The bridge fell', 'body_bn' => 'সেতু ভেঙে পড়েছিল', 'is_correct' => false],
                                ],
                            ],
                            [
                                'body_en' => 'The school closed for two days.',
                                'body_bn' => 'স্কুল দুই দিন বন্ধ ছিল।',
                                'type' => 'true_false', 'marks' => 1, 'negative_marks' => 0,
                                'options' => [
                                    ['body_en' => 'True', 'body_bn' => 'সত্য', 'is_correct' => true],
                                    ['body_en' => 'False', 'body_bn' => 'মিথ্যা', 'is_correct' => false],
                                ],
                            ],
                            [
                                'body_en' => 'For how many days was the school closed?',
                                'body_bn' => 'স্কুল কত দিন বন্ধ ছিল?',
                                'type' => 'numeric', 'marks' => 1, 'negative_marks' => 0,
                                'numeric_answer' => 2, 'numeric_tolerance' => 0, 'numeric_unit' => 'days',
                            ],
                        ],
                    ],
                ],
            ],
            'notes_en' => 'One language is enough: fill body_bn only (body_en "" or omitted) or body_en only; the blank side stays blank and students see the filled language. Same for options, explanations and passage text. Optional per question: subject_id/chapter_id (or subject_slug/chapter_slug), track_id/level_id cascade picks, source, tags[], image_url, image_attachment_id, sort_order; options accept sort_order. Replace the defaults ids with the real selected track/level/subject/chapter (any may be null). defaults track_id/level_id/subject_id constrain items; chapter_id in defaults is optional fallback only — set chapter_id (or chapter_slug) on each question to import many chapters of the default subject in one file (template shows chapter 1 and 2; replace with real chapter ids). An item chapter must belong to the default subject, otherwise that item fails with a per-index error. Items may use subject_slug/chapter_slug instead of ids: slugs resolve inside the selected cascade and an ambiguous slug is an error. status "published" and "active" are both live in exams and catalog counts; "draft" is not. Canonical types: single_choice (exactly one correct option), multiple_choice (one or more correct, exact set scored), true_false (exactly two options), numeric (numeric_answer, optional numeric_tolerance and numeric_unit), passage (passage_en/passage_bn text, optional passage_title_en/bn, body_en/body_bn intro, and nested questions[] children of the other four types, each with its own options/marks/explanation; children inherit subject/chapter/access_scope/status and, unless overridden, difficulty/marks/negative_marks from the parent). Passage children are never served standalone: selecting a passage in an exam includes all its children, and question/eligible counts count children, not the passage parent. Preview with POST /api/admin/questions/import/preview (or this bulk preview) before committing; child errors point at questions.{index}.questions.{child}.{field}. "items" is accepted as an alias of "questions".',
            'notes_bn' => 'একটি ভাষাই যথেষ্ট: শুধু body_bn (body_en "" বা বাদ) অথবা শুধু body_en ভরুন; খালি দিক খালি থাকবে এবং শিক্ষার্থী ভরা ভাষাটাই দেখবে। অপশন, ব্যাখ্যা ও উদ্দীপকের ক্ষেত্রেও একই। প্রতি প্রশ্নে ঐচ্ছিক: subject_id/chapter_id (বা subject_slug/chapter_slug), track_id/level_id, source, tags[], image_url, image_attachment_id, sort_order; অপশনে sort_order দেওয়া যায়। defaults-এর আইডিগুলোতে নির্বাচিত আসল ট্র্যাক/লেভেল/বিষয়/অধ্যায় বসান (যেকোনোটি null হতে পারে)। defaults-এর track_id/level_id/subject_id আইটেমকে সীমাবদ্ধ করে; defaults-এ chapter_id ঐচ্ছিক ফলব্যাক মাত্র — প্রতিটি প্রশ্নে chapter_id (বা chapter_slug) দিলে এক ফাইলে ডিফল্ট বিষয়ের অনেক অধ্যায় আমদানি করা যায় (টেমপ্লেটে অধ্যায় ১ ও ২ দেখানো হয়েছে; আসল অধ্যায়ের আইডি বসান)। আইটেমের অধ্যায় ডিফল্ট বিষয়ের মধ্যে হতে হবে, নইলে ওই আইটেমে ইনডেক্সসহ ত্রুটি আসবে। আইডির বদলে subject_slug/chapter_slug ব্যবহার করা যায়: slug নির্বাচিত ক্যাসকেডের মধ্যে খোঁজা হয় এবং অস্পষ্ট slug ত্রুটি দেয়। status "published" ও "active" দুটোই পরীক্ষা ও ক্যাটালগ গণনায় লাইভ; "draft" নয়। প্রকার: single_choice (ঠিক একটি সঠিক অপশন), multiple_choice (এক বা একাধিক সঠিক, পুরো সেট মিলতে হবে), true_false (ঠিক দুটি অপশন), numeric (numeric_answer, ঐচ্ছিক numeric_tolerance ও numeric_unit), passage (passage_en/passage_bn লেখা, ঐচ্ছিক passage_title_en/bn, body_en/body_bn ভূমিকা, এবং questions[]-এ অন্য চার প্রকারের শিশু প্রশ্ন, প্রতিটির নিজস্ব অপশন/নম্বর/ব্যাখ্যা; শিশুরা বিষয়/অধ্যায়/access_scope/status এবং না বদলালে difficulty/marks/negative_marks প্যারেন্ট থেকে পায়)। উদ্দীপকের শিশু প্রশ্ন আলাদাভাবে কখনো আসে না: পরীক্ষায় উদ্দীপক নির্বাচিত হলে সব শিশু প্রশ্ন আসে, এবং প্রশ্ন/যোগ্য গণনায় প্যারেন্ট নয়, শিশুদের গণনা হয়। কমিটের আগে POST /api/admin/questions/import/preview (অথবা এই বাল্ক প্রিভিউ) দিয়ে যাচাই করুন; শিশু প্রশ্নের ত্রুটি questions.{index}.questions.{child}.{field} আকারে আসে। "questions"-এর বিকল্প হিসেবে "items"-ও চলবে।',
        ],
        'exams' => [
            'template' => ['items' => [[
                'title_en' => 'Example Model Test', 'title_bn' => 'উদাহরণ মডেল টেস্ট', 'mode' => 'model_test',
                'track_id' => 1, 'track_slug' => null, 'level_id' => 1, 'level_slug' => null,
                'starts_at' => '2027-01-10T10:00:00+06:00', 'ends_at' => '2027-01-10T12:00:00+06:00',
                'duration_minutes' => 60, 'question_count' => 20, 'negative_marking' => false,
                'leaderboard_enabled' => true, 'attempt_limit' => 1, 'status' => 'draft',
                'question_ids' => [],
            ]]],
            'notes_en' => 'Replace track_id/level_id with real ids (or use track_slug/level_slug, or null). mode: practice|adhoc|scheduled|model_test; scheduled/model_test need starts_at and ends_at. Create-only: same title_en + starts_at is skipped. question_ids (existing question ids; a passage id expands to all its children, a child id selects its whole passage group) are attached as the fixed question set. question_count counts answerable questions (passage children), and defaults to the expanded fixed-set size.',
            'notes_bn' => 'track_id/level_id-তে আসল আইডি বসান (অথবা track_slug/level_slug, অথবা null)। mode: practice|adhoc|scheduled|model_test; scheduled/model_test-এ starts_at ও ends_at লাগবে। শুধু তৈরি হয়: একই title_en + starts_at বাদ যাবে। question_ids (বিদ্যমান প্রশ্নের আইডি) নির্দিষ্ট প্রশ্নসেট হিসেবে যুক্ত হয়।',
        ],
        'plans' => [
            'template' => ['items' => [
                [
                    'name_en' => 'Example Monthly Plan', 'name_bn' => 'উদাহরণ মাসিক প্ল্যান', 'slug' => 'example-monthly-plan',
                    'price' => 499, 'promo_price' => null, 'duration_days' => 30,
                    'scope_type' => 'levels', 'level_ids' => [1], 'level_slugs' => [], 'level_id' => null, 'level_slug' => null, 'track_id' => null, 'track_slug' => null,
                    'description_en' => 'Example plan description.', 'description_bn' => 'উদাহরণ প্ল্যানের বিবরণ।',
                    'sort_order' => 1, 'is_active' => true,
                ],
                [
                    'name_en' => 'Example Track Plan', 'name_bn' => 'উদাহরণ ট্র্যাক প্ল্যান', 'slug' => 'example-track-plan',
                    'price' => 999, 'promo_price' => null, 'duration_days' => 90,
                    'scope_type' => 'track', 'track_id' => 1, 'track_slug' => null, 'level_ids' => [], 'level_slugs' => [], 'level_id' => null, 'level_slug' => null,
                    'description_en' => 'Covers every level of the track, including future levels.',
                    'description_bn' => 'ট্র্যাকের সব লেভেল, ভবিষ্যতের লেভেলসহ।',
                    'sort_order' => 2, 'is_active' => true,
                ],
                [
                    'name_en' => 'Example All Levels Plan', 'name_bn' => 'উদাহরণ সব লেভেল প্ল্যান', 'slug' => 'example-all-levels-plan',
                    'price' => 1499, 'promo_price' => null, 'duration_days' => 180,
                    'scope_type' => 'all', 'track_id' => null, 'track_slug' => null,
                    'level_ids' => [], 'level_slugs' => [], 'level_id' => null, 'level_slug' => null,
                    'description_en' => 'Covers all levels.', 'description_bn' => 'সব লেভেল অন্তর্ভুক্ত।',
                    'sort_order' => 3, 'is_active' => true,
                ],
            ]],
            'notes_en' => 'Scope: scope_type all|track|levels. track needs track_slug or track_id (dynamic: future levels included); levels needs level_slugs[] or level_ids[] (one or many, e.g. SSC General + Science); all ignores track/levels. Legacy level_id/level_slug still works (single level; null = all). Omitting scope on update keeps the existing scope. Upsert by slug, else name_en. promo_price must be below price. Free/nearly-free or >366-day plans are root-only.',
            'notes_bn' => 'পরিধি: scope_type all|track|levels। track-এ track_slug বা track_id লাগবে (ভবিষ্যতের লেভেলও অন্তর্ভুক্ত); levels-এ level_slugs[] বা level_ids[] লাগবে (এক বা একাধিক); all-এ ট্র্যাক/লেভেল উপেক্ষিত। পুরনো level_id/level_slug-ও চলবে (একটি লেভেল; null = সব)। আপডেটে পরিধি না দিলে আগেরটাই থাকবে। slug, নইলে name_en দিয়ে আপসার্ট। promo_price মূল্যের কম হতে হবে। ফ্রি/প্রায়-ফ্রি বা ৩৬৬ দিনের বেশি প্ল্যান শুধু রুটের জন্য।',
        ],
        'payment-accounts' => [
            'template' => ['items' => [[
                'method' => 'bkash', 'name_en' => 'bKash Personal', 'name_bn' => 'বিকাশ পার্সোনাল',
                'account_number' => '01XXXXXXXXX', 'account_name' => 'Example Name',
                'instructions_en' => 'Send money, then submit the transaction id.', 'instructions_bn' => 'টাকা পাঠিয়ে ট্রানজ্যাকশন আইডি জমা দিন।',
                'is_active' => true, 'sort_order' => 1,
                'bank_name' => null, 'branch_name' => null, 'branch' => null, 'routing_number' => null,
            ]]],
            'notes_en' => 'Upsert by method + account_number. Commit needs password confirmation (current_password or a recently confirmed session).',
            'notes_bn' => 'method + account_number দিয়ে আপসার্ট। কমিটে পাসওয়ার্ড নিশ্চিতকরণ লাগবে (current_password অথবা সম্প্রতি নিশ্চিত সেশন)।',
        ],
        'vouchers' => [
            'template' => ['items' => [[
                'code' => 'EXAMPLE-CODE-2026', 'type' => 'discount', 'discount_type' => 'percent', 'discount_value' => 10,
                'plan_id' => null, 'scope_type' => 'levels', 'level_ids' => [1], 'level_slugs' => [], 'level_id' => null, 'level_slug' => null, 'track_id' => null, 'track_slug' => null,
                'max_redemptions' => 100, 'per_user_limit' => 1,
                'starts_at' => null, 'expires_at' => null, 'is_active' => true,
                'min_order_amount' => null, 'max_discount_amount' => null, 'allowed_email' => null,
            ]]],
            'notes_en' => 'Codes are stored hashed only; an existing code is skipped, never updated. type: access|discount. Scope: scope_type all|track|levels with track_slug/track_id or level_slugs[]/level_ids[] (legacy level_id works); with plan_id and no scope fields the voucher follows the plan. Non-root minting caps apply (finite caps required). Commit needs password confirmation.',
            'notes_bn' => 'কোড শুধু হ্যাশ আকারে সংরক্ষিত হয়; বিদ্যমান কোড বাদ যায়, হালনাগাদ হয় না। type: access|discount। পরিধি: scope_type all|track|levels, সঙ্গে track_slug/track_id বা level_slugs[]/level_ids[] (পুরনো level_id-ও চলবে); plan_id থাকলে ও পরিধি না দিলে ভাউচার প্ল্যানের পরিধি অনুসরণ করে। রুট-ছাড়া মিন্টিং সীমা প্রযোজ্য (সীমা দিতেই হবে)। কমিটে পাসওয়ার্ড নিশ্চিতকরণ লাগবে।',
        ],
        'announcements' => [
            'template' => ['items' => [[
                'title_en' => 'Example announcement', 'title_bn' => 'উদাহরণ ঘোষণা',
                'body_en' => 'Example announcement body.', 'body_bn' => 'উদাহরণ ঘোষণার বিবরণ।',
                'is_active' => false, 'published_at' => '2027-01-01T00:00:00+06:00', 'ends_at' => null,
                'target_type' => 'all', 'target_role' => null, 'target_level_id' => null,
                'display_type' => 'banner', 'is_important' => false,
            ]]],
            'notes_en' => 'Create-only: same title_en + published_at is skipped. target_type: all|role|level (role needs target_role, level needs target_level_id). display_type: banner|modal|ticker.',
            'notes_bn' => 'শুধু তৈরি হয়: একই title_en + published_at বাদ যাবে। target_type: all|role|level (role-এ target_role, level-এ target_level_id লাগবে)। display_type: banner|modal|ticker।',
        ],
        'canned-replies' => [
            'template' => ['items' => [['title' => 'Example reply', 'body_en' => 'Thanks for reaching out. We will reply soon.', 'body_bn' => 'যোগাযোগের জন্য ধন্যবাদ। শীঘ্রই উত্তর দেব।', 'is_active' => true]]],
            'notes_en' => 'Upsert by title.',
            'notes_bn' => 'title দিয়ে আপসার্ট।',
        ],
        'email-templates' => [
            'template' => ['items' => [[
                'key' => 'welcome_example', 'name_en' => 'Welcome (example)', 'name_bn' => 'স্বাগতম (উদাহরণ)',
                'subject_en' => 'Welcome to Porikkhar Hall', 'subject_bn' => 'পরীক্ষার হলে স্বাগতম',
                'body_en' => 'Hello {{name}}, welcome!', 'body_bn' => 'হ্যালো {{name}}, স্বাগতম!',
                'is_active' => true,
            ]]],
            'notes_en' => 'Upsert by key (snake_case). The key itself never changes on update.',
            'notes_bn' => 'key (snake_case) দিয়ে আপসার্ট। হালনাগাদে key বদলায় না।',
        ],
        'policies' => [
            'template' => ['items' => [[
                'kind' => 'refund', 'version' => null, 'title_en' => 'Refund Policy (example)', 'title_bn' => 'রিফান্ড নীতিমালা (উদাহরণ)',
                'body_en' => 'Example policy body.', 'body_bn' => 'উদাহরণ নীতিমালার বিবরণ।',
                'status' => 'draft', 'requires_acceptance' => false,
            ]]],
            'notes_en' => 'Without "version": identical to the latest version of that kind is skipped, otherwise a new version (max+1) is created. With "version": upserts that kind+version. status: draft|published|archived; publishing archives older published versions. A published version with acceptances cannot be edited.',
            'notes_bn' => '"version" ছাড়া: ওই kind-এর সর্বশেষ সংস্করণের সঙ্গে হুবহু মিললে বাদ, নইলে নতুন সংস্করণ (সর্বোচ্চ+১) তৈরি হয়। "version" দিলে সেই kind+version আপসার্ট হয়। status: draft|published|archived; প্রকাশ করলে আগের প্রকাশিত সংস্করণ আর্কাইভ হয়। সম্মতি পাওয়া প্রকাশিত সংস্করণ বদলানো যায় না।',
        ],
        'users' => [
            'template' => ['items' => [['name' => 'Example Student', 'email' => 'student@example.com', 'phone' => null, 'role' => 'student', 'locale' => 'bn']]],
            'notes_en' => 'Create-only by email: existing emails are skipped and never modified. New users get a random password plus a password-reset invite email. role: student|admin; admin items require root and get the default support-agent preset. Passwords are never imported.',
            'notes_bn' => 'email দিয়ে শুধু তৈরি হয়: বিদ্যমান email বাদ যায় এবং কখনো বদলায় না। নতুন ব্যবহারকারী এলোমেলো পাসওয়ার্ড ও পাসওয়ার্ড-রিসেট আমন্ত্রণ ইমেইল পান। role: student|admin; admin আইটেমে রুট লাগবে এবং ডিফল্ট সাপোর্ট-এজেন্ট প্রিসেট পাবে। পাসওয়ার্ড কখনো আমদানি হয় না।',
        ],
    ];

    // ---- Import ----------------------------------------------------------

    public function preview(Request $request, string $kind): JsonResponse
    {
        return $this->handle($request, $kind, preview: true);
    }

    public function import(Request $request, string $kind): JsonResponse
    {
        return $this->handle($request, $kind, preview: false);
    }

    private function handle(Request $request, string $kind, bool $preview): JsonResponse
    {
        $this->assertKind($kind);
        $user = $request->user();
        foreach (self::PERMISSIONS[$kind] as $permission) {
            if ($user === null || ! $user->hasPermission($permission)) {
                throw new ApiException('forbidden', 403, 'You do not have permission to do this.', 'এটি করার অনুমতি আপনার নেই।');
            }
        }
        if (strlen((string) $request->getContent()) > self::MAX_BYTES) {
            throw new ApiException('payload_too_large', 413, 'Import payload exceeds 2MB.', 'আমদানির ডেটা ২MB-এর বেশি।');
        }

        // Questions delegate to the question import logic (defaults
        // cascade, slug resolution, per-index ancestry errors) and are
        // adapted back into the bulk response shape.
        if ($kind === 'questions') {
            return $this->handleQuestions($request, $preview);
        }

        $errors = [];
        $items = $this->extractItems($request, $kind, $errors);
        if ($items === null) {
            return $this->result($kind, $preview, 0, 0, 0, $errors, [], null, $preview ? 200 : 422);
        }

        // Plan phase: validate + resolve natural keys (queries only).
        $plan = $kind === 'taxonomy'
            ? $this->planTaxonomy($items, $errors)
            : $this->planFlat($request, $kind, $items, $errors);

        $counts = ['create' => 0, 'update' => 0, 'skip' => 0];
        foreach ($plan as $entry) {
            $counts[$entry['action']]++;
        }

        if ($errors !== []) {
            // Preview reports; commit aborts with zero writes.
            return $this->result($kind, $preview, $counts['create'], $counts['update'], $counts['skip'], $errors, [], null, $preview ? 200 : 422);
        }
        if ($preview) {
            return $this->result($kind, true, $counts['create'], $counts['update'], $counts['skip'], [], [], null, 200);
        }

        $this->assertStepUp($request, $kind, $plan);

        $invites = [];
        [$ids, $batchId] = DB::transaction(function () use ($request, $kind, $plan, $counts, &$invites) {
            $ids = $this->execute($request, $kind, $plan, $invites);
            $batch = ImportBatch::create([
                'user_id' => $request->user()->id,
                'source' => 'json:'.$kind,
                'status' => 'committed',
                'question_count' => count($plan),
                'imported_count' => $counts['create'] + $counts['update'],
                'meta' => [
                    'kind' => $kind, 'created' => $counts['create'], 'updated' => $counts['update'],
                    'skipped' => $counts['skip'], 'ids' => $ids,
                ],
            ]);
            AuditLogger::logStrict($request, 'bulk_import.committed', ImportBatch::class, $batch->id, [
                'kind' => $kind, 'created' => $counts['create'], 'updated' => $counts['update'],
                'skipped' => $counts['skip'], 'import_batch_id' => (int) $batch->id,
            ]);

            return [$ids, (int) $batch->id];
        });

        if ($kind === 'policies') {
            PolicyGate::forgetCache();
        }
        foreach ($invites as $invite) {
            $this->sendInvite($invite['user'], $invite['token']);
        }

        return $this->result($kind, false, $counts['create'], $counts['update'], $counts['skip'], [], $ids, $batchId, 200);
    }

    private function result(string $kind, bool $preview, int $created, int $updated, int $skipped, array $errors, array $ids, ?int $batchId, int $status): JsonResponse
    {
        return response()->json([
            'kind' => $kind,
            'preview' => $preview,
            'created' => $created,
            'updated' => $updated,
            'skipped' => $skipped,
            'errors' => $errors,
            'ids' => $ids,
            'import_batch_id' => $batchId,
        ], $status);
    }

/**
     * Bulk questions kind: delegate preview/commit to
     * AdminQuestionController (the canonical defaults-cascade logic)
     * and adapt to the bulk shape {kind,preview,created,updated,
     * skipped,errors,ids,import_batch_id} plus the question-import
     * fields {total,valid,invalid,defaults,resolved,imported}.
     * Permission was already checked by handle().
     */
    private function handleQuestions(Request $request, bool $preview): JsonResponse
    {
        $controller = app(AdminQuestionController::class);

        if ($preview) {
            $data = json_decode((string) $controller->importPreview($request)->getContent(), true) ?: [];

            return response()->json([
                'kind' => 'questions',
                'preview' => true,
                'created' => (int) ($data['valid'] ?? 0),
                'updated' => 0,
                'skipped' => 0,
                'errors' => $data['errors'] ?? [],
                'ids' => [],
                'import_batch_id' => null,
                'total' => (int) ($data['total'] ?? 0),
                'valid' => (int) ($data['valid'] ?? 0),
                'invalid' => (int) ($data['invalid'] ?? 0),
                'defaults' => $data['defaults'] ?? null,
                'resolved' => $data['resolved'] ?? [],
                'chapters' => $data['chapters'] ?? [],
            ]);
        }

        try {
            $data = json_decode((string) $controller->import($request)->getContent(), true) ?: [];
        } catch (ValidationException $e) {
            $errors = [];
            foreach ($e->errors() as $path => $messages) {
                $index = -1;
                $field = $path;
                if (preg_match('/^questions\.(\d+)\.(.+)$/', $path, $m) === 1) {
                    $index = (int) $m[1];
                    $field = $m[2];
                } elseif (preg_match('/^questions\.(\d+)$/', $path, $m) === 1) {
                    $index = (int) $m[1];
                    $field = 'questions';
                }
                foreach ($messages as $message) {
                    $errors[] = ['index' => $index, 'field' => $field,
                        'message' => $message, 'path' => $path];
                }
            }

            return response()->json([
                'kind' => 'questions',
                'preview' => false,
                'created' => 0,
                'updated' => 0,
                'skipped' => 0,
                'errors' => $errors,
                'ids' => [],
                'import_batch_id' => null,
                'imported' => 0,
            ], 422);
        }

        return response()->json([
            'kind' => 'questions',
            'preview' => false,
            'created' => (int) ($data['imported'] ?? 0),
            'updated' => 0,
            'skipped' => 0,
            'errors' => [],
            'ids' => $data['ids'] ?? [],
            'import_batch_id' => $data['import_batch_id'] ?? null,
            'imported' => (int) ($data['imported'] ?? 0),
            'total' => (int) ($data['total'] ?? 0),
            'valid' => (int) ($data['valid'] ?? 0),
            'invalid' => (int) ($data['invalid'] ?? 0),
            'defaults' => $data['defaults'] ?? null,
            'resolved' => $data['resolved'] ?? [],
                'chapters' => $data['chapters'] ?? [],
        ]);
    }

    /** Sensitive kinds keep the single-record controllers' step-up rules. */
    private function assertStepUp(Request $request, string $kind, array $plan): void
    {
        $needed = match ($kind) {
            'payment-accounts', 'vouchers' => true,
            'plans' => collect($plan)->contains(fn ($e) => ($e['data']['promo_price'] ?? null) !== null),
            'users' => collect($plan)->contains(fn ($e) => ($e['data']['role'] ?? 'student') === 'admin' && $e['action'] === 'create'),
            default => false,
        };
        if ($needed) {
            ConfirmPassword::assert($request);
        }
    }

    /**
     * Normalize body shapes to a list of items. Returns null (with
     * errors filled) when the envelope itself is unusable.
     *
     * @param  list<array{index: int, field: string, message: string}>  $errors
     * @return list<mixed>|null
     */
    private function extractItems(Request $request, string $kind, array &$errors): ?array
    {
        $body = $request->json()->all();
        if (! is_array($body) || $body === []) {
            $errors[] = ['index' => -1, 'field' => 'items', 'message' => 'Provide {"items":[...]} or a bare JSON array.'];

            return null;
        }
        if (array_is_list($body)) {
            $items = $body;
        } else {
            $wrapper = null;
            foreach (['items', $kind, str_replace('-', '_', $kind), $kind === 'taxonomy' ? 'tracks' : null] as $key) {
                if ($key !== null && array_key_exists($key, $body)) {
                    $wrapper = $key;
                    break;
                }
            }
            if ($wrapper === null && $kind === 'taxonomy' && isset($body['name_en'])) {
                $items = [$body]; // single nested track object
            } elseif ($wrapper === null) {
                $errors[] = ['index' => -1, 'field' => 'items', 'message' => 'Provide {"items":[...]} or {"'.$kind.'":[...]}.'];

                return null;
            } else {
                foreach (array_keys($body) as $key) {
                    if (! in_array($key, [$wrapper, 'current_password', 'preview'], true)) {
                        $errors[] = ['index' => -1, 'field' => (string) $key, 'message' => 'Unknown top-level field.'];
                    }
                }
                if ($errors !== []) {
                    return null;
                }
                $items = $body[$wrapper];
            }
        }
        if (! is_array($items) || ! array_is_list($items) || $items === []) {
            $errors[] = ['index' => -1, 'field' => 'items', 'message' => 'Items must be a non-empty JSON array.'];

            return null;
        }
        if ($kind !== 'taxonomy' && count($items) > self::MAX_ITEMS) {
            $errors[] = ['index' => -1, 'field' => 'items', 'message' => 'At most '.self::MAX_ITEMS.' items per import.'];

            return null;
        }

        return $items;
    }

    // ---- Validation helpers ----------------------------------------------

    /**
     * Validate one item against allowlist rules. Returns normalized data
     * (only provided allowlisted fields) or null when errors were added.
     */
    private function validateItem(mixed $item, int $index, array $rules, array &$errors, string $path = ''): ?array
    {
        if (! is_array($item) || (array_is_list($item) && $item !== [])) {
            $errors[] = ['index' => $index, 'field' => $path !== '' ? $path : 'item', 'message' => 'Each item must be a JSON object.'];

            return null;
        }
        $ok = true;
        foreach (array_keys($item) as $key) {
            if (! array_key_exists($key, $rules)) {
                $errors[] = ['index' => $index, 'field' => ($path !== '' ? $path.'.' : '').$key, 'message' => 'Unknown field.'];
                $ok = false;
            }
        }
        $validator = Validator::make($item, $rules);
        if ($validator->fails()) {
            foreach ($validator->errors()->toArray() as $field => $messages) {
                foreach ($messages as $message) {
                    $errors[] = ['index' => $index, 'field' => ($path !== '' ? $path.'.' : '').$field, 'message' => $message];
                }
            }
            $ok = false;
        }
        if (! $ok) {
            return null;
        }
        $data = [];
        foreach (array_keys($rules) as $key) {
            if (array_key_exists($key, $item)) {
                $data[$key] = $item[$key];
            }
        }

        return $data;
    }

    /**
     * Single-language items are first-class in every kind: for a
     * bilingual pair ({base}_en/{base}_bn) one filled side is enough.
     * Both blank is a per-index validation error, never a DB 500.
     * A blank English side is filled from Bangla (the *_en column is
     * the natural key / legacy NOT NULL column for these kinds); a
     * blank Bangla side stays null and the UI falls back to English.
     * Questions are the exception: they keep the blank side blank.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{index: int, field: string, message: string}>  $errors
     */
    private function bilingualPair(array &$data, int $index, string $base, array &$errors): bool
    {
        $en = trim((string) ($data[$base.'_en'] ?? ''));
        $bn = trim((string) ($data[$base.'_bn'] ?? ''));
        if ($en === '' && $bn === '') {
            $errors[] = ['index' => $index, 'field' => $base.'_en',
                'message' => "Provide {$base}_en or {$base}_bn (one language is enough)."];

            return false;
        }
        if ($en === '') {
            $data[$base.'_en'] = $data[$base.'_bn'];
        }

        return true;
    }

    /** True when applying $data would change the model (for skip counting). */
    private function differs(Model $model, array $data): bool
    {
        foreach ($data as $key => $value) {
            $current = $model->getAttribute($key);
            if ($current instanceof \DateTimeInterface) {
                $current = $current->format('Y-m-d H:i:s');
                $value = $value === null ? null : \Illuminate\Support\Carbon::parse((string) $value)->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            } elseif (is_bool($current)) {
                $value = $value === null ? null : (bool) $value;
            } elseif (is_numeric($current) && is_numeric($value)) {
                if ((float) $current !== (float) $value) {
                    return true;
                }
                continue;
            }
            if ((string) ($current ?? '') !== (string) ($value ?? '')) {
                return true;
            }
        }

        return false;
    }

    private function entry(string $action, ?Model $model, array $data, array $extra = []): array
    {
        return ['action' => $action, 'model' => $model, 'data' => $data, 'extra' => $extra];
    }

    /** Upsert entry: create / update (changed) / skip (identical). */
    private function upsertEntry(?Model $existing, array $data, array $extra = []): array
    {
        if ($existing === null) {
            return $this->entry('create', null, $data, $extra);
        }

        return $this->entry($this->differs($existing, $data) ? 'update' : 'skip', $existing, $data, $extra);
    }


    /** Normalize date fields to app-timezone wall time so storage and duplicate checks agree. */
    private function normalizeDates(array $data, array $fields): array
    {
        foreach ($fields as $field) {
            if (! empty($data[$field])) {
                $data[$field] = \Illuminate\Support\Carbon::parse((string) $data[$field])
                    ->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            }
        }

        return $data;
    }

    // ---- Taxonomy (nested + flat) ----------------------------------------

    private function taxonomyRules(string $level): array
    {
        $rules = [
            'name_en' => ['sometimes', 'nullable', 'string', 'max:190'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:190'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:190', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
        if ($level === 'levels') {
            $rules['is_free'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }

    /**
     * Normalize a taxonomy node: require a name, derive slug/name_en.
     * Returns null on error (already recorded).
     */
    private function normalizeNode(array $data, int $index, string $path, array &$errors): ?array
    {
        $nameEn = trim((string) ($data['name_en'] ?? ''));
        $nameBn = trim((string) ($data['name_bn'] ?? ''));
        if ($nameEn === '' && $nameBn === '') {
            $errors[] = ['index' => $index, 'field' => $path.'.name_en', 'message' => 'A name (English or Bangla) is required.'];

            return null;
        }
        if ($nameEn === '') {
            $data['name_en'] = $nameBn;
        }
        if (empty($data['slug'])) {
            $slug = Str::slug((string) $data['name_en']);
            if ($slug === '') {
                $errors[] = ['index' => $index, 'field' => $path.'.slug', 'message' => 'Slug is required when it cannot be derived from name_en.'];

                return null;
            }
            $data['slug'] = $slug;
        }
        foreach (['sort_order'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = (int) $data[$k];
            }
        }
        foreach (['is_active', 'is_free'] as $k) {
            if (isset($data[$k])) {
                $data[$k] = (bool) $data[$k];
            }
        }

        return $data;
    }

    /** Find existing node by slug within parent, else by name_en within parent. */
    private function findNode(string $modelClass, ?string $parentKey, ?int $parentId, array $data): ?Model
    {
        $base = $modelClass::query();
        if ($parentKey !== null) {
            $base->where($parentKey, $parentId);
        }
        $bySlug = (clone $base)->where('slug', $data['slug'])->first();
        if ($bySlug !== null) {
            return $bySlug;
        }

        return (clone $base)->where('name_en', $data['name_en'])->first();
    }

    /**
     * Plan nested taxonomy. Entries carry extra: {level, parent_index}
     * where parent_index refers to an earlier plan entry (null for
     * tracks) so execution can wire foreign keys for new parents.
     * Existing-parent resolution for preview counts uses the resolved
     * parent model when the parent already exists; children of a
     * to-be-created parent are always creates.
     */
    private function planTaxonomy(array $items, array &$errors): array
    {
        $plan = [];
        $nodes = 0;
        $seen = []; // path-key => plan index, for within-file duplicates

        $walk = function (array $list, string $level, ?int $parentPlanIndex, ?Model $parentModel, string $pathPrefix) use (&$walk, &$plan, &$errors, &$nodes, &$seen): void {
            $childKey = ['tracks' => 'levels', 'levels' => 'subjects', 'subjects' => 'chapters', 'chapters' => null][$level];
            $modelClass = ['tracks' => Track::class, 'levels' => Level::class, 'subjects' => Subject::class, 'chapters' => Chapter::class][$level];
            $parentKey = ['tracks' => null, 'levels' => 'track_id', 'subjects' => 'level_id', 'chapters' => 'subject_id'][$level];

            foreach ($list as $i => $raw) {
                $index = $nodes;
                $nodes++;
                if ($nodes > self::MAX_TAXONOMY_NODES) {
                    if ($nodes === self::MAX_TAXONOMY_NODES + 1) {
                        $errors[] = ['index' => -1, 'field' => 'items', 'message' => 'At most '.self::MAX_TAXONOMY_NODES.' taxonomy nodes per import.'];
                    }
                    continue;
                }
                $path = $pathPrefix === '' ? "{$level}[{$i}]" : "{$pathPrefix}.{$level}[{$i}]";
                $rules = $this->taxonomyRules($level);
                if ($childKey !== null) {
                    $rules[$childKey] = ['sometimes', 'array'];
                }
                $data = $this->validateItem($raw, $index, $rules, $errors, $path);
                if ($data === null) {
                    continue;
                }
                $children = $childKey !== null ? ($data[$childKey] ?? []) : [];
                unset($data[$childKey]);
                if (! array_is_list($children)) {
                    $errors[] = ['index' => $index, 'field' => "{$path}.{$childKey}", 'message' => 'Must be an array.'];
                    continue;
                }
                $data = $this->normalizeNode($data, $index, $path, $errors);
                if ($data === null) {
                    continue;
                }

                $seenKey = ($parentPlanIndex ?? 'root').'|'.$level.'|'.$data['slug'];
                if (isset($seen[$seenKey])) {
                    // Within-file duplicate: sequential upsert of the first.
                    $first = $plan[$seen[$seenKey]];
                    $plan[] = $this->entry($first['action'] === 'create' || $this->differs($first['model'] ?? new $modelClass, $data) ? 'update' : 'skip',
                        $first['model'], $data, ['level' => $level, 'parent_index' => $parentPlanIndex, 'dup_of' => $seen[$seenKey]]);
                    $myIndex = count($plan) - 1;
                } else {
                    $existing = null;
                    if ($parentKey === null) {
                        $existing = $this->findNode($modelClass, null, null, $data);
                    } elseif ($parentModel !== null) {
                        $existing = $this->findNode($modelClass, $parentKey, (int) $parentModel->getKey(), $data);
                    }
                    // Slug collision with a different parent's node is fine
                    // (unique within parent); tracks slug is global and
                    // findNode already matched it.
                    $plan[] = $this->upsertEntry($existing, $data, ['level' => $level, 'parent_index' => $parentPlanIndex]);
                    $myIndex = count($plan) - 1;
                    $seen[$seenKey] = $myIndex;
                }

                if ($children !== []) {
                    $myModel = $plan[$myIndex]['model'];
                    $walk($children, $childKey, $myIndex, $myModel, $path);
                }
            }
        };

        $walk($items, 'tracks', null, null, '');

        return $plan;
    }

    /** Resolve parent id from {parent}_id or {parent}_slug; records errors. */
    private function resolveParent(array &$data, string $parent, string $modelClass, int $index, array &$errors): bool
    {
        $idKey = $parent.'_id';
        $slugKey = $parent.'_slug';
        $id = $data[$idKey] ?? null;
        $slug = $data[$slugKey] ?? null;
        unset($data[$slugKey]);
        if ($id !== null && $slug !== null) {
            $errors[] = ['index' => $index, 'field' => $slugKey, 'message' => "Provide only one of {$idKey} and {$slugKey}."];

            return false;
        }
        if ($slug !== null) {
            $matches = $modelClass::query()->where('slug', $slug)->limit(2)->pluck('id')->all();
            if (count($matches) === 0) {
                $errors[] = ['index' => $index, 'field' => $slugKey, 'message' => "No {$parent} with this slug."];

                return false;
            }
            if (count($matches) > 1) {
                $errors[] = ['index' => $index, 'field' => $slugKey, 'message' => "Slug matches multiple {$parent}s; use {$idKey} instead."];

                return false;
            }
            $data[$idKey] = (int) $matches[0];
        } elseif ($id !== null) {
            if (! $modelClass::query()->whereKey((int) $id)->exists()) {
                $errors[] = ['index' => $index, 'field' => $idKey, 'message' => "No {$parent} with this id."];

                return false;
            }
            $data[$idKey] = (int) $id;
        }

        return true;
    }

    private function planFlatTaxonomy(string $kind, array $items, array &$errors): array
    {
        $modelClass = ['tracks' => Track::class, 'levels' => Level::class, 'subjects' => Subject::class, 'chapters' => Chapter::class][$kind];
        $parent = ['tracks' => null, 'levels' => ['track', Track::class, 'track_id'], 'subjects' => ['level', Level::class, 'level_id'], 'chapters' => ['subject', Subject::class, 'subject_id']][$kind];
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $rules = $this->taxonomyRules($kind);
            if ($parent !== null) {
                $rules[$parent[2]] = ['sometimes', 'nullable', 'integer', 'min:1'];
                $rules[$parent[0].'_slug'] = ['sometimes', 'nullable', 'string', 'max:190'];
            }
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null) {
                continue;
            }
            if ($parent !== null) {
                if (empty($data[$parent[2]]) && empty($data[$parent[0].'_slug'])) {
                    $errors[] = ['index' => $i, 'field' => $parent[2], 'message' => "Provide {$parent[2]} or {$parent[0]}_slug."];
                    continue;
                }
                if (! $this->resolveParent($data, $parent[0], $parent[1], $i, $errors)) {
                    continue;
                }
            }
            $data = $this->normalizeNode($data, $i, '', $errors);
            if ($data === null) {
                continue;
            }
            $seenKey = ($parent !== null ? $data[$parent[2]] : 'root').'|'.$data['slug'];
            if (isset($seen[$seenKey])) {
                $first = $plan[$seen[$seenKey]];
                $plan[] = $this->entry('update', $first['model'], $data, ['level' => $kind, 'dup_of' => $seen[$seenKey]]);
                continue;
            }
            $existing = $parent === null
                ? $this->findNode($modelClass, null, null, $data)
                : $this->findNode($modelClass, $parent[2], (int) $data[$parent[2]], $data);
            $plan[] = $this->upsertEntry($existing, $data, ['level' => $kind]);
            $seen[$seenKey] = count($plan) - 1;
        }

        return $plan;
    }

    // ---- Flat kinds --------------------------------------------------------

    private function planFlat(Request $request, string $kind, array $items, array &$errors): array
    {
        if (in_array($kind, ['tracks', 'levels', 'subjects', 'chapters'], true)) {
            return $this->planFlatTaxonomy($kind, $items, $errors);
        }

        return match ($kind) {
            'exams' => $this->planExams($items, $errors),
            'plans' => $this->planPlans($request, $items, $errors),
            'payment-accounts' => $this->planPaymentAccounts($items, $errors),
            'vouchers' => $this->planVouchers($request, $items, $errors),
            'announcements' => $this->planAnnouncements($items, $errors),
            'canned-replies' => $this->planSimple($items, $errors, CannedReply::class, 'title', [
                'title' => ['required', 'string', 'max:120'],
                'body_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
                'body_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
                'is_active' => ['sometimes', 'boolean'],
            ], ['body']),
            'email-templates' => $this->planSimple($items, $errors, EmailTemplate::class, 'key', [
                'key' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
                'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
                'name_bn' => ['sometimes', 'nullable', 'string', 'max:120'],
                'subject_en' => ['sometimes', 'nullable', 'string', 'max:255'],
                'subject_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
                'body_en' => ['sometimes', 'nullable', 'string', 'max:50000'],
                'body_bn' => ['sometimes', 'nullable', 'string', 'max:50000'],
                'is_active' => ['sometimes', 'boolean'],
            ], ['name', 'subject', 'body']),
            'policies' => $this->planPolicies($items, $errors),
            'users' => $this->planUsers($request, $items, $errors),
            default => [],
        };
    }

    /** Generic upsert-by-unique-field kinds (canned replies, email templates). */
    /** @param  list<string>  $bilingualPairs  bases where one language is enough */
    private function planSimple(array $items, array &$errors, string $modelClass, string $keyField, array $rules, array $bilingualPairs = []): array
    {
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null) {
                continue;
            }
            $pairsOk = true;
            foreach ($bilingualPairs as $base) {
                $pairsOk = $this->bilingualPair($data, $i, $base, $errors) && $pairsOk;
            }
            if (! $pairsOk) {
                continue;
            }
            if (isset($data['is_active'])) {
                $data['is_active'] = (bool) $data['is_active'];
            }
            $key = (string) $data[$keyField];
            if (isset($seen[$key])) {
                $plan[] = $this->entry('update', $plan[$seen[$key]]['model'], $data, ['dup_of' => $seen[$key]]);
                continue;
            }
            $existing = $modelClass::query()->where($keyField, $key)->first();
            $plan[] = $this->upsertEntry($existing, $data);
            $seen[$key] = count($plan) - 1;
        }

        return $plan;
    }

    private function planExams(array $items, array &$errors): array
    {
        $rules = [
            'title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'title_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mode' => ['required', Rule::in(['practice', 'adhoc', 'scheduled', 'model_test'])],
            'track_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'track_slug' => ['sometimes', 'nullable', 'string', 'max:190'],
            'level_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'level_slug' => ['sometimes', 'nullable', 'string', 'max:190'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'duration_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'question_count' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'negative_marking' => ['sometimes', 'boolean'],
            'leaderboard_enabled' => ['sometimes', 'boolean'],
            'attempt_limit' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'status' => ['sometimes', Rule::in(['draft', 'active', 'archived'])],
            'question_ids' => ['sometimes', 'array', 'max:200'],
            'question_ids.*' => ['integer', 'min:1'],
        ];
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null || ! $this->bilingualPair($data, $i, 'title', $errors)) {
                continue;
            }
            if (! $this->resolveParent($data, 'track', Track::class, $i, $errors)
                || ! $this->resolveParent($data, 'level', Level::class, $i, $errors)) {
                continue;
            }
            if (in_array($data['mode'], ['scheduled', 'model_test'], true)
                && (empty($data['starts_at']) || empty($data['ends_at']))) {
                $errors[] = ['index' => $i, 'field' => 'starts_at', 'message' => 'Scheduled and model-test exams need both starts_at and ends_at.'];
                continue;
            }
            if (! empty($data['starts_at']) && ! empty($data['ends_at'])
                && strtotime((string) $data['ends_at']) <= strtotime((string) $data['starts_at'])) {
                $errors[] = ['index' => $i, 'field' => 'ends_at', 'message' => 'ends_at must be after starts_at.'];
                continue;
            }
            $data = $this->normalizeDates($data, ['starts_at', 'ends_at']);
            $questionIds = array_values(array_unique(array_map('intval', $data['question_ids'] ?? [])));
            unset($data['question_ids']);
            if ($questionIds !== []) {
                $found = Question::query()->whereIn('id', $questionIds)->pluck('id')->map(fn ($v) => (int) $v)->all();
                $missing = array_values(array_diff($questionIds, $found));
                if ($missing !== []) {
                    $errors[] = ['index' => $i, 'field' => 'question_ids', 'message' => 'Unknown question id(s): '.implode(', ', $missing).'.'];
                    continue;
                }
                // question_count counts answerable questions: a
                // passage contributes its live children.
                $roots = Question::query()->whereIn('id', $questionIds)
                    ->get(['id', 'parent_id', 'type'])
                    ->map(fn (Question $q) => $q->parent_id !== null ? (int) $q->parent_id : (int) $q->id)
                    ->unique()->values()->all();
                $childCounts = Question::query()->whereIn('parent_id', $roots)
                    ->whereIn('status', Question::LIVE_STATUSES)
                    ->groupBy('parent_id')->selectRaw('parent_id, COUNT(*) as c')
                    ->pluck('c', 'parent_id');
                $rootTypes = Question::query()->whereIn('id', $roots)->pluck('type', 'id');
                $expanded = 0;
                foreach ($roots as $rootId) {
                    $expanded += Question::normalizeType((string) ($rootTypes[$rootId] ?? '')) === 'passage'
                        ? (int) ($childCounts[$rootId] ?? 0) : 1;
                }
                $data['question_count'] ??= max(1, $expanded);
            }
            foreach (['negative_marking', 'leaderboard_enabled'] as $k) {
                if (isset($data[$k])) {
                    $data[$k] = (bool) $data[$k];
                }
            }
            $startsKey = empty($data['starts_at']) ? '' : \Illuminate\Support\Carbon::parse((string) $data['starts_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            $dupKey = $data['title_en'].'|'.$startsKey;
            $existing = Exam::query()->where('title_en', $data['title_en'])
                ->when($startsKey === '', fn ($q) => $q->whereNull('starts_at'), fn ($q) => $q->where('starts_at', $startsKey))
                ->first();
            if ($existing !== null || isset($seen[$dupKey])) {
                $plan[] = $this->entry('skip', $existing, $data, ['question_ids' => $questionIds]);
            } else {
                $plan[] = $this->entry('create', null, $data, ['question_ids' => $questionIds]);
            }
            $seen[$dupKey] = true;
        }

        return $plan;
    }

    /**
     * Resolve import scope fields (scope_type, track_id/track_slug,
     * level_ids/level_slugs, legacy level_id/level_slug) in $data to
     * a canonical PlanScope, replacing the input keys with scope
     * columns. Returns null (errors recorded) on any bad reference.
     * Level slugs resolve inside the given track when one is set.
     *
     * @param  array<string, mixed>  $data
     * @param  list<array{index: int, field: string, message: string}>  $errors
     */
    private function resolveImportScope(array &$data, int $index, array &$errors, ?array $existingScope, ?array $fallbackScope, bool $legacyNullMeansAll): ?array
    {
        // Track slug -> id.
        $trackSlug = $data['track_slug'] ?? null;
        unset($data['track_slug']);
        if ($trackSlug !== null) {
            $matches = Track::query()->where('slug', $trackSlug)->limit(2)->pluck('id')->all();
            if (count($matches) !== 1) {
                $errors[] = ['index' => $index, 'field' => 'track_slug',
                    'message' => count($matches) === 0 ? 'No track with this slug.' : 'Slug matches multiple tracks; use track_id instead.'];

                return null;
            }
            if (! empty($data['track_id']) && (int) $data['track_id'] !== (int) $matches[0]) {
                $errors[] = ['index' => $index, 'field' => 'track_slug', 'message' => 'track_slug does not match track_id.'];

                return null;
            }
            $data['track_id'] = (int) $matches[0];
        }
        // Legacy single level (id or slug).
        if (! $this->resolveParent($data, 'level', Level::class, $index, $errors)) {
            return null;
        }
        // Level slugs -> ids (inside the track when given).
        $levelIds = array_map('intval', (array) ($data['level_ids'] ?? []));
        foreach ((array) ($data['level_slugs'] ?? []) as $slug) {
            $matches = Level::query()->where('slug', $slug)
                ->when(! empty($data['track_id']), fn ($q) => $q->where('track_id', (int) $data['track_id']))
                ->limit(2)->pluck('id')->all();
            if (count($matches) !== 1) {
                $errors[] = ['index' => $index, 'field' => 'level_slugs',
                    'message' => count($matches) === 0
                        ? "No level with slug \"{$slug}\"."
                        : "Level slug \"{$slug}\" matches multiple levels; add track_slug or use level_ids."];

                return null;
            }
            $levelIds[] = (int) $matches[0];
        }
        unset($data['level_slugs']);
        if ($levelIds !== [] || ($data['scope_type'] ?? null) === 'levels') {
            if (! empty($data['level_id'])) {
                $levelIds[] = (int) $data['level_id'];
            }
            $data['level_ids'] = array_values(array_unique($levelIds));
        }
        try {
            $scope = \App\Support\PlanScope::normalize($data, $existingScope, $fallbackScope,
                legacyNullMeansAll: $legacyNullMeansAll);
        } catch (ApiException $e) {
            $field = array_key_first($e->extra['errors'] ?? []) ?? 'scope_type';
            $errors[] = ['index' => $index, 'field' => $field, 'message' => $e->messageEn];

            return null;
        }
        unset($data['scope_type'], $data['track_id'], $data['level_ids'], $data['level_id']);
        $data = array_merge($data, \App\Support\PlanScope::columns($scope));

        return $scope;
    }

    private function planPlans(Request $request, array $items, array &$errors): array
    {
        $rules = [
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:120'],
            'slug' => ['sometimes', 'nullable', 'string', 'max:120', 'regex:/^[a-z0-9-]+$/'],
            'price' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'duration_days' => ['required', 'integer', 'min:1', 'max:3650'],
            'level_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'level_slug' => ['sometimes', 'nullable', 'string', 'max:190'],
            'scope_type' => ['sometimes', 'nullable', Rule::in(['all', 'track', 'levels'])],
            'track_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'track_slug' => ['sometimes', 'nullable', 'string', 'max:190'],
            'level_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'level_ids.*' => ['integer', 'min:1'],
            'level_slugs' => ['sometimes', 'nullable', 'array', 'max:500'],
            'level_slugs.*' => ['string', 'max:190'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'promo_price' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
        ];
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null || ! $this->bilingualPair($data, $i, 'name', $errors)) {
                continue;
            }
            if (empty($data['slug'])) {
                $data['slug'] = Str::slug($data['name_en']);
                if ($data['slug'] === '') {
                    $errors[] = ['index' => $i, 'field' => 'slug', 'message' => 'Slug is required when it cannot be derived from name_en.'];
                    continue;
                }
            }
            $price = (float) $data['price'];
            $promo = ($data['promo_price'] ?? null) !== null ? (float) $data['promo_price'] : null;
            $effective = ($promo !== null && $promo < $price) ? $promo : $price;
            if ($promo !== null && $promo >= $price && $effective > 0) {
                $errors[] = ['index' => $i, 'field' => 'promo_price', 'message' => 'Promo price must be lower than the price.'];
                continue;
            }
            $existing = SubscriptionPlan::query()->where('slug', $data['slug'])->first()
                ?? SubscriptionPlan::query()->where('name_en', $data['name_en'])->first();
            // Scope: explicit fields win; omitted scope keeps the
            // existing plan's scope on update, defaults to all on
            // create (legacy level_id null = all).
            $scope = $this->resolveImportScope($data, $i, $errors,
                $existing !== null ? \App\Support\PlanScope::fromModel($existing) : null,
                \App\Support\PlanScope::all(), true);
            if ($scope === null) {
                continue;
            }
            // Non-root economics guard, mirroring AdminOpsController::assertPlanShape.
            if (! $request->user()->isRoot()) {
                $duration = (int) $data['duration_days'];
                $economicsChanged = $existing !== null && ($price !== (float) $existing->price
                    || $promo !== ($existing->promo_price !== null ? (float) $existing->promo_price : null)
                    || $duration !== (int) $existing->duration_days
                    || \App\Support\PlanScope::signature($scope) !== \App\Support\PlanScope::signature(\App\Support\PlanScope::fromModel($existing)));
                $guardError = null;
                if (OrderService::isEpsilonPrice($effective, $price)) {
                    $wasEpsilon = $existing !== null && OrderService::isEpsilonPrice(
                        OrderService::effectivePrice($existing), (float) $existing->price);
                    $activating = ($data['is_active'] ?? true) && ! ($existing?->is_active);
                    if (! $wasEpsilon || $activating || $economicsChanged) {
                        $guardError = 'Only root can create, make nearly-free, activate, or change a free or nearly-free plan.';
                    }
                } elseif (($economicsChanged || $existing === null) && $effective < $duration / 10) {
                    $guardError = 'Plan price is too low for its duration. Only root can create such a plan.';
                }
                if ($guardError === null && $duration > 366) {
                    $guardError = 'Only root can create a plan longer than 366 days.';
                }
                if ($guardError !== null) {
                    $errors[] = ['index' => $i, 'field' => 'price', 'message' => $guardError];
                    continue;
                }
            }
            if (isset($data['is_active'])) {
                $data['is_active'] = (bool) $data['is_active'];
            }
            $seenKey = $data['slug'];
            if (isset($seen[$seenKey])) {
                $plan[] = $this->entry('update', $plan[$seen[$seenKey]]['model'], $data,
                    ['dup_of' => $seen[$seenKey], 'scope' => $scope]);
                continue;
            }
            $entry = $this->upsertEntry($existing, $data, ['scope' => $scope]);
            // A pivot-only scope change (levels [A] -> [A,B]) leaves
            // every column identical; it is still an update.
            if ($entry['action'] === 'skip' && $existing !== null
                && \App\Support\PlanScope::signature($scope) !== \App\Support\PlanScope::signature(\App\Support\PlanScope::fromModel($existing))) {
                $entry['action'] = 'update';
            }
            $plan[] = $entry;
            $seen[$seenKey] = count($plan) - 1;
        }

        return $plan;
    }

    private function planPaymentAccounts(array $items, array &$errors): array
    {
        $rules = [
            'method' => ['required', 'string', 'max:32', 'regex:/^[a-z0-9_-]+$/'],
            'name_en' => ['sometimes', 'nullable', 'string', 'max:120'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:120'],
            'account_number' => ['required', 'string', 'max:64'],
            'account_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'instructions_en' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'instructions_bn' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'bank_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'branch_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'branch' => ['sometimes', 'nullable', 'string', 'max:120'],
            'routing_number' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null || ! $this->bilingualPair($data, $i, 'name', $errors)) {
                continue;
            }
            if (array_key_exists('branch', $data)) {
                $data['branch_name'] ??= $data['branch'];
                unset($data['branch']);
            }
            if (isset($data['is_active'])) {
                $data['is_active'] = (bool) $data['is_active'];
            }
            $key = $data['method'].'|'.$data['account_number'];
            if (isset($seen[$key])) {
                $plan[] = $this->entry('update', $plan[$seen[$key]]['model'], $data, ['dup_of' => $seen[$key]]);
                continue;
            }
            $existing = PaymentAccount::query()
                ->where('method', $data['method'])->where('account_number', $data['account_number'])->first();
            $plan[] = $this->upsertEntry($existing, $data);
            $seen[$key] = count($plan) - 1;
        }

        return $plan;
    }

    private function planVouchers(Request $request, array $items, array &$errors): array
    {
        $rules = [
            'code' => ['required', 'string', 'min:10', 'max:64', 'regex:/^[A-Za-z0-9-]+$/'],
            'type' => ['required', Rule::in(['access', 'discount'])],
            'discount_type' => ['sometimes', 'nullable', Rule::in(['percent', 'fixed'])],
            'discount_value' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'plan_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:subscription_plans,id'],
            'level_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:levels,id'],
            'level_slug' => ['sometimes', 'nullable', 'string', 'max:190'],
            'scope_type' => ['sometimes', 'nullable', Rule::in(['all', 'track', 'levels'])],
            'track_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'track_slug' => ['sometimes', 'nullable', 'string', 'max:190'],
            'level_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'level_ids.*' => ['integer', 'min:1'],
            'level_slugs' => ['sometimes', 'nullable', 'array', 'max:500'],
            'level_slugs.*' => ['string', 'max:190'],
            'max_redemptions' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:1000000'],
            'per_user_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'expires_at' => ['sometimes', 'nullable', 'date'],
            'is_active' => ['sometimes', 'nullable', 'boolean'],
            'min_order_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'max_discount_amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:10000000'],
            'allowed_email' => ['sometimes', 'nullable', 'email:rfc', 'max:190'],
        ];
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null) {
                continue;
            }
            if ($data['type'] === 'discount'
                && (empty($data['discount_type']) || ! isset($data['discount_value']) || (float) $data['discount_value'] <= 0)) {
                $errors[] = ['index' => $i, 'field' => 'discount_value', 'message' => 'Discount vouchers need a discount type and a positive value.'];
                continue;
            }
            if ($data['type'] === 'discount' && $data['discount_type'] === 'percent' && (float) $data['discount_value'] > 100) {
                $errors[] = ['index' => $i, 'field' => 'discount_value', 'message' => 'Percent discount cannot exceed 100.'];
                continue;
            }
            if (! empty($data['starts_at']) && ! empty($data['expires_at'])
                && strtotime((string) $data['expires_at']) <= strtotime((string) $data['starts_at'])) {
                $errors[] = ['index' => $i, 'field' => 'expires_at', 'message' => 'Voucher expiry must be after its start.'];
                continue;
            }
            try {
                VoucherService::assertMintAllowed($request->user(), $data);
            } catch (ApiException $e) {
                $errors[] = ['index' => $i, 'field' => 'type', 'message' => $e->messageEn];
                continue;
            }
            // Scope: explicit fields (clamped to the plan), else the
            // plan's scope, else all — same as voucher minting.
            $voucherPlan = ! empty($data['plan_id'])
                ? SubscriptionPlan::query()->find((int) $data['plan_id']) : null;
            $scope = $this->resolveImportScope($data, $i, $errors, null,
                $voucherPlan !== null ? \App\Support\PlanScope::fromModel($voucherPlan) : \App\Support\PlanScope::all(),
                false);
            if ($scope === null) {
                continue;
            }
            if ($voucherPlan !== null) {
                $clamped = \App\Support\PlanScope::intersect($scope, \App\Support\PlanScope::fromModel($voucherPlan));
                if ($clamped !== null && \App\Support\PlanScope::signature($clamped) !== \App\Support\PlanScope::signature($scope)) {
                    $scope = $clamped;
                    $data = array_merge($data, \App\Support\PlanScope::columns($scope));
                }
            }
            $data = $this->normalizeDates($data, ['starts_at', 'expires_at']);
            $code = strtoupper(trim($data['code']));
            $hash = Voucher::hashCode($code);
            unset($data['code']); // plaintext never reaches storage or logs
            $data['code_hash'] = $hash;
            $existing = Voucher::query()->where('code_hash', $hash)->first();
            if ($existing !== null || isset($seen[$hash])) {
                $plan[] = $this->entry('skip', $existing, $data, ['scope' => $scope]);
            } else {
                $plan[] = $this->entry('create', null, $data, ['scope' => $scope]);
            }
            $seen[$hash] = true;
        }

        return $plan;
    }

    private function planAnnouncements(array $items, array &$errors): array
    {
        $rules = [
            'title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'title_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body_en' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'body_bn' => ['sometimes', 'nullable', 'string', 'max:10000'],
            'is_active' => ['sometimes', 'boolean'],
            'published_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
            'target_type' => ['sometimes', Rule::in(['all', 'role', 'level'])],
            'target_role' => ['sometimes', 'nullable', Rule::in(['student', 'admin', 'root'])],
            'target_level_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:levels,id'],
            'display_type' => ['sometimes', Rule::in(['banner', 'modal', 'ticker'])],
            'is_important' => ['sometimes', 'boolean'],
        ];
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null
                || ! $this->bilingualPair($data, $i, 'title', $errors)
                || ! $this->bilingualPair($data, $i, 'body', $errors)) {
                continue;
            }
            $type = $data['target_type'] ?? 'all';
            if ($type === 'role' && empty($data['target_role'])) {
                $errors[] = ['index' => $i, 'field' => 'target_role', 'message' => 'Role-targeted announcements need a target role.'];
                continue;
            }
            if ($type === 'level' && empty($data['target_level_id'])) {
                $errors[] = ['index' => $i, 'field' => 'target_level_id', 'message' => 'Level-targeted announcements need a target level.'];
                continue;
            }
            if (! empty($data['published_at']) && ! empty($data['ends_at'])
                && strtotime((string) $data['ends_at']) <= strtotime((string) $data['published_at'])) {
                $errors[] = ['index' => $i, 'field' => 'ends_at', 'message' => 'End time must be after publish time.'];
                continue;
            }
            foreach (['is_active', 'is_important'] as $k) {
                if (isset($data[$k])) {
                    $data[$k] = (bool) $data[$k];
                }
            }
            $data = $this->normalizeDates($data, ['published_at', 'ends_at']);
            $publishedKey = empty($data['published_at']) ? '' : \Illuminate\Support\Carbon::parse((string) $data['published_at'])->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s');
            $dupKey = $data['title_en'].'|'.$publishedKey;
            $existing = Announcement::query()->where('title_en', $data['title_en'])
                ->when($publishedKey === '', fn ($q) => $q->whereNull('published_at'), fn ($q) => $q->where('published_at', $publishedKey))
                ->first();
            if ($existing !== null || isset($seen[$dupKey])) {
                $plan[] = $this->entry('skip', $existing, $data);
            } else {
                $plan[] = $this->entry('create', null, $data);
            }
            $seen[$dupKey] = true;
        }

        return $plan;
    }

    private function planPolicies(array $items, array &$errors): array
    {
        $rules = [
            'kind' => ['required', 'string', 'max:64', 'regex:/^[a-z][a-z0-9_-]*$/'],
            'version' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100000'],
            'title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'title_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body_en' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'body_bn' => ['sometimes', 'nullable', 'string', 'max:100000'],
            'status' => ['sometimes', Rule::in(['draft', 'published', 'archived'])],
            'requires_acceptance' => ['sometimes', 'boolean'],
        ];
        $plan = [];
        $seenVersions = []; // kind => highest version planned/seen in this file
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null
                || ! $this->bilingualPair($data, $i, 'title', $errors)
                || ! $this->bilingualPair($data, $i, 'body', $errors)) {
                continue;
            }
            if (isset($data['requires_acceptance'])) {
                $data['requires_acceptance'] = (bool) $data['requires_acceptance'];
            }
            $kind = $data['kind'];
            $version = $data['version'] ?? null;
            unset($data['version']);

            if ($version !== null) {
                $existing = Policy::query()->where('kind', $kind)->where('version', (int) $version)->first();
                $seenVersions[$kind] = max($seenVersions[$kind] ?? 0, (int) $version);
                if ($existing === null) {
                    $plan[] = $this->entry('create', null, $data, ['version' => (int) $version]);
                } elseif ($this->policyLocked($existing) && $this->differs($existing, $data)) {
                    $errors[] = ['index' => $i, 'field' => 'version', 'message' => 'A published policy with acceptances cannot be edited; import a new version.'];
                } else {
                    $plan[] = $this->upsertEntry($existing, $data, ['version' => (int) $version]);
                }
                continue;
            }

            $latest = Policy::query()->where('kind', $kind)->orderByDesc('version')->first();
            $identical = $latest !== null
                && $latest->title_en === $data['title_en'] && $latest->title_bn === ($data['title_bn'] ?? null)
                && $latest->body_en === $data['body_en'] && $latest->body_bn === ($data['body_bn'] ?? null)
                && (($data['status'] ?? $latest->status) === $latest->status);
            if ($identical && ! isset($seenVersions[$kind])) {
                $plan[] = $this->entry('skip', $latest, $data, ['version' => (int) $latest->version]);
                $seenVersions[$kind] = (int) $latest->version;
                continue;
            }
            $next = max((int) ($latest?->version ?? 0), $seenVersions[$kind] ?? 0) + 1;
            $seenVersions[$kind] = $next;
            $plan[] = $this->entry('create', null, $data, ['version' => $next]);
        }

        return $plan;
    }

    private function policyLocked(Policy $policy): bool
    {
        return $policy->status === 'published'
            && PolicyAcceptance::query()->where('policy_id', $policy->id)->exists();
    }

    private function planUsers(Request $request, array $items, array &$errors): array
    {
        $rules = [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:32'],
            'role' => ['sometimes', Rule::in(['student', 'admin'])],
            'locale' => ['sometimes', Rule::in(['bn', 'en'])],
        ];
        $plan = [];
        $seen = [];
        foreach ($items as $i => $raw) {
            $data = $this->validateItem($raw, $i, $rules, $errors);
            if ($data === null) {
                continue;
            }
            $data['email'] = strtolower(trim($data['email']));
            $data['role'] ??= 'student';
            if ($data['role'] === 'admin' && ! $request->user()->isRoot()) {
                $errors[] = ['index' => $i, 'field' => 'role', 'message' => 'Only root can bulk-import admin users.'];
                continue;
            }
            $existing = User::query()->where('email', $data['email'])->first();
            if ($existing !== null || isset($seen[$data['email']])) {
                // Create-only: never modify role/password/profile of an
                // existing account through import.
                $plan[] = $this->entry('skip', $existing, $data);
            } else {
                $plan[] = $this->entry('create', null, $data);
            }
            $seen[$data['email']] = true;
        }

        return $plan;
    }

    // ---- Execution (commit only, inside transaction) -----------------------

    /** @return list<int> ids of created/updated rows, in plan order */
    private function execute(Request $request, string $kind, array $plan, array &$invites): array
    {
        $ids = [];
        $resolved = []; // plan index => model (taxonomy parent wiring, dups)

        foreach ($plan as $idx => $entry) {
            $data = $entry['data'];
            $extra = $entry['extra'];

            if (isset($extra['dup_of'])) {
                $model = $resolved[$extra['dup_of']] ?? $entry['model'];
                if ($entry['action'] === 'update' && $model !== null) {
                    $model->forceFill($data)->save();
                    if (isset($extra['scope'])) {
                        \App\Support\PlanScope::syncPivot($model, $extra['scope']);
                    }
                }
                $resolved[$idx] = $model;
                if ($model !== null && $entry['action'] !== 'skip') {
                    $ids[] = (int) $model->getKey();
                }
                continue;
            }
            if ($entry['action'] === 'skip') {
                $resolved[$idx] = $entry['model'];
                continue;
            }

            $model = match ($kind) {
                'taxonomy', 'tracks', 'levels', 'subjects', 'chapters'
                    => $this->executeTaxonomyNode($entry, $resolved),
                'exams' => $this->executeExam($request, $entry),
                'plans' => $this->executePlan($request, $entry),
                'vouchers' => $this->executeVoucher($request, $entry),
                'policies' => $this->executePolicy($request, $entry),
                'users' => $this->executeUser($entry, $invites),
                default => $this->executeGeneric($kind, $entry),
            };
            $resolved[$idx] = $model;
            $ids[] = (int) $model->getKey();
        }

        return $ids;
    }

    private function executeTaxonomyNode(array $entry, array $resolved): Model
    {
        $level = $entry['extra']['level'];
        $modelClass = ['tracks' => Track::class, 'levels' => Level::class, 'subjects' => Subject::class, 'chapters' => Chapter::class][$level];
        $data = $entry['data'];
        $parentKey = ['tracks' => null, 'levels' => 'track_id', 'subjects' => 'level_id', 'chapters' => 'subject_id'][$level];
        if ($parentKey !== null && ! isset($data[$parentKey])) {
            $parent = $resolved[$entry['extra']['parent_index']] ?? null;
            $data[$parentKey] = (int) $parent->getKey();
        }
        if ($entry['action'] === 'update') {
            $model = $entry['model'];
            $model->forceFill($data)->save();

            return $model;
        }
        $model = new $modelClass;
        $model->forceFill($data)->save();

        return $model;
    }

    private function executeExam(Request $request, array $entry): Exam
    {
        $exam = Exam::create(array_merge($entry['data'], ['created_by' => $request->user()->id]));
        $questionIds = $entry['extra']['question_ids'] ?? [];
        if ($questionIds !== []) {
            $sync = [];
            foreach (array_values($questionIds) as $position => $questionId) {
                $sync[$questionId] = ['position' => $position];
            }
            $exam->questions()->sync($sync);
        }

        return $exam;
    }

    private function executePlan(Request $request, array $entry): SubscriptionPlan
    {
        $actorId = $request->user()->id;
        $scope = $entry['extra']['scope'] ?? null;
        if ($entry['action'] === 'create') {
            $plan = SubscriptionPlan::create(array_merge($entry['data'], [
                'created_by' => $actorId, 'updated_by' => $actorId,
            ]));
            if ($scope !== null) {
                \App\Support\PlanScope::syncPivot($plan, $scope);
            }

            return $plan;
        }
        /** @var SubscriptionPlan $plan */
        $plan = $entry['model'];
        $economicsChanged = $scope !== null
            && \App\Support\PlanScope::signature($scope) !== \App\Support\PlanScope::signature(\App\Support\PlanScope::fromModel($plan));
        foreach (['price', 'promo_price', 'duration_days', 'level_id'] as $field) {
            if (array_key_exists($field, $entry['data'])
                && (string) ($plan->getAttribute($field) ?? '') !== (string) ($entry['data'][$field] ?? '')) {
                $economicsChanged = true;
            }
        }
        $plan->forceFill(array_merge($entry['data'], ['updated_by' => $actorId]))->save();
        if ($scope !== null) {
            \App\Support\PlanScope::syncPivot($plan, $scope);
        }
        if ($economicsChanged) {
            $plan->economicsEditors()->syncWithoutDetaching([$actorId]);
        }

        return $plan;
    }

    private function executeVoucher(Request $request, array $entry): Voucher
    {
        $actor = $request->user();
        $data = $entry['data'];
        $voucher = Voucher::create(array_merge(
            \App\Support\PlanScope::columns($entry['extra']['scope'] ?? \App\Support\PlanScope::fromLevelId(
                isset($data['level_id']) ? (int) $data['level_id'] : null)), [
            'code_hash' => $data['code_hash'],
            'type' => $data['type'],
            'discount_type' => $data['type'] === 'discount' ? $data['discount_type'] : null,
            'discount_value' => $data['type'] === 'discount' ? $data['discount_value'] : null,
            'plan_id' => $data['plan_id'] ?? null,
            'max_redemptions' => $data['max_redemptions'] ?? null,
            'per_user_limit' => $data['per_user_limit'] ?? 1,
            'redeemed_count' => 0,
            'starts_at' => $data['starts_at'] ?? null,
            'expires_at' => $data['expires_at'] ?? null,
            'is_active' => $data['is_active'] ?? true,
            'min_order_amount' => $data['min_order_amount'] ?? null,
            'max_discount_amount' => $data['max_discount_amount'] ?? null,
            'allowed_email' => isset($data['allowed_email']) ? strtolower($data['allowed_email']) : null,
            'created_by' => $actor->id,
            'updated_by' => $actor->id,
            'minted_by_root' => $actor->role === 'root',
            'non_root_touched' => $actor->role !== 'root',
        ]));
        if (isset($entry['extra']['scope'])) {
            \App\Support\PlanScope::syncPivot($voucher, $entry['extra']['scope']);
        }
        $voucher->editors()->syncWithoutDetaching([$actor->id]);

        return $voucher;
    }

    private function executePolicy(Request $request, array $entry): Policy
    {
        $data = $entry['data'];
        $status = $data['status'] ?? 'draft';
        if ($entry['action'] === 'create') {
            $policy = Policy::create(array_merge($data, [
                'version' => $entry['extra']['version'],
                'status' => $status,
                'published_at' => $status === 'published' ? now() : null,
                'created_by' => $request->user()->id,
            ]));
        } else {
            /** @var Policy $policy */
            $policy = $entry['model'];
            $policy->forceFill($data)->save();
            if ($status === 'published' && $policy->published_at === null) {
                $policy->forceFill(['published_at' => now()])->save();
            }
        }
        if ($policy->status === 'published') {
            Policy::query()->where('kind', $policy->kind)->where('id', '!=', $policy->id)
                ->where('status', 'published')->update(['status' => 'archived']);
        }

        return $policy;
    }

    private function executeUser(array $entry, array &$invites): User
    {
        $data = $entry['data'];
        $user = User::create([
            'name' => $data['name'],
            'email' => $data['email'],
            'phone' => $data['phone'] ?? null,
            'role' => $data['role'],
            'status' => 'active',
            'locale' => $data['locale'] ?? 'bn',
            // Random unknown password; the invite reset token is the
            // only way in (mirrors AdminOpsController::usersStore).
            'password' => Hash::make(Str::random(48)),
        ]);
        if ($data['role'] === 'admin') {
            $permissionIds = collect(self::DEFAULT_ADMIN_PERMISSIONS)->map(fn (string $key) => Permission::query()
                ->firstOrCreate(['key' => $key], ['name_en' => Str::headline(str_replace('_', ' ', $key)), 'name_bn' => $key])->id)->all();
            $user->permissions()->syncWithoutDetaching($permissionIds);
        }
        $token = Str::random(64);
        DB::table('password_reset_tokens')->insert([
            'email' => $user->email, 'token' => hash('sha256', $token), 'created_at' => now(),
        ]);
        $invites[] = ['user' => $user, 'token' => $token];

        return $user;
    }

    private function executeGeneric(string $kind, array $entry): Model
    {
        $modelClass = [
            'payment-accounts' => PaymentAccount::class,
            'announcements' => Announcement::class,
            'canned-replies' => CannedReply::class,
            'email-templates' => EmailTemplate::class,
        ][$kind];
        if ($entry['action'] === 'update') {
            $model = $entry['model'];
            $model->forceFill($entry['data'])->save();

            return $model;
        }
        $model = new $modelClass;
        $model->forceFill($entry['data'])->save();

        return $model;
    }

    private function sendInvite(User $user, string $token): void
    {
        $frontend = rtrim((string) (config('services.frontend.url') ?: ''), '/');
        app(EmailService::class)->queueRaw(
            $user->email,
            'Your Porikkhar Hall account',
            'An account was created for you. Set your password: '
                .($frontend !== '' ? $frontend.'/reset-password#token='.$token.'&email='.urlencode($user->email) : $token)."\n",
            'invite',
            null,
            (int) $user->id,
        );
    }
}
