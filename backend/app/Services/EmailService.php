<?php

namespace App\Services;

use App\Jobs\SendEmailJob;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\User;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Email center core: every outbound mail is rendered from a template
 * (bn/en, {{variable}} substitution), persisted to email_logs, and
 * dispatched as a queued job (scheduler runs queue bursts on cPanel;
 * sync driver in tests). Failures land in the log, never in a response.
 */
class EmailService
{
    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Queue a templated email. Falls back to a minimal built-in body when
     * the template row is missing/inactive so auth mail never breaks.
     *
     * @param  array<string, mixed>  $variables
     */
    public function queueTemplate(string $templateKey, string $toEmail, array $variables = [], ?string $locale = null, ?int $sentBy = null, ?int $toUserId = null): ?EmailLog
    {
        $locale = $locale === 'en' ? 'en' : 'bn';
        $variables += [
            'site_name' => $this->settings->get('site.name_'.$locale) ?: $this->settings->get('site.name_en'),
            'support_email' => $this->settings->get('site.support_email'),
        ];

        $subject = null;
        $body = null;
        try {
            if (Schema::hasTable('email_templates')) {
                $template = EmailTemplate::query()->where('key', $templateKey)->where('is_active', true)->first();
                if ($template !== null) {
                    $subject = $locale === 'bn' && $template->subject_bn ? $template->subject_bn : $template->subject_en;
                    $body = $locale === 'bn' && $template->body_bn ? $template->body_bn : $template->body_en;
                }
            }
        } catch (Throwable) {
        }

        $subject ??= (string) ($variables['subject'] ?? $this->settings->get('site.name_en'));
        $body ??= (string) ($variables['body'] ?? ($variables['link'] ?? ''));

        return $this->queueRaw(
            $toEmail,
            $this->render($subject, $variables),
            $this->render($body, $variables),
            $templateKey,
            $sentBy,
            $toUserId,
        );
    }

    public function queueRaw(string $toEmail, string $subject, string $body, ?string $templateKey = null, ?int $sentBy = null, ?int $toUserId = null): ?EmailLog
    {
        try {
            if (! Schema::hasTable('email_logs')) {
                return null;
            }
            $log = EmailLog::create([
                'template_key' => $templateKey,
                'to_email' => mb_strtolower(trim($toEmail)),
                'to_user_id' => $toUserId,
                'subject' => substr($subject, 0, 255),
                'body' => $body,
                'status' => 'queued',
                'sent_by' => $sentBy,
            ]);
            SendEmailJob::dispatch($log->id);

            return $log->refresh();
        } catch (Throwable) {
            return null;
        }
    }

    /** @param array<string, mixed> $variables */
    public function render(string $text, array $variables): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-zA-Z0-9_]+)\s*\}\}/',
            fn (array $m): string => isset($variables[$m[1]]) ? (string) $variables[$m[1]] : '',
            $text,
        );
    }

    public function queueToUser(string $templateKey, User $user, array $variables = [], ?int $sentBy = null): ?EmailLog
    {
        $variables += ['name' => $user->name, 'email' => $user->email];

        return $this->queueTemplate($templateKey, $user->email, $variables, $user->locale ?? 'bn', $sentBy, (int) $user->id);
    }
}
