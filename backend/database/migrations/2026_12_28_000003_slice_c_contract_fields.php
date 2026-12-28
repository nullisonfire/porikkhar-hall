<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Slice C frontend contract fields. MySQL/MariaDB + SQLite compatible. */
return new class extends Migration
{
    public function up(): void
    {
        $add = function (string $table, string $column, callable $fn): void {
            if (Schema::hasTable($table) && ! Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $fn($t));
            }
        };

        $add('subscription_plans', 'promo_price', fn (Blueprint $t) => $t->decimal('promo_price', 12, 2)->nullable());
        $add('subscription_plans', 'description_en', fn (Blueprint $t) => $t->text('description_en')->nullable());
        $add('subscription_plans', 'description_bn', fn (Blueprint $t) => $t->text('description_bn')->nullable());

        $add('payment_accounts', 'bank_name', fn (Blueprint $t) => $t->string('bank_name')->nullable());
        $add('payment_accounts', 'branch_name', fn (Blueprint $t) => $t->string('branch_name')->nullable());
        $add('payment_accounts', 'routing_number', fn (Blueprint $t) => $t->string('routing_number', 32)->nullable());

        $add('questions', 'image_url', fn (Blueprint $t) => $t->string('image_url', 2048)->nullable());

        $add('users', 'avatar_attachment_id', fn (Blueprint $t) => $t->foreignId('avatar_attachment_id')->nullable()->constrained('attachments')->nullOnDelete());
        $add('users', 'email_preferences', fn (Blueprint $t) => $t->json('email_preferences')->nullable());
    }

    public function down(): void
    {
        $drop = function (string $table, array $columns): void {
            foreach ($columns as $column) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        };
        $drop('subscription_plans', ['promo_price', 'description_en', 'description_bn']);
        $drop('payment_accounts', ['bank_name', 'branch_name', 'routing_number']);
        $drop('questions', ['image_url']);
        if (Schema::hasColumn('users', 'avatar_attachment_id')) {
            Schema::table('users', function (Blueprint $t) {
                $t->dropConstrainedForeignId('avatar_attachment_id');
            });
        }
        $drop('users', ['email_preferences']);
    }
};
