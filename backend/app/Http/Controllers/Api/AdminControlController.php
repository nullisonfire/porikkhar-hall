<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Http\Middleware\PolicyGate;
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
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

/**
 * Admin control plane: typed site settings/branding/landing, maintenance,
 * feature flags, content blocks, contact inbox, policies.
 * Permissions: manage_settings / manage_maintenance / manage_content /
 * manage_policies (route-gated); every mutation audit-logged.
 */
class AdminControlController extends Controller
{
    use ControlPlaneHelpers;

    public function __construct(
        private readonly SettingsService $settings,
        private readonly EmailService $email,
    ) {}

    // ---- Typed site settings ----------------------------------------------

    /** GET /admin/site-settings — registry with values + labels. */
    public function siteSettingsIndex(): JsonResponse
    {
        $values = $this->settings->all();
        $data = [];
        foreach (SettingsService::REGISTRY as $key => [$type, $default, $public, $labelEn, $labelBn]) {
            $data[] = [
                'key' => $key, 'type' => $type, 'value' => $values[$key] ?? $default,
                'default' => $default, 'is_public' => $public,
                'label_en' => $labelEn, 'label_bn' => $labelBn,
                'group' => explode('.', $key)[0],
            ];
        }

        return response()->json(['data' => $data, 'settings' => $values]);
    }

    /** PUT /admin/site-settings {settings: {key: value}} — typed, allowlisted. */
    public function siteSettingsUpdate(Request $request): JsonResponse
    {
        \App\Support\ConfirmPassword::assert($request);
        $v = $request->validate(['settings' => ['required', 'array', 'min:1', 'max:100']]);
        // Appearance (snowfall) is root-only even though it lives in the
        // registry: manage_settings admins must not flip it from here.
        if (! $request->user()?->isRoot()) {
            foreach (array_keys($v['settings']) as $key) {
                if (str_starts_with((string) $key, 'appearance.')) {
                    throw new ApiException('forbidden', 403,
                        'Only root can change platform appearance.',
                        'শুধু রুট প্ল্যাটফর্মের চেহারা বদলাতে পারে।');
                }
                if (str_starts_with((string) $key, 'security.max_devices')) {
                    throw new ApiException('forbidden', 403,
                        'Only root can change the max-device limit.',
                        'শুধু রুট সর্বোচ্চ ডিভাইস সীমা বদলাতে পারে।');
                }
            }
        }
        $updates = $this->validateSettings($v['settings']);
        $before = array_intersect_key($this->settings->all(), $updates);
        $this->settings->setMany($updates);
        AuditLogger::log($request, 'site_settings.updated', null, null, [
            'keys' => array_keys($updates), 'before' => $before, 'after' => $updates,
        ]);

        return $this->ok('Site settings updated.', 'সাইট সেটিং হালনাগাদ হয়েছে।', [
            'settings' => $this->settings->all(),
            'site' => $this->settings->publicPayload(),
        ]);
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    private function validateSettings(array $input): array
    {
        $updates = [];
        foreach ($input as $key => $value) {
            $rules = SettingsService::rulesFor((string) $key);
            if ($rules === null) {
                throw new ApiException(
                    'unknown_setting_key', 422,
                    "Unknown setting key: {$key}",
                    "অজানা সেটিং কী: {$key}",
                );
            }
            $validated = Validator::make(['value' => $value], ['value' => $rules])->validate();
            $type = SettingsService::REGISTRY[$key][0];
            $updates[$key] = match ($type) {
                'bool' => filter_var($validated['value'], FILTER_VALIDATE_BOOLEAN),
                'int' => (int) $validated['value'],
                default => $validated['value'] ?? null,
            };
        }
        // Second pass: cross-field rules the per-key Laravel rules cannot
        // express (enum membership, safe link-list URLs, size caps).
        $errors = $this->settings->validateValues($updates);
        if ($errors !== []) {
            throw new ApiException(
                'validation_failed', 422,
                'Some settings are invalid: '.implode(' ', array_map(
                    fn (string $k, array $msgs) => $k.': '.implode(' ', $msgs),
                    array_keys($errors), $errors,
                )),
                'কিছু সেটিং সঠিক নয়।',
                ['errors' => $errors],
            );
        }

        return $updates;
    }

    // ---- Maintenance --------------------------------------------------------

    public function maintenanceShow(): JsonResponse
    {
        return response()->json(['maintenance' => $this->settings->maintenance()]);
    }

    /** PUT /admin/maintenance (manage_maintenance). */
    public function maintenanceUpdate(Request $request): JsonResponse
    {
        \App\Support\ConfirmPassword::assert($request);
        $v = $request->validate([
            'enabled' => ['required', 'boolean'],
            'message_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'message_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'starts_at' => ['sometimes', 'nullable', 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date'],
        ]);
        if (! empty($v['starts_at']) && ! empty($v['ends_at'])
            && strtotime($v['ends_at']) <= strtotime($v['starts_at'])) {
            throw new ApiException('validation_failed', 422, 'ends_at must be after starts_at.', 'শেষের সময় শুরুর পরে হতে হবে।');
        }
        $updates = ['maintenance.enabled' => (bool) $v['enabled']];
        foreach (['message_en', 'message_bn', 'starts_at', 'ends_at'] as $field) {
            if (array_key_exists($field, $v)) {
                $updates['maintenance.'.$field] = $v[$field];
            }
        }
        $this->settings->setMany($updates);
        AuditLogger::log($request, 'maintenance.updated', null, null, $updates);

        return $this->ok('Maintenance settings updated.', 'রক্ষণাবেক্ষণ সেটিং হালনাগাদ হয়েছে।', [
            'maintenance' => $this->settings->maintenance(),
        ]);
    }

    // ---- Feature flags ------------------------------------------------------

    public function flagsIndex(Request $request): JsonResponse
    {
        $p = FeatureFlag::query()->orderBy('key')->paginate($this->perPage($request, 100));

        return response()->json([
            'data' => collect($p->items())->map(fn (FeatureFlag $f) => $this->serializeFlag($f))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function flagsStore(Request $request): JsonResponse
    {
        $v = $request->validate($this->flagRules());
        if (FeatureFlag::query()->where('key', $v['key'])->exists()) {
            throw new ApiException('flag_key_taken', 422, 'A flag with this key already exists.', 'এই কী-এর ফ্ল্যাগ ইতিমধ্যে আছে।');
        }
        $flag = FeatureFlag::create($v);
        $this->settings->forget();
        AuditLogger::log($request, 'feature_flag.created', FeatureFlag::class, $flag->id, ['key' => $flag->key]);

        return $this->ok('Feature flag created.', 'ফিচার ফ্ল্যাগ তৈরি হয়েছে।', ['flag' => $this->serializeFlag($flag)], 201);
    }

    public function flagsUpdate(Request $request, int $id): JsonResponse
    {
        $flag = FeatureFlag::query()->find($id) ?? $this->notFound('Feature flag not found.', 'ফিচার ফ্ল্যাগ পাওয়া যায়নি।');
        $v = $request->validate($this->flagRules(true));
        unset($v['key']); // keys are immutable identifiers
        $before = $this->serializeFlag($flag);
        $flag->forceFill($v)->save();
        $this->settings->forget();
        AuditLogger::log($request, 'feature_flag.updated', FeatureFlag::class, $flag->id, [
            'key' => $flag->key, 'before' => $before, 'after' => $this->serializeFlag($flag->refresh()),
        ]);

        return $this->ok('Feature flag updated.', 'ফিচার ফ্ল্যাগ হালনাগাদ হয়েছে।', ['flag' => $this->serializeFlag($flag)]);
    }

    public function flagsDestroy(Request $request, int $id): JsonResponse
    {
        $flag = FeatureFlag::query()->find($id) ?? $this->notFound('Feature flag not found.', 'ফিচার ফ্ল্যাগ পাওয়া যায়নি।');
        $key = $flag->key;
        $flag->delete();
        $this->settings->forget();
        AuditLogger::log($request, 'feature_flag.deleted', FeatureFlag::class, $id, ['key' => $key]);

        return $this->ok('Feature flag deleted.', 'ফিচার ফ্ল্যাগ মুছে ফেলা হয়েছে।', ['deleted' => true]);
    }

    private function flagRules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'key' => [$req, 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            'name_en' => [$req, 'string', 'max:120'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:120'],
            'description' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'is_enabled' => ['sometimes', 'boolean'],
            'is_public' => ['sometimes', 'boolean'],
        ];
    }

    private function serializeFlag(FeatureFlag $f): array
    {
        return [
            'id' => (int) $f->id, 'key' => $f->key, 'name_en' => $f->name_en,
            'name_bn' => $f->name_bn, 'description' => $f->description,
            'is_enabled' => (bool) $f->is_enabled, 'is_public' => (bool) $f->is_public,
            'updated_at' => $f->updated_at?->toIso8601String(),
        ];
    }

    // ---- Content blocks (manage_content) ------------------------------------

    public function contentIndex(Request $request): JsonResponse
    {
        $request->validate(['section' => ['nullable', 'string', 'max:64'], 'q' => ['nullable', 'string', 'max:120']]);
        $query = ContentBlock::query()
            ->when($request->filled('section'), fn ($q) => $q->where('section', $request->query('section')))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw("key LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("title_en LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])));
        $p = $this->applySort($query, $request, ['sort_order', 'created_at', 'key'], 'sort_order')
            ->paginate($this->perPage($request, 100));

        return response()->json([
            'data' => collect($p->items())->map(fn (ContentBlock $b) => app(SiteController::class)->serializeBlock($b))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function contentStore(Request $request): JsonResponse
    {
        $v = $request->validate($this->contentRules());
        if (ContentBlock::query()->where('key', $v['key'])->exists()) {
            throw new ApiException('content_key_taken', 422, 'A content block with this key already exists.', 'এই কী-এর কনটেন্ট ব্লক ইতিমধ্যে আছে।');
        }
        $block = ContentBlock::create($v);
        AuditLogger::log($request, 'content_block.created', ContentBlock::class, $block->id, ['key' => $block->key]);

        return $this->ok('Content block created.', 'কনটেন্ট ব্লক তৈরি হয়েছে।', [
            'content_block' => app(SiteController::class)->serializeBlock($block),
        ], 201);
    }

    public function contentUpdate(Request $request, int $id): JsonResponse
    {
        $block = ContentBlock::query()->find($id) ?? $this->notFound('Content block not found.', 'কনটেন্ট ব্লক পাওয়া যায়নি।');
        $v = $request->validate($this->contentRules(true));
        if (isset($v['key']) && ContentBlock::query()->where('key', $v['key'])->where('id', '!=', $id)->exists()) {
            throw new ApiException('content_key_taken', 422, 'A content block with this key already exists.', 'এই কী-এর কনটেন্ট ব্লক ইতিমধ্যে আছে।');
        }
        $block->forceFill($v)->save();
        AuditLogger::log($request, 'content_block.updated', ContentBlock::class, $block->id, ['fields' => array_keys($v)]);

        return $this->ok('Content block updated.', 'কনটেন্ট ব্লক হালনাগাদ হয়েছে।', [
            'content_block' => app(SiteController::class)->serializeBlock($block->refresh()),
        ]);
    }

    public function contentDestroy(Request $request, int $id): JsonResponse
    {
        $block = ContentBlock::query()->find($id) ?? $this->notFound('Content block not found.', 'কনটেন্ট ব্লক পাওয়া যায়নি।');
        $block->delete();
        AuditLogger::log($request, 'content_block.deleted', ContentBlock::class, $id, ['key' => $block->key]);

        return $this->ok('Content block deleted.', 'কনটেন্ট ব্লক মুছে ফেলা হয়েছে।', ['deleted' => true]);
    }

    private function contentRules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'key' => [$req, 'string', 'max:120', 'regex:/^[a-z0-9_.-]+$/'],
            'section' => ['sometimes', 'string', 'max:64'],
            'title_en' => ['sometimes', 'nullable', 'string', 'max:255'],
            'title_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body_en' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'body_bn' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
            'meta' => ['sometimes', 'nullable', 'array', 'max:50'],
        ];
    }

    // ---- Contact inbox (manage_content) --------------------------------------

    public function contactIndex(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['new', 'read', 'replied', 'closed', 'spam'])],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $query = ContactMessage::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw("name LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("email LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("subject LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])));
        $query = $this->applyDateRange($query, $request);
        $p = $this->applySort($query, $request, ['created_at', 'status'])->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (ContactMessage $m) => $this->serializeContact($m))->all(),
            'meta' => $this->meta($p),
            'counts' => [
                'new' => ContactMessage::query()->where('status', 'new')->count(),
                'total' => ContactMessage::query()->count(),
            ],
        ]);
    }

    public function contactShow(Request $request, int $id): JsonResponse
    {
        $message = ContactMessage::query()->find($id) ?? $this->notFound('Message not found.', 'বার্তা পাওয়া যায়নি।');
        if ($message->status === 'new') {
            $message->forceFill(['status' => 'read'])->save();
        }

        return response()->json(['contact_message' => $this->serializeContact($message->refresh())]);
    }

    public function contactUpdate(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['status' => ['required', Rule::in(['new', 'read', 'replied', 'closed', 'spam'])]]);
        $message = ContactMessage::query()->find($id) ?? $this->notFound('Message not found.', 'বার্তা পাওয়া যায়নি।');
        $message->forceFill(['status' => $v['status']])->save();
        AuditLogger::log($request, 'contact_message.'.$v['status'], ContactMessage::class, $message->id, []);

        return $this->ok('Message updated.', 'বার্তা হালনাগাদ হয়েছে।', ['contact_message' => $this->serializeContact($message->refresh())]);
    }

    /** POST /admin/contact-messages/{id}/reply — emails the sender via template. */
    public function contactReply(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['body' => ['required', 'string', 'min:2', 'max:5000']]);
        $message = ContactMessage::query()->find($id) ?? $this->notFound('Message not found.', 'বার্তা পাওয়া যায়নি।');
        $log = $this->email->queueTemplate('contact_reply', $message->email, [
            'name' => $message->name, 'subject' => $message->subject, 'body' => $v['body'],
        ], 'bn', (int) $request->user()->id, $message->user_id !== null ? (int) $message->user_id : null);
        $message->forceFill([
            'status' => 'replied', 'reply_body' => $v['body'],
            'replied_by' => $request->user()->id, 'replied_at' => now(),
        ])->save();
        AuditLogger::log($request, 'contact_message.replied', ContactMessage::class, $message->id, ['email_log_id' => $log?->id]);

        return $this->ok('Reply sent.', 'উত্তর পাঠানো হয়েছে।', [
            'contact_message' => $this->serializeContact($message->refresh()),
            'email_log_id' => $log?->id,
            'email_status' => $log?->status,
        ]);
    }

    private function serializeContact(ContactMessage $m): array
    {
        return [
            'id' => (int) $m->id, 'user_id' => $m->user_id !== null ? (int) $m->user_id : null,
            'name' => $m->name, 'email' => $m->email, 'subject' => $m->subject,
            'body' => $m->body, 'status' => $m->status,
            'reply_body' => $m->reply_body,
            'replied_by' => $m->replied_by !== null ? (int) $m->replied_by : null,
            'replied_at' => $m->replied_at?->toIso8601String(),
            'ip_address' => $m->ip_address,
            'created_at' => $m->created_at?->toIso8601String(),
        ];
    }

    // ---- Policies admin (manage_policies) -------------------------------------

    public function policiesIndex(Request $request): JsonResponse
    {
        $request->validate([
            'kind' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', Rule::in(['draft', 'published', 'archived'])],
        ]);
        $p = Policy::query()
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->query('kind')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderBy('kind')->orderByDesc('version')
            ->paginate($this->perPage($request, 100));

        return response()->json([
            'data' => collect($p->items())->map(fn (Policy $x) => app(SiteController::class)->serializePolicy($x, true))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function policiesStore(Request $request): JsonResponse
    {
        $v = $request->validate($this->policyRules());
        $version = (int) (Policy::query()->where('kind', $v['kind'])->max('version') ?? 0) + 1;
        $policy = Policy::create(array_merge($v, [
            'version' => $version,
            'status' => $v['status'] ?? 'draft',
            'published_at' => ($v['status'] ?? 'draft') === 'published' ? now() : null,
            'created_by' => $request->user()->id,
        ]));
        if ($policy->status === 'published') {
            $this->archiveOlderPublished($policy);
        }
        PolicyGate::forgetCache();
        AuditLogger::log($request, 'policy.created', Policy::class, $policy->id, [
            'kind' => $policy->kind, 'version' => $policy->version, 'status' => $policy->status,
        ]);

        return $this->ok('Policy created.', 'নীতিমালা তৈরি হয়েছে।', [
            'policy' => app(SiteController::class)->serializePolicy($policy, true),
        ], 201);
    }

    public function policiesUpdate(Request $request, int $id): JsonResponse
    {
        $policy = Policy::query()->find($id) ?? $this->notFound('Policy not found.', 'নীতিমালা পাওয়া যায়নি।');
        if ($policy->status === 'published' && PolicyAcceptance::query()->where('policy_id', $id)->exists()) {
            throw new ApiException(
                'policy_locked', 422,
                'A published policy with acceptances cannot be edited; create a new version.',
                'সম্মতি পাওয়া প্রকাশিত নীতিমালা বদলানো যাবে না; নতুন সংস্করণ তৈরি করুন।',
            );
        }
        $v = $request->validate($this->policyRules(true));
        unset($v['kind']);
        $policy->forceFill($v)->save();
        if (($v['status'] ?? null) === 'published') {
            $policy->forceFill(['published_at' => $policy->published_at ?? now()])->save();
            $this->archiveOlderPublished($policy);
        }
        PolicyGate::forgetCache();
        AuditLogger::log($request, 'policy.updated', Policy::class, $policy->id, ['fields' => array_keys($v)]);

        return $this->ok('Policy updated.', 'নীতিমালা হালনাগাদ হয়েছে।', [
            'policy' => app(SiteController::class)->serializePolicy($policy->refresh(), true),
        ]);
    }

    public function policiesPublish(Request $request, int $id): JsonResponse
    {
        $v = $request->validate(['requires_acceptance' => ['sometimes', 'boolean']]);
        $policy = Policy::query()->find($id) ?? $this->notFound('Policy not found.', 'নীতিমালা পাওয়া যায়নি।');
        $policy->forceFill([
            'status' => 'published',
            'published_at' => now(),
            'requires_acceptance' => $v['requires_acceptance'] ?? $policy->requires_acceptance,
        ])->save();
        $this->archiveOlderPublished($policy);
        PolicyGate::forgetCache();
        AuditLogger::log($request, 'policy.published', Policy::class, $policy->id, [
            'kind' => $policy->kind, 'version' => $policy->version,
            'requires_acceptance' => (bool) $policy->requires_acceptance,
        ]);

        return $this->ok('Policy published.', 'নীতিমালা প্রকাশিত হয়েছে।', [
            'policy' => app(SiteController::class)->serializePolicy($policy->refresh(), true),
        ]);
    }

    public function policiesDestroy(Request $request, int $id): JsonResponse
    {
        $policy = Policy::query()->find($id) ?? $this->notFound('Policy not found.', 'নীতিমালা পাওয়া যায়নি।');
        if ($policy->status === 'published') {
            throw new ApiException('policy_published', 422, 'Archive or supersede a published policy instead of deleting it.', 'প্রকাশিত নীতিমালা মুছবেন না; আর্কাইভ করুন।');
        }
        $policy->delete();
        PolicyGate::forgetCache();
        AuditLogger::log($request, 'policy.deleted', Policy::class, $id, ['kind' => $policy->kind]);

        return $this->ok('Policy deleted.', 'নীতিমালা মুছে ফেলা হয়েছে।', ['deleted' => true]);
    }

    /** GET /admin/policies/{id}/acceptances */
    public function policyAcceptances(Request $request): JsonResponse
    {
        $request->validate(['policy_id' => ['nullable', 'integer', 'min:1'], 'kind' => ['nullable', 'string', 'max:32']]);
        $policy = null;
        if ($request->filled('policy_id')) {
            $policy = Policy::query()->find((int) $request->query('policy_id'))
                ?? $this->notFound('Policy not found.', 'নীতিমালা পাওয়া যায়নি।');
        }
        $p = PolicyAcceptance::query()
            ->when($policy !== null, fn ($q) => $q->where('policy_id', $policy->id))
            ->when($request->filled('kind'), fn ($q) => $q->where('kind', $request->query('kind')))
            ->with('user:id,name,email')
            ->orderByDesc('accepted_at')->paginate($this->perPage($request));

        return response()->json([
            'policy_id' => $policy !== null ? (int) $policy->id : null,
            'data' => collect($p->items())->map(fn (PolicyAcceptance $a) => [
                'id' => (int) $a->id, 'user_id' => (int) $a->user_id,
                'user' => $a->user ? ['id' => (int) $a->user->id, 'name' => $a->user->name, 'email' => $a->user->email] : null,
                'kind' => $a->kind, 'version' => (int) $a->version,
                'ip_address' => $a->ip_address,
                'accepted_at' => $a->accepted_at?->toIso8601String(),
            ])->all(),
            'meta' => $this->meta($p),
        ]);
    }

    private function archiveOlderPublished(Policy $policy): void
    {
        Policy::query()->where('kind', $policy->kind)->where('id', '!=', $policy->id)
            ->where('status', 'published')->update(['status' => 'archived']);
    }

    private function policyRules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'kind' => [$req, 'string', 'max:64', 'regex:/^[a-z][a-z0-9_-]*$/'],
            'title_en' => [$req, 'string', 'max:255'],
            'title_bn' => [$req, 'string', 'max:255'],
            'body_en' => [$req, 'string', 'max:100000'],
            'body_bn' => [$req, 'string', 'max:100000'],
            'status' => ['sometimes', Rule::in(['draft', 'published', 'archived'])],
            'requires_acceptance' => ['sometimes', 'boolean'],
        ];
    }
}
