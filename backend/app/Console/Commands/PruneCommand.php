<?php
namespace App\Console\Commands;
use App\Services\OrderService;
use App\Services\VoucherService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
/** Prune tokens/sessions/orders/reservations; expire subscriptions. */
class PruneCommand extends Command {
    protected $signature = 'ph:prune';
    protected $description = 'Prune expired tokens, sessions, orders and reservations';
    public function handle(): int {
        $now = now();
        DB::table('password_reset_tokens')->where('created_at', '<', $now->copy()->subDay())->delete();
        if (\Illuminate\Support\Facades\Schema::hasTable('email_verification_tokens')) {
            DB::table('email_verification_tokens')
                ->where(fn ($q) => $q->where('expires_at', '<', $now)->orWhereNotNull('used_at'))->delete();
        }
        DB::table('sessions')->where('last_activity', '<', $now->copy()->subDays(30)->timestamp)->delete();
        // Expired pending orders: cancel + release voucher reservations.
        $expired = DB::table('orders')->whereIn('status', ['pending', 'rejected'])
            ->whereNotNull('expires_at')->where('expires_at', '<', $now)->pluck('id');
        foreach ($expired as $orderId) {
            DB::table('orders')->where('id', $orderId)
                ->update(['status' => 'cancelled', 'cancelled_at' => $now, 'updated_at' => $now]);
            VoucherService::releaseForOrder((int) $orderId);
            OrderService::releaseEpsilonClaim((int) $orderId);
        }
        // Stale voucher reservations whose order never settled. NEVER
        // release while a payment is under review (payment_submitted):
        // approval must find the reservation held, or the voucher could
        // be reused after granting (V-4). Only terminal/cancelled or
        // missing orders release here; pending/rejected expired orders
        // were cancelled + released above.
        $stale = DB::table('voucher_redemptions')->where('status', 'reserved')
            ->whereNotNull('expires_at')->where('expires_at', '<', $now)->pluck('order_id');
        foreach ($stale->filter() as $orderId) {
            $orderStatus = DB::table('orders')->where('id', $orderId)->value('status');
            if ($orderStatus === null || in_array($orderStatus, ['cancelled', 'approved'], true)) {
                VoucherService::releaseForOrder((int) $orderId);
            }
        }
        DB::table('subscriptions')->where('status', 'active')->where('expires_at', '<=', $now)
            ->update(['status' => 'expired', 'updated_at' => $now]);
        // Retention: login attempts 90d, security events 180d, client errors 90d.
        if (\Illuminate\Support\Facades\Schema::hasTable('login_attempts')) {
            DB::table('login_attempts')->where('created_at', '<', $now->copy()->subDays(90))->delete();
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('security_events')) {
            DB::table('security_events')->where('created_at', '<', $now->copy()->subDays(180))->delete();
        }
        if (\Illuminate\Support\Facades\Schema::hasTable('client_errors')) {
            DB::table('client_errors')->where('created_at', '<', $now->copy()->subDays(90))->delete();
        }
        // Orphan pending attachments older than 7 days.
        DB::table('attachments')->where('status', 'pending')
            ->where('created_at', '<', $now->copy()->subDays(7))->delete();
        $this->info('Prune complete. Expired orders: '.$expired->count());
        return self::SUCCESS;
    }
}
