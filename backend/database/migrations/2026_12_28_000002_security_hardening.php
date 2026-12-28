<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Security-hunter fixes (S-01, S-13..S-15, S-35, S-37, S-45):
 * free-plan trial ledger, status-aware TxID claims, voucher reservation
 * state, order plan snapshot + expiry, attempt question snapshots,
 * per-user submit idempotency, audit hash chain, client error sink.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('free_plan_grants', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('plan_id')->constrained('subscription_plans')->cascadeOnDelete();
            $t->foreignId('order_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'plan_id']);
        });

        // One active claim per normalized transaction id; released on
        // rejection so a squatted/typo TxID can be claimed again (S-14).
        Schema::create('payment_claims', function (Blueprint $t) {
            $t->id();
            $t->string('normalized_transaction_id')->unique();
            $t->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 32)->default('active')->index(); // active|released
            $t->timestamps();
        });

        Schema::create('client_errors', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('message');
            $t->text('stack')->nullable();
            $t->string('url')->nullable();
            $t->string('user_agent', 512)->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
            $t->index('created_at');
        });

        $add = function (string $table, string $column, callable $define): void {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, $define);
            }
        };

        $add('orders', 'plan_snapshot', fn (Blueprint $t) => $t->json('plan_snapshot')->nullable());
        $add('orders', 'expires_at', fn (Blueprint $t) => $t->timestamp('expires_at')->nullable());
        $add('orders', 'cancelled_at', fn (Blueprint $t) => $t->timestamp('cancelled_at')->nullable());
        $add('orders', 'idempotency_key', fn (Blueprint $t) => $t->string('idempotency_key')->nullable());
        if (! $this->indexExists('orders', 'orders_user_idempotency_unique')) {
            Schema::table('orders', fn (Blueprint $t) => $t->unique(['user_id', 'idempotency_key'], 'orders_user_idempotency_unique'));
        }

        $add('voucher_redemptions', 'status', fn (Blueprint $t) => $t->string('status', 32)->default('consumed')->index());
        $add('voucher_redemptions', 'expires_at', fn (Blueprint $t) => $t->timestamp('expires_at')->nullable());

        $add('payments', 'normalized_transaction_id', fn (Blueprint $t) => $t->string('normalized_transaction_id')->nullable()->index());

        // Attempt snapshots: grading must not change when a question is
        // edited mid-attempt (S-35).
        $add('attempt_questions', 'question_type', fn (Blueprint $t) => $t->string('question_type', 32)->nullable());
        $add('attempt_questions', 'marks_snapshot', fn (Blueprint $t) => $t->decimal('marks_snapshot', 8, 2)->nullable());
        $add('attempt_questions', 'negative_marks_snapshot', fn (Blueprint $t) => $t->decimal('negative_marks_snapshot', 8, 2)->nullable());
        $add('attempt_questions', 'correct_option_ids', fn (Blueprint $t) => $t->json('correct_option_ids')->nullable());
        $add('attempt_questions', 'numeric_answer_snapshot', fn (Blueprint $t) => $t->decimal('numeric_answer_snapshot', 14, 4)->nullable());
        $add('exam_attempts', 'negative_marking', fn (Blueprint $t) => $t->boolean('negative_marking')->default(true));

        $add('attachments', 'used_at', fn (Blueprint $t) => $t->timestamp('used_at')->nullable());
        $add('attachments', 'linked_to', fn (Blueprint $t) => $t->string('linked_to')->nullable());

        $add('audit_logs', 'prev_hash', fn (Blueprint $t) => $t->string('prev_hash', 64)->nullable());
        $add('audit_logs', 'entry_hash', fn (Blueprint $t) => $t->string('entry_hash', 64)->nullable());

        // S-37: submit idempotency is per-user, never global.
        try {
            Schema::table('exam_attempts', fn (Blueprint $t) => $t->dropUnique(['idempotency_key']));
        } catch (Throwable) {
        }
        if (! $this->indexExists('exam_attempts', 'exam_attempts_user_idempotency_unique')) {
            Schema::table('exam_attempts', fn (Blueprint $t) => $t->unique(['user_id', 'idempotency_key'], 'exam_attempts_user_idempotency_unique'));
        }

        // S-14: (method, transaction_id) unique burns rejected TxIDs and is
        // defeated by method variants; payment_claims replaces it.
        try {
            Schema::table('payments', fn (Blueprint $t) => $t->dropUnique(['method', 'transaction_id']));
        } catch (Throwable) {
        }
    }

    private function indexExists(string $table, string $index): bool
    {
        try {
            foreach (Schema::getIndexes($table) as $existing) {
                if (($existing['name'] ?? null) === $index) {
                    return true;
                }
            }
        } catch (Throwable) {
        }

        return false;
    }

    public function down(): void
    {
        Schema::dropIfExists('client_errors');
        Schema::dropIfExists('payment_claims');
        Schema::dropIfExists('free_plan_grants');
        $drop = function (string $table, array $columns): void {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        };
        $drop('orders', ['plan_snapshot', 'expires_at', 'cancelled_at', 'idempotency_key']);
        $drop('voucher_redemptions', ['status', 'expires_at']);
        $drop('payments', ['normalized_transaction_id']);
        $drop('attempt_questions', ['question_type', 'marks_snapshot', 'negative_marks_snapshot', 'correct_option_ids', 'numeric_answer_snapshot']);
        $drop('exam_attempts', ['negative_marking']);
        $drop('attachments', ['used_at', 'linked_to']);
        $drop('audit_logs', ['prev_hash', 'entry_hash']);
    }
};
