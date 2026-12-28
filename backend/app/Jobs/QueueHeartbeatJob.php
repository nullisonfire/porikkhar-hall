<?php
namespace App\Jobs;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
/** Proves the queue worker actually ran; read by the ops health panel. */
class QueueHeartbeatJob implements ShouldQueue
{
    use Queueable;
    public int $tries = 1;
    public function handle(): void
    {
        Cache::put('ph.queue.heartbeat_at', now()->toIso8601String(), 3600);
    }
}
