<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('payments') || ! Schema::hasTable('attachments')
            || ! Schema::hasColumn('payments', 'attachment_id')
            || ! Schema::hasColumn('attachments', 'linked_to')) {
            return;
        }
        // Existing payments already carry attachment_id; backfill the
        // attachment link so receipts display without re-upload.
        DB::table('payments')->whereNotNull('attachment_id')
            ->orderBy('id')->chunkById(200, function ($payments) {
                foreach ($payments as $payment) {
                    DB::table('attachments')
                        ->where('id', $payment->attachment_id)
                        ->where('purpose', 'payment_receipt')
                        ->where(fn ($q) => $q->whereNull('linked_to')
                            ->orWhere('linked_to', 'payment:'.$payment->id))
                        ->update([
                            'linked_to' => 'payment:'.$payment->id,
                            'used_at' => DB::raw('COALESCE(used_at, CURRENT_TIMESTAMP)'),
                        ]);
                }
            });
    }

    public function down(): void
    {
        // Link backfill is data repair; not reversed.
    }
};
