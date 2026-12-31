<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-level / track plan scopes.
 *
 * subscription_plans, subscriptions and vouchers gain:
 *  - scope_type: 'all' | 'track' | 'levels' (nullable: null on rows
 *    written by pre-scope code means "derive from legacy level_id",
 *    so a legacy create with only level_id set can never silently
 *    become an all-levels grant)
 *  - track_id: set only for scope_type='track' (dynamic: every level
 *    of the track, including levels added later)
 *  - pivots plan_levels / subscription_levels / voucher_levels for
 *    scope_type='levels'
 * Legacy level_id is kept: single-level scope keeps level_id = that
 * level; all/track/multi-level keep level_id = null.
 *
 * Backfill: plan/subscription level_id null => 'all', non-null =>
 * 'levels' + pivot row. Voucher with level_id => 'levels'; voucher
 * with only plan_id => snapshot of its plan's scope (its scope always
 * followed the plan); voucher with neither => 'all'.
 */
return new class extends Migration
{
    /** @var array<string, string> table => pivot table */
    private array $tables = [
        'subscription_plans' => 'plan_levels',
        'subscriptions' => 'subscription_levels',
        'vouchers' => 'voucher_levels',
    ];

    /** @var array<string, string> pivot table => owner fk */
    private array $pivotKeys = [
        'plan_levels' => 'plan_id',
        'subscription_levels' => 'subscription_id',
        'voucher_levels' => 'voucher_id',
    ];

    public function up(): void
    {
        foreach ($this->tables as $table => $pivot) {
            if (! Schema::hasColumn($table, 'scope_type')) {
                Schema::table($table, function (Blueprint $t): void {
                    $t->string('scope_type', 16)->nullable()->index();
                    $t->foreignId('track_id')->nullable()->constrained('tracks')->nullOnDelete();
                });
            }
            if (! Schema::hasTable($pivot)) {
                $ownerTable = $table;
                $ownerKey = $this->pivotKeys[$pivot];
                Schema::create($pivot, function (Blueprint $t) use ($ownerTable, $ownerKey): void {
                    $t->id();
                    $t->foreignId($ownerKey)->constrained($ownerTable)->cascadeOnDelete();
                    $t->foreignId('level_id')->constrained('levels')->cascadeOnDelete();
                    $t->timestamps();
                    $t->unique([$ownerKey, 'level_id']);
                });
            }
        }

        $this->backfill('subscription_plans', 'plan_levels', 'plan_id');
        $this->backfill('subscriptions', 'subscription_levels', 'subscription_id');
        $this->backfillVouchers();
    }

    private function backfill(string $table, string $pivot, string $ownerKey): void
    {
        DB::table($table)->whereNull('scope_type')->orderBy('id')
            ->chunkById(500, function ($rows) use ($table, $pivot, $ownerKey): void {
                foreach ($rows as $row) {
                    $levelId = $row->level_id !== null ? (int) $row->level_id : null;
                    DB::table($table)->where('id', $row->id)->update([
                        'scope_type' => $levelId === null ? 'all' : 'levels',
                        'track_id' => null,
                    ]);
                    if ($levelId !== null) {
                        DB::table($pivot)->insertOrIgnore([
                            $ownerKey => $row->id, 'level_id' => $levelId,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            });
    }

    private function backfillVouchers(): void
    {
        DB::table('vouchers')->whereNull('scope_type')->orderBy('id')
            ->chunkById(500, function ($rows): void {
                foreach ($rows as $row) {
                    if ($row->level_id !== null) {
                        DB::table('vouchers')->where('id', $row->id)->update([
                            'scope_type' => 'levels', 'track_id' => null,
                        ]);
                        DB::table('voucher_levels')->insertOrIgnore([
                            'voucher_id' => $row->id, 'level_id' => (int) $row->level_id,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                        continue;
                    }
                    $plan = $row->plan_id !== null
                        ? DB::table('subscription_plans')->where('id', $row->plan_id)->first()
                        : null;
                    if ($plan === null) {
                        DB::table('vouchers')->where('id', $row->id)
                            ->update(['scope_type' => 'all', 'track_id' => null]);
                        continue;
                    }
                    // Scope followed the plan: snapshot it onto the voucher.
                    DB::table('vouchers')->where('id', $row->id)->update([
                        'scope_type' => $plan->scope_type ?? 'all',
                        'track_id' => $plan->track_id ?? null,
                        'level_id' => $plan->level_id ?? null,
                    ]);
                    foreach (DB::table('plan_levels')->where('plan_id', $plan->id)->pluck('level_id') as $levelId) {
                        DB::table('voucher_levels')->insertOrIgnore([
                            'voucher_id' => $row->id, 'level_id' => (int) $levelId,
                            'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }
            });
    }

    public function down(): void
    {
        foreach ($this->tables as $table => $pivot) {
            Schema::dropIfExists($pivot);
            if (Schema::hasColumn($table, 'scope_type')) {
                Schema::table($table, function (Blueprint $t): void {
                    $t->dropConstrainedForeignId('track_id');
                    $t->dropColumn('scope_type');
                });
            }
        }
    }
};
