<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Models\ContactMessage;
use App\Models\ContentBlock;
use App\Models\FeatureFlag;
use App\Models\Policy;
use App\Models\PolicyAcceptance;
use App\Services\EmailService;
use App\Services\SettingsService;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Throwable;

/**
 * Public control-plane surface: site config (branding/landing/flags/
 * maintenance), policies + acceptance, contact form, content blocks,
 * SEO sitemap/robots, client-error sink.
 */
class SiteController extends Controller
{
    use ControlPlaneHelpers;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly EmailService $email,
    ) {}

    /** GET /site and GET /public/settings — everything the SPA shell needs. */
    public function site(): JsonResponse
    {
        $payload = $this->settings->publicPayload();
        // Turnstile: the SITE key is public by design (it ships in the
        // widget); the secret never leaves the server. `turnstile_required`
        // mirrors the auth/contact gate (secret set => token required) so
        // the SPA can disable submit until the widget yields a token, and
        // surface a clear error if the secret is set without a site key.
        $siteKey = trim((string) (config('services.turnstile.site_key') ?: ''));
        $payload['turnstile_site_key'] = $siteKey !== '' ? $siteKey : null;
        $payload['turnstile_required'] = trim((string) (config('services.turnstile.secret') ?: '')) !== '';
        $payload['content_blocks'] = ContentBlock::query()
            ->where('is_active', true)->orderBy('sort_order')->orderBy('id')->limit(100)->get()
            ->map(fn (ContentBlock $b) => $this->serializeBlock($b))->all();
        $payload['policies'] = Policy::query()->where('status', 'published')
            ->orderByDesc('version')->get(['kind', 'version', 'title_en', 'title_bn', 'requires_acceptance'])
            ->unique('kind')->values()
            ->map(fn (Policy $p) => [
                'kind' => $p->kind, 'version' => (int) $p->version,
                'title_en' => $p->title_en, 'title_bn' => $p->title_bn,
                'requires_acceptance' => (bool) $p->requires_acceptance,
            ])->all();

        $payload['server_time'] = now()->toIso8601String();
        $payload['timezone'] = (string) config('app.timezone', 'UTC');

        // Short cache: maintenance/branding toggles must reach clients
        // quickly (a 60s public cache delayed maintenance on/off).
        return response()->json($payload)
            ->header('Cache-Control', 'public, max-age=15, stale-while-revalidate=30');
    }

    /** GET /feature-flags — public flags only. */
    public function featureFlags(): JsonResponse
    {
        $flags = FeatureFlag::query()->where('is_public', true)->orderBy('key')->get()
            ->map(fn (FeatureFlag $f) => [
                'key' => $f->key, 'name_en' => $f->name_en, 'name_bn' => $f->name_bn,
                'is_enabled' => (bool) $f->is_enabled,
            ])->all();

        return response()->json([
            'data' => $flags,
            'flags' => collect($flags)->mapWithKeys(fn ($f) => [$f['key'] => $f['is_enabled']])->all(),
        ])->header('Cache-Control', 'public, max-age=60');
    }

    /** GET /content-blocks?section= — active landing/footer blocks. */
    public function contentBlocks(Request $request): JsonResponse
    {
        $request->validate(['section' => ['nullable', 'string', 'max:64']]);
        $rows = ContentBlock::query()->where('is_active', true)
            ->when($request->filled('section'), fn ($q) => $q->where('section', $request->query('section')))
            ->orderBy('sort_order')->orderBy('id')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn (ContentBlock $b) => $this->serializeBlock($b))->all()])
            ->header('Cache-Control', 'public, max-age=300');
    }

    public function serializeBlock(ContentBlock $b): array
    {
        return [
            'id' => (int) $b->id, 'key' => $b->key, 'section' => $b->section,
            'title_en' => $b->title_en, 'title_bn' => $b->title_bn,
            'body_en' => $b->body_en, 'body_bn' => $b->body_bn,
            'sort_order' => (int) $b->sort_order, 'is_active' => (bool) $b->is_active,
            'meta' => $b->meta,
        ];
    }

    // ---- Policies --------------------------------------------------------

    /**
     * GET /policies — latest published version per kind (terms/privacy/
     * refund/…), full bn/en content, and — when signed in — whether the
     * current user accepted that exact version. Per-user payloads are
     * never publicly cacheable.
     */
    public function policiesIndex(Request $request): JsonResponse
    {
        $rows = Policy::query()->where('status', 'published')->orderByDesc('version')->get()
            ->unique('kind')->values();
        $accepted = $this->acceptancesFor($request, $rows->pluck('id')->all());

        $response = response()->json(['data' => $rows->map(
            fn (Policy $p) => $this->serializePolicy($p, true, $accepted[$p->id] ?? null, $request->user() !== null)
        )->all()]);

        return $request->user() !== null
            ? $response->header('Cache-Control', 'private, no-store')
            : $response->header('Cache-Control', 'public, max-age=300');
    }

    /** GET /policies/{kind} — latest published full text + accepted flag. */
    public function policyShow(Request $request, string $kind): JsonResponse
    {
        $policy = Policy::query()->where('kind', $kind)->where('status', 'published')
            ->orderByDesc('version')->first()
            ?? $this->notFound('Policy not found.', 'নীতিমালা পাওয়া যায়নি।');
        $accepted = $this->acceptancesFor($request, [$policy->id]);

        $response = response()->json(['policy' => $this->serializePolicy(
            $policy, true, $accepted[$policy->id] ?? null, $request->user() !== null
        )]);

        return $request->user() !== null
            ? $response->header('Cache-Control', 'private, no-store')
            : $response->header('Cache-Control', 'public, max-age=300');
    }

    /**
     * @param  list<int>  $policyIds
     * @return array<int, PolicyAcceptance> keyed by policy_id
     */
    private function acceptancesFor(Request $request, array $policyIds): array
    {
        if ($request->user() === null || $policyIds === []) {
            return [];
        }
        try {
            return PolicyAcceptance::query()
                ->where('user_id', $request->user()->id)
                ->whereIn('policy_id', $policyIds)
                ->get()->keyBy('policy_id')->all();
        } catch (Throwable) {
            return [];
        }
    }

    public function serializePolicy(Policy $p, bool $full, ?PolicyAcceptance $acceptance = null, bool $withAcceptance = false): array
    {
        $data = [
            'id' => (int) $p->id, 'kind' => $p->kind, 'version' => (int) $p->version,
            'title_en' => $p->title_en, 'title_bn' => $p->title_bn,
            'status' => $p->status, 'requires_acceptance' => (bool) $p->requires_acceptance,
            'published_at' => $p->published_at?->toIso8601String(),
            'created_at' => $p->created_at?->toIso8601String(),
            'updated_at' => $p->updated_at?->toIso8601String(),
        ];
        if ($full) {
            $data['body_en'] = $p->body_en;
            $data['body_bn'] = $p->body_bn;
        }
        if ($withAcceptance) {
            // Accepted = this exact policy row (kind + version); a version
            // bump publishes a new row, so accepted flips back to false
            // and PolicyGate requires re-acceptance.
            $data['accepted'] = $acceptance !== null;
            $data['accepted_at'] = $acceptance?->accepted_at?->toIso8601String();
            $data['accepted_version'] = $acceptance !== null ? (int) $acceptance->version : null;
        }

        return $data;
    }

    /** GET /policies/status (auth) — acceptance state per published kind. */
    public function policyStatus(Request $request): JsonResponse
    {
        return response()->json(['data' => self::acceptanceStatus((int) $request->user()->id)]);
    }

    /** @return list<array<string, mixed>> */
    public static function acceptanceStatus(int $userId): array
    {
        try {
            $published = Policy::query()->where('status', 'published')
                ->orderByDesc('version')->get()->unique('kind')->values();
            $accepted = PolicyAcceptance::query()->where('user_id', $userId)
                ->get()->keyBy('policy_id');

            return $published->map(function (Policy $p) use ($accepted): array {
                $row = $accepted->get($p->id);

                return [
                    'kind' => $p->kind, 'policy_id' => (int) $p->id,
                    'version' => (int) $p->version,
                    'title_en' => $p->title_en, 'title_bn' => $p->title_bn,
                    'requires_acceptance' => (bool) $p->requires_acceptance,
                    'accepted' => $row !== null,
                    'accepted_version' => $row !== null ? (int) $row->version : null,
                    'accepted_at' => $row?->accepted_at?->toIso8601String(),
                    'pending' => (bool) $p->requires_acceptance && $row === null,
                ];
            })->all();
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * POST /policies/accept (auth).
     *
     * Shapes: {all: true} or {} — accept every currently published
     * policy (terms + privacy + refund + any other kind) at its current
     * version in one call; {kinds: ['terms', …]} — those kinds;
     * legacy {kind} / {policy_id} — a single policy. Acceptance is
     * recorded per user + policy row (kind + version), so publishing a
     * new version requires fresh acceptance (PolicyGate enforces it
     * for requires_acceptance policies).
     */
    public function policyAccept(Request $request): JsonResponse
    {
        $v = $request->validate([
            'all' => ['sometimes', 'boolean'],
            'kinds' => ['sometimes', 'array', 'max:20'],
            'kinds.*' => ['string', 'max:64'],
            'kind' => ['nullable', 'string', 'max:64'],
            'policy_id' => ['nullable', 'integer', 'min:1'],
        ]);

        if (! empty($v['policy_id'])) {
            $policies = Policy::query()->where('status', 'published')
                ->whereKey((int) $v['policy_id'])->get();
        } else {
            $kinds = $v['kinds'] ?? (! empty($v['kind']) ? [$v['kind']] : null);
            $policies = Policy::query()->where('status', 'published')
                ->when($kinds !== null, fn ($q) => $q->whereIn('kind', $kinds))
                ->orderByDesc('version')->get()->unique('kind')->values();
            if ($kinds !== null && $policies->count() !== count(array_unique($kinds))) {
                $this->notFound('Policy not found.', 'নীতিমালা পাওয়া যায়নি।');
            }
        }
        if ($policies->isEmpty()) {
            $this->notFound('Policy not found.', 'নীতিমালা পাওয়া যায়নি।');
        }

        $acceptances = DB::transaction(function () use ($request, $policies): array {
            $out = [];
            foreach ($policies as $policy) {
                $acceptance = PolicyAcceptance::query()->updateOrCreate(
                    ['user_id' => $request->user()->id, 'policy_id' => $policy->id],
                    [
                        'kind' => $policy->kind, 'version' => $policy->version,
                        'ip_address' => $request->ip(), 'accepted_at' => now(),
                    ],
                );
                AuditLogger::log($request, 'policy.accepted', Policy::class, $policy->id, ['kind' => $policy->kind, 'version' => $policy->version]);
                $out[] = [
                    'kind' => $acceptance->kind, 'version' => (int) $acceptance->version,
                    'policy_id' => (int) $policy->id,
                    'accepted_at' => $acceptance->accepted_at?->toIso8601String(),
                ];
            }

            return $out;
        });

        return $this->ok('Policy accepted.', 'নীতিমালায় সম্মতি দেওয়া হয়েছে।', [
            // Legacy single-acceptance shape kept for existing clients.
            'acceptance' => $acceptances[0],
            'acceptances' => $acceptances,
            'data' => self::acceptanceStatus((int) $request->user()->id),
        ]);
    }

    // ---- Contact ---------------------------------------------------------

    /** POST /contact — persisted + support notified; throttled in routes. */
    public function contactStore(Request $request): JsonResponse
    {
        $v = $request->validate([
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:190'],
            'subject' => ['required', 'string', 'min:3', 'max:255'],
            'body' => ['required', 'string', 'min:10', 'max:5000'],
            'cf-turnstile-response' => ['sometimes', 'nullable', 'string', 'max:4096'],
        ]);
        $this->verifyTurnstile($request);

        $message = ContactMessage::create([
            'user_id' => $request->user()?->id,
            'name' => trim($v['name']),
            'email' => Str::lower(trim($v['email'])),
            'subject' => trim($v['subject']),
            'body' => trim($v['body']),
            'status' => 'new',
            'ip_address' => $request->ip(),
        ]);

        $supportEmail = (string) $this->settings->get('site.support_email');
        if ($supportEmail !== '') {
            $this->email->queueRaw(
                $supportEmail,
                '[Contact] '.$message->subject,
                "From: {$message->name} <{$message->email}>\n\n{$message->body}",
                'contact_notification',
            );
        }

        return $this->ok(
            'Thanks — your message has been received.',
            'ধন্যবাদ — আপনার বার্তা পৌঁছেছে।',
            ['contact_message' => ['id' => (int) $message->id, 'status' => $message->status]],
            201,
        );
    }

    private function verifyTurnstile(Request $request): void
    {
        $secret = (string) (config('services.turnstile.secret') ?: '');
        if ($secret === '') {
            return;
        }
        $token = (string) $request->input('cf-turnstile-response', '');
        $ok = false;
        if ($token !== '') {
            try {
                $response = Http::asForm()->timeout(10)->post(
                    'https://challenges.cloudflare.com/turnstile/v0/siteverify',
                    ['secret' => $secret, 'response' => $token, 'remoteip' => $request->ip()],
                );
                $ok = $response->successful() && $response->json('success') === true;
            } catch (Throwable) {
                $ok = false;
            }
        }
        if (! $ok) {
            throw new ApiException('captcha_failed', 422, 'Verification failed. Please try again.', 'যাচাই ব্যর্থ হয়েছে। আবার চেষ্টা করুন।');
        }
    }

    // ---- Client errors + SEO ----------------------------------------------

    /** POST /client-errors — frontend error sink (throttled, size-capped). */
    public function clientErrorStore(Request $request): JsonResponse
    {
        $v = $request->validate([
            'message' => ['required', 'string', 'max:500'],
            'stack' => ['nullable', 'string', 'max:5000'],
            'url' => ['nullable', 'string', 'max:2048'],
            'meta' => ['nullable', 'array', 'max:20'],
        ]);
        DB::table('client_errors')->insert([
            'user_id' => $request->user()?->id,
            'message' => $v['message'],
            'stack' => $v['stack'] ?? null,
            'url' => $v['url'] ?? null,
            'user_agent' => substr((string) $request->userAgent(), 0, 512) ?: null,
            'meta' => isset($v['meta']) ? json_encode($v['meta']) : null,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $this->ok('Recorded.', 'রেকর্ড করা হয়েছে।', [], 201);
    }

    /** GET /sitemap.xml — settings/frontend driven, catalog tracks+levels. */
    public function sitemap(): Response
    {
        $base = rtrim((string) (config('services.frontend.url') ?: config('app.url')), '/');
        $urls = [$base.'/', $base.'/catalog', $base.'/plans', $base.'/contact', $base.'/terms', $base.'/privacy'];
        try {
            foreach (DB::table('tracks')->where('is_active', true)->pluck('slug') as $slug) {
                $urls[] = $base.'/classes/'.$slug;
            }
            foreach (DB::table('levels')->where('is_active', true)->pluck('slug') as $slug) {
                $urls[] = $base.'/classes/'.$slug;
            }
        } catch (Throwable) {
        }
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">'."\n";
        foreach (array_unique($urls) as $url) {
            $xml .= '  <url><loc>'.htmlspecialchars($url, ENT_XML1).'</loc></url>'."\n";
        }
        $xml .= '</urlset>'."\n";

        return response($xml, 200, ['Content-Type' => 'application/xml; charset=UTF-8']);
    }

    public function robots(): Response
    {
        $base = rtrim((string) (config('services.frontend.url') ?: config('app.url')), '/');
        $body = "User-agent: *\nAllow: /\nDisallow: /admin\nDisallow: /root\nDisallow: /api/\nSitemap: {$base}/sitemap.xml\n";

        return response($body, 200, ['Content-Type' => 'text/plain; charset=UTF-8']);
    }
}
