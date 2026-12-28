<?php

namespace Tests\Support;

use App\Models\Chapter;
use App\Models\Level;
use App\Models\Permission;
use App\Models\Question;
use App\Models\QuestionOption;
use App\Models\Subject;
use App\Models\Subscription;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use App\Models\User;
use App\Models\Voucher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Inline model fixtures (only UserFactory exists in the app) plus small
 * assertion / env helpers shared by the Porikkhar Hall feature tests.
 */
trait PorikkharFixtures
{
    /** Env vars that switch optional integrations on; cleared by default. */
    private array $integrationEnvVars = [
        'GOOGLE_CLIENT_ID', 'GOOGLE_CLIENT_SECRET', 'GOOGLE_REDIRECT_URI',
        'TURNSTILE_SECRET', 'TURNSTILE_SECRET_KEY',
        'CHAT_RELAY_SECRET', 'CHAT_RELAY_URL', 'CHAT_TOKEN_SECRET', 'CHAT_INTERNAL_SECRET',
        'R2_ACCOUNT_ID', 'R2_ACCESS_KEY_ID', 'R2_SECRET_ACCESS_KEY',
        'R2_BUCKET', 'R2_ENDPOINT', 'R2_REGION', 'R2_SKIP_VERIFY', 'R2_PUBLIC_URL',
    ];

    /** @var array<string, string|false> */
    private array $savedEnv = [];

    /**
     * Make optional integrations deterministic regardless of the local .env:
     * Google / Turnstile / chat relay / R2 all start unconfigured.
     */
    protected function clearIntegrationConfig(): void
    {
        foreach ($this->integrationEnvVars as $name) {
            if (! array_key_exists($name, $this->savedEnv)) {
                $this->savedEnv[$name] = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            }
            unset($_ENV[$name], $_SERVER[$name]);
            putenv($name);
        }

        config([
            'services.google.client_id' => null,
            'services.google.client_secret' => null,
            'services.google.redirect' => null,
            'services.turnstile.site_key' => null,
            'services.turnstile.secret' => null,
            'services.turnstile.secret_key' => null,
            'services.chat.relay_url' => null,
            'services.chat.relay_secret' => null,
            'services.chat.token_secret' => null,
            'services.chat.internal_secret' => null,
            'services.chat_relay.secret' => null,
            'services.r2.account_id' => null,
            'services.r2.access_key_id' => null,
            'services.r2.secret_access_key' => null,
            'services.r2.bucket' => null,
            'services.r2.endpoint' => null,
            'services.r2.public_url' => null,
        ]);
    }

    protected function restoreIntegrationEnv(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            if ($value === false || $value === null) {
                unset($_ENV[$name], $_SERVER[$name]);
                putenv($name);
            } else {
                $_ENV[$name] = $value;
                $_SERVER[$name] = $value;
                putenv("{$name}={$value}");
            }
        }
        $this->savedEnv = [];
    }

    /** Set env vars the way env() reads them (superglobals + putenv). */
    protected function setEnvVars(array $vars): void
    {
        foreach ($vars as $name => $value) {
            if (! array_key_exists($name, $this->savedEnv)) {
                $this->savedEnv[$name] = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);
            }
            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv("{$name}={$value}");
        }
    }

    protected function makeUser(string $role = 'student', string $status = 'active', string $password = 'password1234'): User
    {
        return User::factory()->create([
            'email' => 'user-'.Str::lower(Str::random(10)).'@example.com',
            'password' => $password,
            'role' => $role,
            'status' => $status,
        ]);
    }

    protected function grant(User $user, string $key): void
    {
        $permission = Permission::query()->firstOrCreate(
            ['key' => $key],
            ['name_en' => Str::headline(str_replace('_', ' ', $key)), 'name_bn' => $key],
        );
        $user->permissions()->syncWithoutDetaching([$permission->id]);
        $user->unsetRelation('permissions');
    }

    /** @return array{track: Track, level: Level, subject: Subject, chapter: Chapter} */
    protected function makeCatalog(array $trackOverrides = []): array
    {
        $suffix = Str::lower(Str::random(8));
        $track = Track::create(array_merge([
            'name_en' => 'Track '.$suffix, 'name_bn' => 'ট্র্যাক',
            'slug' => 'track-'.$suffix, 'sort_order' => 0, 'is_active' => true,
        ], $trackOverrides));
        $level = Level::create([
            'track_id' => $track->id, 'name_en' => 'Level '.$suffix, 'name_bn' => 'লেভেল',
            'slug' => 'level-'.$suffix, 'sort_order' => 0, 'is_free' => true, 'is_active' => true,
        ]);
        $subject = Subject::create([
            'level_id' => $level->id, 'name_en' => 'Subject '.$suffix, 'name_bn' => 'বিষয়',
            'slug' => 'subject-'.$suffix, 'sort_order' => 0, 'is_active' => true,
        ]);
        $chapter = Chapter::create([
            'subject_id' => $subject->id, 'name_en' => 'Chapter '.$suffix, 'name_bn' => 'অধ্যায়',
            'slug' => 'chapter-'.$suffix, 'sort_order' => 0, 'is_active' => true,
        ]);

        return ['track' => $track, 'level' => $level, 'subject' => $subject, 'chapter' => $chapter];
    }

    /**
     * @param  list<array{0: string, 1: bool}>  $options  [body_en, is_correct] pairs
     * @return array{question: Question, options: Collection<int, QuestionOption>}
     */
    protected function makeQuestion(Subject $subject, array $overrides = [], array $options = [['Right', true], ['Wrong', false]]): array
    {
        $question = Question::create(array_merge([
            'subject_id' => $subject->id,
            'chapter_id' => null,
            'type' => 'single_choice',
            'difficulty' => 'easy',
            'access_scope' => 'free',
            'status' => 'active',
            'body_en' => 'Question '.Str::random(8).'?',
            'body_bn' => 'প্রশ্ন?',
            'explanation_en' => 'Because reasons.',
            'explanation_bn' => 'কারণ।',
            'marks' => 1,
            'negative_marks' => 0.25,
            'numeric_answer' => null,
        ], $overrides));

        $created = collect();
        foreach ($options as $i => [$body, $isCorrect]) {
            $created->push(QuestionOption::create([
                'question_id' => $question->id,
                'body_en' => $body,
                'body_bn' => $body,
                'is_correct' => $isCorrect,
                'sort_order' => $i,
            ]));
        }

        return ['question' => $question, 'options' => $created];
    }

    protected function makePlan(float $price = 500, int $durationDays = 30, ?int $levelId = null): SubscriptionPlan
    {
        return SubscriptionPlan::create([
            'name_en' => 'Plan '.Str::random(6),
            'name_bn' => 'প্ল্যান',
            'slug' => 'plan-'.Str::lower(Str::random(8)),
            'price' => $price,
            'duration_days' => $durationDays,
            'level_id' => $levelId,
            'is_active' => true,
            'sort_order' => 0,
        ]);
    }

    protected function makeVoucher(string $code, string $type = 'access', array $overrides = []): Voucher
    {
        return Voucher::create(array_merge([
            'code_hash' => Voucher::hashCode($code),
            'type' => $type,
            'discount_type' => null,
            'discount_value' => null,
            'plan_id' => null,
            'level_id' => null,
            'max_redemptions' => null,
            'per_user_limit' => 1,
            'redeemed_count' => 0,
            'starts_at' => null,
            'expires_at' => null,
            'is_active' => true,
            'created_by' => null,
        ], $overrides));
    }

    protected function giveSubscription(User $user, ?int $levelId = null, ?int $planId = null): Subscription
    {
        return Subscription::create([
            'user_id' => $user->id,
            'plan_id' => $planId,
            'level_id' => $levelId,
            'status' => 'active',
            'starts_at' => now()->subHour(),
            'expires_at' => now()->addDays(30),
            'source' => 'admin',
        ]);
    }

    /**
     * Fail if any forbidden key appears at any depth of a decoded payload.
     * Exact key match: e.g. `selected_numeric_answer` (the student's own
     * answer) is not `numeric_answer` (the correct answer).
     */
    protected function assertNoKeysRecursive(mixed $payload, array $forbidden, string $path = '$'): void
    {
        if (! is_array($payload)) {
            return;
        }
        foreach ($payload as $key => $value) {
            if (is_string($key)) {
                $this->assertNotContains(
                    $key,
                    $forbidden,
                    "Forbidden key '{$key}' leaked at {$path}",
                );
            }
            $this->assertNoKeysRecursive($value, $forbidden, $path.'.'.$key);
        }
    }

    /** Assert the typed error envelope and return the error array. */
    protected function assertErrorEnvelope($response, int $status, string $code): array
    {
        $response->assertStatus($status);
        $error = $response->json('error');
        $this->assertIsArray($error, 'Response has no error envelope: '.$response->getContent());
        $this->assertSame($code, $error['code'] ?? null);
        $this->assertNotEmpty($error['message_en'] ?? null);
        $this->assertNotEmpty($error['message_bn'] ?? null);
        $this->assertNotEmpty($error['request_id'] ?? null);

        return $error;
    }
}
