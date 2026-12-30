<?php
namespace App\Console\Commands;
use App\Services\SettingsService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
/** Warm settings/flags/catalog caches; record scheduler heartbeat. */
class WarmCacheCommand extends Command {
    protected $signature = 'ph:warm-cache';
    protected $description = 'Warm caches and record scheduler heartbeat';
    public function handle(SettingsService $settings): int {
        $settings->forget();
        $settings->all();
        $settings->flags();
        Cache::put('ph.catalog.counts', [
            'tracks' => DB::table('tracks')->where('is_active', true)->count(),
            'levels' => DB::table('levels')->where('is_active', true)->count(),
            'subjects' => DB::table('subjects')->where('is_active', true)->count(),
            'questions' => DB::table('questions')->where('type', '!=', 'passage')->whereIn('status', \App\Models\Question::LIVE_STATUSES)->count(),
        ], 3600);
        $settings->set('ops.scheduler_last_run_at', now()->toIso8601String());
        $this->info('Cache warmed.');
        return self::SUCCESS;
    }
}
