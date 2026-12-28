<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security fix loop 2 (variant loopholes V-2/V-5/V-8):
 *  - attachments.etag: object identity recorded at verify; a later
 *    overwrite of the same key is detectable at download/link time.
 *  - subscription_plans.created_by: plan-creator self-dealing block
 *    (creator cannot order own free/promo plan), mirroring vouchers.
 *  - manage_results permission: invalidate/regrade are mutations and
 *    must not ride on the read-only view_results key.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('attachments', 'etag')) {
            Schema::table('attachments', fn (Blueprint $t) => $t->string('etag', 128)->nullable());
        }
        if (! Schema::hasColumn('subscription_plans', 'created_by')) {
            Schema::table('subscription_plans', fn (Blueprint $t) => $t->foreignId('created_by')
                ->nullable()->constrained('users')->nullOnDelete());
        }
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->updateOrInsert(
                ['key' => 'manage_results'],
                ['name_en' => 'Manage Results', 'name_bn' => 'ফলাফল ব্যবস্থাপনা',
                    'created_at' => now(), 'updated_at' => now()],
            );
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('attachments', 'etag')) {
            Schema::table('attachments', fn (Blueprint $t) => $t->dropColumn('etag'));
        }
        if (Schema::hasColumn('subscription_plans', 'created_by')) {
            Schema::table('subscription_plans', function (Blueprint $t) {
                $t->dropForeign(['created_by']);
                $t->dropColumn('created_by');
            });
        }
        if (Schema::hasTable('permissions')) {
            DB::table('permissions')->where('key', 'manage_results')->delete();
        }
    }
};
