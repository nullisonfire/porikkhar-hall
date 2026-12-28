<?php
namespace App\Console\Commands;
use App\Models\ExamAttempt;
use App\Services\ScoringService;
use Illuminate\Console\Command;
/** Auto-grade in-progress attempts past their deadline. */
class ExpireAttemptsCommand extends Command {
    protected $signature = 'ph:expire-attempts';
    protected $description = 'Auto-grade expired in-progress exam attempts';
    public function handle(ScoringService $scoring): int {
        $count = 0;
        ExamAttempt::query()->where('status', 'in_progress')
            ->where('deadline_at', '<', now())->orderBy('id')->chunkById(100, function ($rows) use ($scoring, &$count) {
                foreach ($rows as $attempt) { $scoring->grade($attempt); $count++; }
            });
        $this->info("Expired attempts graded: {$count}");
        return self::SUCCESS;
    }
}
