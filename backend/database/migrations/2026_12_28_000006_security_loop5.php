<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Security fix loop 5 (verify5 Y-1):
 *  - vouchers.minted_by_root: sticky root provenance. created_by is
 *    nullOnDelete, so a deleted root (or a legacy/seeded row) used to
 *    be indistinguishable from a deleted non-root creator; redemption
 *    horizon guards now fail closed on unknown provenance unless this
 *    flag proves root minted/endorsed the voucher.
 *  - vouchers.non_root_touched: sticky taint set when a non-root
 *    account mints or economics-edits the voucher. Editor rows cascade
 *    away when the editor account is deleted; the taint must not.
 * Backfill from creator / updated_by / voucher_editors roles.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('vouchers', 'minted_by_root')) {
            Schema::table('vouchers', fn (Blueprint $t) => $t->boolean('minted_by_root')->default(false));
        }
        if (! Schema::hasColumn('vouchers', 'non_root_touched')) {
            Schema::table('vouchers', fn (Blueprint $t) => $t->boolean('non_root_touched')->default(false));
        }

        $rootIds = DB::table('users')->where('role', 'root')->select('id');
        $nonRootIds = DB::table('users')->where('role', '!=', 'root')->select('id');

        DB::table('vouchers')->whereIn('created_by', $rootIds)
            ->update(['minted_by_root' => true]);
        DB::table('vouchers')->whereIn('created_by', $nonRootIds)
            ->update(['non_root_touched' => true]);
        if (Schema::hasColumn('vouchers', 'updated_by')) {
            DB::table('vouchers')->whereIn('updated_by', $nonRootIds)
                ->update(['non_root_touched' => true]);
        }
        if (Schema::hasTable('voucher_editors')) {
            DB::table('vouchers')
                ->whereIn('id', DB::table('voucher_editors')
                    ->whereIn('user_id', $nonRootIds)->select('voucher_id'))
                ->update(['non_root_touched' => true]);
        }
    }

    public function down(): void
    {
        foreach (['minted_by_root', 'non_root_touched'] as $column) {
            if (Schema::hasColumn('vouchers', $column)) {
                Schema::table('vouchers', fn (Blueprint $t) => $t->dropColumn($column));
            }
        }
    }
};
