<?php
namespace App\Console\Commands;
use App\Services\BackupService;
use Illuminate\Console\Command;
class DailyBackupCommand extends Command {
    protected $signature = 'ph:daily-backup';
    protected $description = 'Create a daily database backup record/dump';
    public function handle(BackupService $backups): int {
        $backup = $backups->create(null);
        $this->info('Backup #'.$backup->id.' status: '.$backup->status);
        return self::SUCCESS;
    }
}
