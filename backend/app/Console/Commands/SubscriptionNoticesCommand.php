<?php
namespace App\Console\Commands;
use App\Models\User;
use App\Services\EmailService;
use App\Services\OrderService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
/** Notify subscribers expiring within 3 days (once per subscription/day). */
class SubscriptionNoticesCommand extends Command {
    protected $signature = 'ph:subscription-notices';
    protected $description = 'Send subscription expiry notices';
    public function handle(EmailService $email): int {
        $rows = DB::table('subscriptions')->where('status', 'active')
            ->whereBetween('expires_at', [now(), now()->addDays(3)])->get();
        $sent = 0;
        foreach ($rows as $sub) {
            $already = DB::table('notifications')->where('user_id', $sub->user_id)
                ->where('type', 'subscription_expiring')
                ->whereDate('created_at', now()->toDateString())
                ->where('data', 'like', '%"subscription_id":'.$sub->id.'%')->exists();
            if ($already) continue;
            OrderService::notify((int) $sub->user_id, 'subscription_expiring',
                'Subscription expiring soon', 'সাবস্ক্রিপশনের মেয়াদ শেষ হতে চলেছে',
                'Your subscription expires on '.date('Y-m-d', strtotime((string) $sub->expires_at)).'.',
                ['subscription_id' => (int) $sub->id]);
            $user = User::query()->find($sub->user_id);
            if ($user !== null) {
                $email->queueToUser('subscription_expiring', $user, [
                    'expires_at' => date('Y-m-d', strtotime((string) $sub->expires_at)),
                ]);
            }
            $sent++;
        }
        $this->info("Expiry notices sent: {$sent}");
        return self::SUCCESS;
    }
}
