<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Api\Concerns\ControlPlaneHelpers;
use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\Subscription;
use App\Models\User;
use App\Services\EmailService;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Email center (manage_email): templates, logs, test/individual/broadcast send. */
class EmailCenterController extends Controller
{
    use ControlPlaneHelpers;

    public function __construct(private readonly EmailService $email) {}

    public function templatesIndex(Request $request): JsonResponse
    {
        $p = EmailTemplate::query()->orderBy('key')->paginate($this->perPage($request, 100));

        return response()->json([
            'data' => collect($p->items())->map(fn (EmailTemplate $t) => $this->serializeTemplate($t))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function templatesStore(Request $request): JsonResponse
    {
        $v = $request->validate($this->templateRules());
        if (EmailTemplate::query()->where('key', $v['key'])->exists()) {
            throw new ApiException('template_key_taken', 422, 'A template with this key already exists.', 'এই কী-এর টেমপ্লেট ইতিমধ্যে আছে।');
        }
        $template = EmailTemplate::create($v);
        AuditLogger::log($request, 'email_template.created', EmailTemplate::class, $template->id, ['key' => $template->key]);

        return $this->ok('Email template created.', 'ইমেইল টেমপ্লেট তৈরি হয়েছে।', ['template' => $this->serializeTemplate($template)], 201);
    }

    public function templatesShow(int $id): JsonResponse
    {
        $template = EmailTemplate::query()->find($id) ?? $this->notFound('Template not found.', 'টেমপ্লেট পাওয়া যায়নি।');

        return response()->json(['template' => $this->serializeTemplate($template)]);
    }

    public function templatesUpdate(Request $request, int $id): JsonResponse
    {
        $template = EmailTemplate::query()->find($id) ?? $this->notFound('Template not found.', 'টেমপ্লেট পাওয়া যায়নি।');
        $v = $request->validate($this->templateRules(true));
        unset($v['key']);
        $template->forceFill($v)->save();
        AuditLogger::log($request, 'email_template.updated', EmailTemplate::class, $template->id, ['key' => $template->key, 'fields' => array_keys($v)]);

        return $this->ok('Email template updated.', 'ইমেইল টেমপ্লেট হালনাগাদ হয়েছে।', ['template' => $this->serializeTemplate($template->refresh())]);
    }

    public function templatesDestroy(Request $request, int $id): JsonResponse
    {
        $template = EmailTemplate::query()->find($id) ?? $this->notFound('Template not found.', 'টেমপ্লেট পাওয়া যায়নি।');
        $template->delete();
        AuditLogger::log($request, 'email_template.deleted', EmailTemplate::class, $id, ['key' => $template->key]);

        return $this->ok('Email template deleted.', 'ইমেইল টেমপ্লেট মুছে ফেলা হয়েছে।', ['deleted' => true]);
    }

    private function templateRules(bool $partial = false): array
    {
        $req = $partial ? 'sometimes' : 'required';

        return [
            'key' => [$req, 'string', 'max:64', 'regex:/^[a-z][a-z0-9_]*$/'],
            'name_en' => [$req, 'string', 'max:120'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:120'],
            'subject_en' => [$req, 'string', 'max:255'],
            'subject_bn' => ['sometimes', 'nullable', 'string', 'max:255'],
            'body_en' => [$req, 'string', 'max:50000'],
            'body_bn' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    private function serializeTemplate(EmailTemplate $t): array
    {
        return [
            'id' => (int) $t->id, 'key' => $t->key, 'name_en' => $t->name_en, 'name_bn' => $t->name_bn,
            'subject_en' => $t->subject_en, 'subject_bn' => $t->subject_bn,
            'body_en' => $t->body_en, 'body_bn' => $t->body_bn,
            'is_active' => (bool) $t->is_active,
            'updated_at' => $t->updated_at?->toIso8601String(),
        ];
    }

    public function logsIndex(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['queued', 'sent', 'failed'])],
            'template_key' => ['nullable', 'string', 'max:64'],
            'q' => ['nullable', 'string', 'max:120'],
        ]);
        $query = EmailLog::query()
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->when($request->filled('template_key'), fn ($q) => $q->where('template_key', $request->query('template_key')))
            ->when($request->filled('q'), fn ($q) => $q->where(fn ($w) => $w
                ->whereRaw("to_email LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])
                ->orWhereRaw("subject LIKE ? ESCAPE '!'", [$this->likeTerm($request->query('q'))])));
        $query = $this->applyDateRange($query, $request);
        $p = $this->applySort($query, $request, ['created_at', 'sent_at', 'status'])->paginate($this->perPage($request));

        return response()->json([
            'data' => collect($p->items())->map(fn (EmailLog $l) => $this->serializeLog($l, false))->all(),
            'meta' => $this->meta($p),
        ]);
    }

    public function logsShow(int $id): JsonResponse
    {
        $log = EmailLog::query()->find($id) ?? $this->notFound('Email log not found.', 'ইমেইল লগ পাওয়া যায়নি।');

        return response()->json(['email_log' => $this->serializeLog($log, true)]);
    }

    private function serializeLog(EmailLog $l, bool $full): array
    {
        $data = [
            'id' => (int) $l->id, 'template_key' => $l->template_key,
            'to_email' => $l->to_email,
            'to_user_id' => $l->to_user_id !== null ? (int) $l->to_user_id : null,
            'subject' => $l->subject, 'status' => $l->status, 'error' => $l->error,
            'sent_by' => $l->sent_by !== null ? (int) $l->sent_by : null,
            'sent_at' => $l->sent_at?->toIso8601String(),
            'created_at' => $l->created_at?->toIso8601String(),
        ];
        if ($full) {
            $data['body'] = $l->body;
        }

        return $data;
    }

    /** GET /admin/email/verify-config — mailer state without secrets. */
    public function verifyConfig(): JsonResponse
    {
        $mailer = (string) config('mail.default');
        $smtp = config('mail.mailers.smtp', []);

        return response()->json([
            'mailer' => $mailer,
            'from_address' => config('mail.from.address'),
            'from_name' => config('mail.from.name'),
            'smtp' => [
                'host_configured' => ! empty($smtp['host']),
                'port' => $smtp['port'] ?? null,
                'username_configured' => ! empty($smtp['username']),
                'password_configured' => ! empty($smtp['password']),
            ],
            'queue_connection' => config('queue.default'),
            'hint_en' => 'Use POST /admin/email/test-send to prove delivery end to end.',
            'hint_bn' => 'ডেলিভারি প্রমাণে POST /admin/email/test-send ব্যবহার করুন।',
        ]);
    }

    /** POST /admin/email/test-send {to?, template_key?} — defaults to self. */
    public function testSend(Request $request): JsonResponse
    {
        $v = $request->validate([
            'to' => ['nullable', 'email:rfc', 'max:190'],
            'email' => ['nullable', 'email:rfc', 'max:190'],
            'template_key' => ['nullable', 'string', 'max:64'],
        ]);
        $to = $v['to'] ?? $v['email'] ?? $request->user()->email;
        $log = isset($v['template_key'])
            ? $this->email->queueTemplate($v['template_key'], $to, ['name' => $request->user()->name], 'bn', (int) $request->user()->id)
            : $this->email->queueRaw($to, 'Porikkhar Hall — test email', "This is a test email from Porikkhar Hall.\n\nএটি পরীক্ষার হল থেকে একটি পরীক্ষামূলক ইমেইল।\n", 'test', (int) $request->user()->id);
        AuditLogger::log($request, 'email.test_sent', EmailLog::class, $log?->id, ['to' => $to, 'status' => $log?->status]);

        return $this->ok('Test email queued.', 'পরীক্ষামূলক ইমেইল পাঠানোর জন্য রাখা হয়েছে।', [
            'email_log' => $log !== null ? $this->serializeLog($log, false) : null,
        ], 201);
    }

    /** POST /admin/email/send — individual templated or raw mail. */
    public function send(Request $request): JsonResponse
    {
        $v = $request->validate([
            'to' => ['nullable', 'email:rfc', 'max:190'],
            'user_id' => ['nullable', 'integer', 'min:1', 'exists:users,id'],
            'template_key' => ['nullable', 'string', 'max:64'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:50000'],
            'variables' => ['nullable', 'array', 'max:50'],
            'locale' => ['nullable', Rule::in(['bn', 'en'])],
        ]);
        $user = isset($v['user_id']) ? User::query()->find((int) $v['user_id']) : null;
        $to = $v['to'] ?? $user?->email;
        if ($to === null) {
            throw new ApiException('validation_failed', 422, 'Provide to or user_id.', 'to বা user_id দিন।');
        }
        if (isset($v['template_key'])) {
            $variables = array_merge(['name' => $user?->name ?? ''], $v['variables'] ?? []);
            $log = $this->email->queueTemplate($v['template_key'], $to, $variables, $v['locale'] ?? $user?->locale ?? 'bn', (int) $request->user()->id, $user?->id !== null ? (int) $user->id : null);
        } else {
            if (empty($v['subject']) || empty($v['body'])) {
                throw new ApiException('validation_failed', 422, 'Provide template_key or subject+body.', 'template_key অথবা subject+body দিন।');
            }
            $log = $this->email->queueRaw($to, $v['subject'], $v['body'], null, (int) $request->user()->id, $user?->id !== null ? (int) $user->id : null);
        }
        AuditLogger::log($request, 'email.sent', EmailLog::class, $log?->id, ['to' => $to, 'template_key' => $v['template_key'] ?? null]);

        return $this->ok('Email queued.', 'ইমেইল পাঠানোর জন্য রাখা হয়েছে।', [
            'email_log' => $log !== null ? $this->serializeLog($log, false) : null,
        ], 201);
    }

    /**
     * POST /admin/email/broadcast — segment send, capped at 500 recipients
     * per call, each recipient individually logged + queued.
     */
    public function broadcast(Request $request): JsonResponse
    {
        $v = $request->validate([
            'template_key' => ['nullable', 'string', 'max:64'],
            'subject' => ['nullable', 'string', 'max:255'],
            'body' => ['nullable', 'string', 'max:50000'],
            'segment' => ['required', Rule::in(['all_students', 'active_students', 'subscribers', 'admins'])],
            'level_id' => ['nullable', 'integer', 'min:1', 'exists:levels,id'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:500'],
        ]);
        if (! isset($v['template_key']) && (empty($v['subject']) || empty($v['body']))) {
            throw new ApiException('validation_failed', 422, 'Provide template_key or subject+body.', 'template_key অথবা subject+body দিন।');
        }

        $query = User::query()->where('status', 'active');
        match ($v['segment']) {
            'all_students', 'active_students' => $query->where('role', 'student'),
            'admins' => $query->whereIn('role', ['admin', 'root']),
            'subscribers' => $query->where('role', 'student')->whereIn('id',
                Subscription::query()->active()
                    // Scope-aware level targeting: all-scope, track
                    // scope containing the level, levels pivot, or
                    // legacy level_id (null scope + null level = all).
                    ->when(isset($v['level_id']), function ($q) use ($v) {
                        $levelId = (int) $v['level_id'];
                        $trackId = \App\Models\Level::query()->whereKey($levelId)->value('track_id');
                        $q->where(fn ($w) => $w
                            ->where('scope_type', 'all')
                            ->orWhere(fn ($w2) => $w2->whereNull('scope_type')->whereNull('level_id'))
                            ->orWhere('level_id', $levelId)
                            ->when($trackId !== null, fn ($w2) => $w2->orWhere(
                                fn ($w3) => $w3->where('scope_type', 'track')->where('track_id', (int) $trackId)))
                            ->orWhereIn('id', \Illuminate\Support\Facades\DB::table('subscription_levels')
                                ->where('level_id', $levelId)->select('subscription_id')));
                    })
                    ->select('user_id')),
        };
        $recipients = $query->orderBy('id')->limit((int) ($v['limit'] ?? 500))->get();

        $queued = 0;
        foreach ($recipients as $recipient) {
            $log = isset($v['template_key'])
                ? $this->email->queueTemplate($v['template_key'], $recipient->email, ['name' => $recipient->name], $recipient->locale ?? 'bn', (int) $request->user()->id, (int) $recipient->id)
                : $this->email->queueRaw($recipient->email, $v['subject'], $v['body'], null, (int) $request->user()->id, (int) $recipient->id);
            if ($log !== null) {
                $queued++;
            }
        }
        AuditLogger::log($request, 'email.broadcast', null, null, [
            'segment' => $v['segment'], 'recipients' => $recipients->count(), 'queued' => $queued,
            'template_key' => $v['template_key'] ?? null,
        ]);

        return $this->ok('Broadcast queued.', 'ব্রডকাস্ট পাঠানোর জন্য রাখা হয়েছে।', [
            'recipients' => $recipients->count(), 'queued' => $queued,
        ], 201);
    }
}
