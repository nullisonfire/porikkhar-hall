<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security fix loop 3 (verify3 W-1/W-2, S-14):
 *  - vouchers.updated_by + voucher_editors: every editor of a voucher is
 *    recorded; creator OR any editor cannot redeem/order with it (W-1).
 *    A pivot (not just last editor) so a second trivial edit cannot
 *    launder the first editor back into eligibility.
 *  - subscription_plans.updated_by + plan_economics_editors: whoever
 *    changed a plan's price/promo/duration/level cannot order it (W-2).
 *  - payments.sender_mismatch / sender_flag_reason: soft TxID sender
 *    binding — sender number vs account phone mismatch is flagged for
 *    admin review instead of hard-rejected (S-14).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vouchers', 'updated_by')) {
            Schema::table('vouchers', fn (Blueprint $t) => $t->foreignId('updated_by')
                ->nullable()->constrained('users')->nullOnDelete());
        }
        if (! Schema::hasColumn('subscription_plans', 'updated_by')) {
            Schema::table('subscription_plans', fn (Blueprint $t) => $t->foreignId('updated_by')
                ->nullable()->constrained('users')->nullOnDelete());
        }
        if (! Schema::hasTable('voucher_editors')) {
            Schema::create('voucher_editors', function (Blueprint $t) {
                $t->id();
                $t->foreignId('voucher_id')->constrained('vouchers')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->timestamps();
                $t->unique(['voucher_id', 'user_id']);
            });
        }
        if (! Schema::hasTable('plan_economics_editors')) {
            Schema::create('plan_economics_editors', function (Blueprint $t) {
                $t->id();
                $t->foreignId('plan_id')->constrained('subscription_plans')->cascadeOnDelete();
                $t->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $t->timestamps();
                $t->unique(['plan_id', 'user_id']);
            });
        }
        if (! Schema::hasColumn('payments', 'sender_mismatch')) {
            Schema::table('payments', function (Blueprint $t) {
                $t->boolean('sender_mismatch')->default(false);
                $t->string('sender_flag_reason', 64)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('voucher_editors');
        Schema::dropIfExists('plan_economics_editors');
        if (Schema::hasColumn('vouchers', 'updated_by')) {
            Schema::table('vouchers', function (Blueprint $t) {
                $t->dropForeign(['updated_by']);
                $t->dropColumn('updated_by');
            });
        }
        if (Schema::hasColumn('subscription_plans', 'updated_by')) {
            Schema::table('subscription_plans', function (Blueprint $t) {
                $t->dropForeign(['updated_by']);
                $t->dropColumn('updated_by');
            });
        }
        if (Schema::hasColumn('payments', 'sender_mismatch')) {
            Schema::table('payments', fn (Blueprint $t) => $t->dropColumn(['sender_mismatch', 'sender_flag_reason']));
        }
    }
};
