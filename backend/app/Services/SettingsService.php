<?php

namespace App\Services;

use App\Models\FeatureFlag;
use App\Models\SystemSetting;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Typed settings registry over the system_settings KV table.
 *
 * This is the single read path the application actually consumes:
 * maintenance gate, branding/landing (public /site), registration and
 * other feature flags, exam defaults, backup retention, cache version.
 * Admin writes go through set() (typed + cache-invalidating); the raw
 * /admin/settings/{key} endpoint also routes registry keys through here.
 *
 * Values are stored wrapped as {"value": ...} so scalars and arrays
 * round-trip unambiguously; legacy unwrapped arrays are still read.
 */
class SettingsService
{
    private const CACHE_KEY = 'ph.settings.v1';

    private const FLAGS_CACHE_KEY = 'ph.flags.v1';

    /**
     * key => [type, default, public, label_en, label_bn]
     * type: string|text|bool|int|color|url|email|array|datetime
     *
     * @var array<string, array{0: string, 1: mixed, 2: bool, 3: string, 4: string}>
     */
    public const REGISTRY = [
        'site.name_en' => ['string', 'Porikkhar Hall', true, 'Site name (EN)', 'সাইটের নাম (EN)'],
        'site.name_bn' => ['string', 'পরীক্ষার হল', true, 'Site name (BN)', 'সাইটের নাম (BN)'],
        'site.tagline_en' => ['string', 'MCQ exam practice for Bangladesh', true, 'Tagline (EN)', 'ট্যাগলাইন (EN)'],
        'site.tagline_bn' => ['string', 'বাংলাদেশের জন্য MCQ পরীক্ষা অনুশীলন', true, 'Tagline (BN)', 'ট্যাগলাইন (BN)'],
        'site.support_email' => ['email', 'support@porikkharhall.com', true, 'Support email', 'সাপোর্ট ইমেইল'],
        'site.logo_url' => ['url', null, true, 'Logo URL', 'লোগো URL'],
        'site.favicon_url' => ['url', null, true, 'Favicon URL', 'ফেভিকন URL'],
        'site.og_image_url' => ['url', null, true, 'OG image URL', 'OG ছবি URL'],
        'site.primary_color' => ['color', '#1d4ed8', true, 'Primary colour', 'প্রধান রং'],
        'site.accent_color' => ['color', '#0f766e', true, 'Accent colour', 'অ্যাকসেন্ট রং'],
        'site.meta_description_en' => ['text', 'MCQ practice for school, admission, ICAB and ICMAB.', true, 'Meta description (EN)', 'মেটা বিবরণ (EN)'],
        'site.meta_description_bn' => ['text', 'স্কুল, ভর্তি, ICAB ও ICMAB-এর জন্য MCQ অনুশীলন।', true, 'Meta description (BN)', 'মেটা বিবরণ (BN)'],
        'site.seo_title_en' => ['string', 'Porikkhar Hall — MCQ Exam Practice', true, 'SEO title (EN)', 'SEO শিরোনাম (EN)'],
        'site.seo_title_bn' => ['string', 'পরীক্ষার হল — MCQ পরীক্ষা অনুশীলন', true, 'SEO title (BN)', 'SEO শিরোনাম (BN)'],
        'site.footer_text_en' => ['text', 'Porikkhar Hall — practice, learn, succeed.', true, 'Footer text (EN)', 'ফুটার টেক্সট (EN)'],
        'site.footer_text_bn' => ['text', 'পরীক্ষার হল — অনুশীলন, শেখা, সাফল্য।', true, 'Footer text (BN)', 'ফুটার টেক্সট (BN)'],
        'site.footer_links' => ['array', [], true, 'Footer links', 'ফুটার লিংক'],
        'site.social_links' => ['array', [], true, 'Social links', 'সোশ্যাল লিংক'],
        'site.default_locale' => ['string', 'bn', true, 'Default locale', 'ডিফল্ট ভাষা'],
        'landing.hero_title_en' => ['string', 'Prepare smarter, score higher', true, 'Hero title (EN)', 'হিরো শিরোনাম (EN)'],
        'landing.hero_title_bn' => ['string', 'স্মার্ট প্রস্তুতি, বেশি নম্বর', true, 'Hero title (BN)', 'হিরো শিরোনাম (BN)'],
        'landing.hero_subtitle_en' => ['text', 'Timed MCQ exams with instant results in Bangla and English.', true, 'Hero subtitle (EN)', 'হিরো উপশিরোনাম (EN)'],
        'landing.hero_subtitle_bn' => ['text', 'বাংলা ও ইংরেজিতে তাৎক্ষণিক ফলসহ সময়ভিত্তিক MCQ পরীক্ষা।', true, 'Hero subtitle (BN)', 'হিরো উপশিরোনাম (BN)'],
        'landing.hero_image_url' => ['url', null, true, 'Hero image URL', 'হিরো ছবি URL'],
        'landing.hero_cta_text_en' => ['string', 'Start free exam', true, 'Hero CTA text (EN)', 'হিরো CTA টেক্সট (EN)'],
        'landing.hero_cta_text_bn' => ['string', 'ফ্রি পরীক্ষা শুরু করুন', true, 'Hero CTA text (BN)', 'হিরো CTA টেক্সট (BN)'],
        'landing.hero_cta_url' => ['url', '/exam/setup', true, 'Hero CTA URL', 'হিরো CTA URL'],
        'landing.hero_cta_secondary_text_en' => ['string', 'Browse courses', true, 'Hero secondary CTA text (EN)', 'হিরো দ্বিতীয় CTA টেক্সট (EN)'],
        'landing.hero_cta_secondary_text_bn' => ['string', 'কোর্স দেখুন', true, 'Hero secondary CTA text (BN)', 'হিরো দ্বিতীয় CTA টেক্সট (BN)'],
        'landing.hero_cta_secondary_url' => ['url', '/catalog', true, 'Hero secondary CTA URL', 'হিরো দ্বিতীয় CTA URL'],
        'landing.faq' => ['array', [], true, 'FAQ items', 'সাধারণ প্রশ্ন'],
        'landing.features' => ['array', [], true, 'Feature list', 'ফিচার তালিকা'],
        'maintenance.enabled' => ['bool', false, true, 'Maintenance mode', 'রক্ষণাবেক্ষণ মোড'],
        'maintenance.message_en' => ['text', 'We are doing scheduled maintenance. Please come back soon.', true, 'Maintenance message (EN)', 'রক্ষণাবেক্ষণ বার্তা (EN)'],
        'maintenance.message_bn' => ['text', 'নির্ধারিত রক্ষণাবেক্ষণ চলছে। অনুগ্রহ করে কিছুক্ষণ পরে আবার আসুন।', true, 'Maintenance message (BN)', 'রক্ষণাবেক্ষণ বার্তা (BN)'],
        'maintenance.starts_at' => ['datetime', null, true, 'Maintenance starts at', 'রক্ষণাবেক্ষণ শুরুর সময়'],
        'maintenance.ends_at' => ['datetime', null, true, 'Maintenance ends at (ETA)', 'রক্ষণাবেক্ষণ শেষের সময়'],
        'exam.default_question_count' => ['int', 10, false, 'Default question count', 'ডিফল্ট প্রশ্ন সংখ্যা'],
        'exam.default_duration_minutes' => ['int', 0, false, 'Default duration minutes (0 = 1/question)', 'ডিফল্ট সময় (মিনিট)'],
        'exam.max_question_count' => ['int', 200, false, 'Max questions per attempt', 'সর্বোচ্চ প্রশ্ন'],
        'backups.retention_count' => ['int', 14, false, 'Backup retention count', 'ব্যাকআপ সংরক্ষণ সংখ্যা'],
        'cache.version' => ['int', 1, true, 'Cache version', 'ক্যাশ সংস্করণ'],
        'security.login_lockout_threshold' => ['int', 10, false, 'Failed logins before alert', 'সতর্কতার আগে ব্যর্থ লগ ইন'],
        // Session-hijack binding (SessionBindingGate). Private: never in
        // the public payload. ip_tolerance strict = any IP change forces
        // re-login; subnet24 tolerates IPv4 /24 (IPv6 /64) movement.
        'security.ua_binding' => ['bool', true, false, 'Bind session to browser (user-agent)', 'সেশন ব্রাউজারে আবদ্ধ রাখুন'],
        'security.device_binding' => ['bool', true, false, 'Bind session to device cookie', 'সেশন ডিভাইস কুকিতে আবদ্ধ রাখুন'],
        'security.ip_change_logout' => ['bool', true, false, 'Force re-login on IP change', 'IP বদলালে আবার লগ ইন বাধ্যতামূলক'],
        'security.ip_tolerance' => ['enum:strict,subnet24', 'strict', false, 'IP change tolerance (strict|subnet24)', 'IP বদলের সহনশীলতা'],
        // Max-device enforcement (root Security page; root exempt).
        'security.max_devices_enabled' => ['bool', false, false, 'Enforce max devices', 'সর্বোচ্চ ডিভাইস সীমা চালু করুন'],
        'security.max_devices' => ['int', 2, false, 'Max devices per account (1-20)', 'অ্যাকাউন্টপ্রতি সর্বোচ্চ ডিভাইস (১-২০)'],
        'ops.scheduler_last_run_at' => ['datetime', null, false, 'Scheduler last run', 'শিডিউলার সর্বশেষ চলা'],
        // Root-only appearance (snowfall overlay). Public so the SPA can
        // render it; generic settings writes reject appearance.* for
        // non-root users (see AdminControl/AdminOps guards).
        'appearance.snowfall_enabled' => ['bool', false, true, 'Snowfall overlay', 'তুষারপাত ওভারলে'],
        'appearance.snowfall_density' => ['enum:light,medium', 'light', true, 'Snowfall density', 'তুষারপাতের ঘনত্ব'],
    ];

    /** @return array<string, mixed> registry defaults merged with stored values */
    public function all(): array
    {
        $stored = $this->stored();
        $out = [];
        foreach (self::REGISTRY as $key => [, $default]) {
            $out[$key] = array_key_exists($key, $stored) ? $stored[$key] : $default;
        }
        // Legacy non-registry rows are never read back (S-18): they may
        // hold secret-shaped values written before the allowlist existed.

        return $out;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $all = $this->all();
        if (array_key_exists($key, $all) && $all[$key] !== null) {
            return $all[$key];
        }

        return $default ?? (self::REGISTRY[$key][1] ?? null);
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);

        return filter_var($value, FILTER_VALIDATE_BOOLEAN);
    }

    public function int(string $key, int $default = 0): int
    {
        return (int) $this->get($key, $default);
    }

    /**
     * Normalize a value for storage: datetime settings are stored as
     * ISO-8601 (with offset) whatever shape the admin UI sent
     * (datetime-local has no timezone; it is read in the app timezone),
     * so the public payload always carries an unambiguous timestamp.
     */
    public function normalize(string $key, mixed $value): mixed
    {
        $type = self::REGISTRY[$key][0] ?? null;
        if ($type === 'datetime' && is_string($value) && trim($value) !== '') {
            try {
                return Carbon::parse($value)->toIso8601String();
            } catch (Throwable) {
                return $value;
            }
        }

        return $value;
    }

    /** Typed write; returns the stored (unwrapped) value. */
    public function set(string $key, mixed $value): mixed
    {
        $value = $this->normalize($key, $value);
        SystemSetting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => ['value' => $value]],
        );
        $this->forget();

        return $value;
    }

    /** @param array<string, mixed> $values */
    public function setMany(array $values): void
    {
        foreach ($values as $key => $value) {
            SystemSetting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => ['value' => $this->normalize($key, $value)]],
            );
        }
        $this->forget();
    }

    public function isKnownKey(string $key): bool
    {
        return array_key_exists($key, self::REGISTRY);
    }

    /**
     * Typed validation for registry values.
     *
     * @param  array<string, mixed>  $values
     * @return array<string, list<string>> errors by key (empty = valid)
     */
    public function validateValues(array $values): array
    {
        $errors = [];
        foreach ($values as $key => $value) {
            if (! $this->isKnownKey($key)) {
                $errors[$key][] = 'Unknown setting key.';
                continue;
            }
            $type = self::REGISTRY[$key][0];
            $encoded = json_encode($value);
            if ($encoded === false || strlen($encoded) > 20000) {
                $errors[$key][] = 'Value is too large.';
                continue;
            }
            $ok = match (true) {
                $type === 'string' => is_string($value) && strlen($value) <= 255,
                $type === 'text' => is_string($value) && strlen($value) <= 5000,
                $type === 'bool' => is_bool($value),
                $type === 'int' => is_int($value) && $value >= 0 && $value <= 100000,
                $type === 'color' => is_string($value) && (bool) preg_match('/^#[0-9a-fA-F]{6}$/', $value),
                $type === 'url' => $value === null || (is_string($value) && strlen($value) <= 2048
                    && (str_starts_with($value, '/') || (bool) preg_match('#^https://#i', $value))),
                $type === 'email' => is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false,
                $type === 'array' => is_array($value) && count($value) <= 100,
                $type === 'datetime' => $value === null || (is_string($value) && strtotime($value) !== false),
                str_starts_with($type, 'enum:') => is_string($value)
                    && in_array($value, explode(',', substr($type, 5)), true),
                default => false,
            };
            if ($key === 'security.max_devices') {
                $ok = is_int($value) && $value >= 1 && $value <= 20;
            }
            if (! $ok) {
                $errors[$key][] = "Value must be a valid {$type}.";
                continue;
            }
            // Link lists render as hrefs on the public site: only
            // https / root-relative / mailto targets may be stored, so
            // a javascript:/data: URL can never reach the SPA.
            if (in_array($key, ['site.social_links', 'site.footer_links'], true) && is_array($value)) {
                foreach ($value as $item) {
                    $url = is_array($item) ? ($item['url'] ?? $item['href'] ?? null) : $item;
                    if ($url !== null && (! is_string($url) || strlen($url) > 2048
                        || ! preg_match('#^(https://|/|mailto:)#i', $url))) {
                        $errors[$key][] = 'Link URLs must start with https://, / or mailto:.';
                        break;
                    }
                }
            }
        }

        return $errors;
    }

    public function forget(): void
    {
        try {
            Cache::forget(self::CACHE_KEY);
            Cache::forget(self::FLAGS_CACHE_KEY);
        } catch (Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function stored(): array
    {
        try {
            if (! Schema::hasTable('system_settings')) {
                return [];
            }

            return Cache::remember(self::CACHE_KEY, 60, function (): array {
                $out = [];
                foreach (SystemSetting::query()->get(['key', 'value']) as $row) {
                    $value = $row->value;
                    if (is_array($value) && array_keys($value) === ['value']) {
                        $value = $value['value'];
                    }
                    $out[$row->key] = $value;
                }

                return $out;
            });
        } catch (Throwable) {
            return [];
        }
    }

    // ---- Feature flags ---------------------------------------------------

    /** @return array<string, bool> key => enabled (all flags) */
    public function flags(): array
    {
        try {
            if (! Schema::hasTable('feature_flags')) {
                return [];
            }

            return Cache::remember(self::FLAGS_CACHE_KEY, 60, fn (): array => FeatureFlag::query()
                ->pluck('is_enabled', 'key')
                ->map(fn ($v) => (bool) $v)
                ->all());
        } catch (Throwable) {
            return [];
        }
    }

    /** Unknown flags default to enabled so a missing row never breaks a flow. */
    public function flagEnabled(string $key, bool $default = true): bool
    {
        $flags = $this->flags();

        return array_key_exists($key, $flags) ? $flags[$key] : $default;
    }

    // ---- Maintenance -----------------------------------------------------

    /**
     * Maintenance state. Auto-expire semantics (chosen): once ends_at
     * passes the gate lifts by itself — `active` goes false even though
     * `enabled` stays true in storage until an admin toggles it off, so
     * a forgotten maintenance window can never lock students out
     * forever. Same for a future starts_at: enabled but not yet active.
     * Consumers must key off `active`, not `enabled`.
     *
     * @return array{enabled: bool, active: bool, message_en: string, message_bn: string, starts_at: ?string, ends_at: ?string, server_time: string, timezone: string}
     */
    public function maintenance(): array
    {
        $enabled = $this->bool('maintenance.enabled');
        $startsAt = $this->get('maintenance.starts_at');
        $endsAt = $this->get('maintenance.ends_at');
        $now = now();
        $active = $enabled
            && ($startsAt === null || $startsAt === '' || $now->greaterThanOrEqualTo($startsAt))
            && ($endsAt === null || $endsAt === '' || $now->lessThan($endsAt));

        $iso = function (mixed $value): ?string {
            if ($value === null || $value === '') {
                return null;
            }
            try {
                return Carbon::parse((string) $value)->toIso8601String();
            } catch (Throwable) {
                return (string) $value;
            }
        };

        return [
            'enabled' => $enabled,
            'active' => $active,
            'message_en' => (string) $this->get('maintenance.message_en'),
            'message_bn' => (string) $this->get('maintenance.message_bn'),
            'starts_at' => $iso($startsAt),
            'ends_at' => $iso($endsAt),
            // For countdown clock-skew correction on the maintenance screen.
            'server_time' => $now->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
        ];
    }

    /** Public branding + landing + maintenance + flags payload for /site. */
    public function publicPayload(): array
    {
        $all = $this->all();
        $pick = function (string $prefix) use ($all): array {
            $out = [];
            foreach (self::REGISTRY as $key => [, , $public]) {
                if ($public && str_starts_with($key, $prefix.'.')) {
                    $out[substr($key, strlen($prefix) + 1)] = $all[$key] ?? null;
                }
            }

            return $out;
        };

        $publicFlags = [];
        try {
            if (Schema::hasTable('feature_flags')) {
                $publicFlags = FeatureFlag::query()->where('is_public', true)
                    ->pluck('is_enabled', 'key')->map(fn ($v) => (bool) $v)->all();
            }
        } catch (Throwable) {
        }

        return [
            'site' => $pick('site'),
            'landing' => $pick('landing'),
            'maintenance' => $this->maintenance(),
            'flags' => $publicFlags,
            'cache_version' => $this->int('cache.version', 1),
            // Root appearance: snowfall toggle/density + active platform
            // fonts (bn/en). The SPA applies fonts via @font-face and
            // --font-bn/--font-en; defaults are Hind Siliguri / Inter.
            'appearance' => [
                'snowfall_enabled' => $this->bool('appearance.snowfall_enabled'),
                'snowfall_density' => (string) $this->get('appearance.snowfall_density', 'light'),
            ],
            'fonts' => \App\Models\PlatformFont::publicPayload(),
        ];
    }

    /**
     * Validation rules for a registry key (for typed admin writes).
     *
     * @return list<mixed>|null null when the key is not in the registry
     */
    public static function rulesFor(string $key): ?array
    {
        $entry = self::REGISTRY[$key] ?? null;
        if ($entry === null) {
            return null;
        }

        if (str_starts_with($entry[0], 'enum:')) {
            return ['required', 'string', Rule::in(explode(',', substr($entry[0], 5)))];
        }

        if ($key === 'security.max_devices') {
            return ['integer', 'min:1', 'max:20'];
        }

        return match ($entry[0]) {
            'bool' => ['boolean'],
            'int' => ['integer', 'min:0', 'max:100000'],
            'color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'url' => ['nullable', 'string', 'max:2048', 'regex:/^(https:\/\/|\/)[^\s]*$/'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'array' => ['nullable', 'array', 'max:100'],
            'datetime' => ['nullable', 'date'],
            'text' => ['nullable', 'string', 'max:5000'],
            default => ['nullable', 'string', 'max:255'],
        };
    }
}
