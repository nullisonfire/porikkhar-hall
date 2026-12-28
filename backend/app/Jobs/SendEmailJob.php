<?php

namespace App\Jobs;

use App\Models\EmailLog;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Mail;
use Throwable;

/** Sends one logged email; updates its email_logs row to sent/failed. */
class SendEmailJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [60, 300, 900];

    public function __construct(public readonly int $emailLogId) {}

    public function handle(): void
    {
        $log = EmailLog::query()->find($this->emailLogId);
        if ($log === null || $log->status === 'sent') {
            return;
        }

        try {
            Mail::raw((string) $log->body, function ($message) use ($log): void {
                $message->to($log->to_email)->subject($log->subject);
            });
            $log->forceFill(['status' => 'sent', 'sent_at' => now(), 'error' => null])->save();
        } catch (Throwable $e) {
            $log->forceFill(['status' => 'failed', 'error' => substr($e->getMessage(), 0, 2000)])->save();
            throw $e; // let the queue retry; final state stays failed
        }
    }
}
