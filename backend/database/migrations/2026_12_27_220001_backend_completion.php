<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
return new class extends Migration {
    public function up(): void {
        Schema::table('notifications', function (Blueprint $t) {
            $t->text('body_en')->nullable();
            $t->text('body_bn')->nullable();
        });
        Schema::table('announcements', function (Blueprint $t) {
            // all|role|level ; role/level refine who sees it (student endpoint)
            $t->string('target_type', 32)->default('all')->index();
            $t->string('target_role', 32)->nullable();
            $t->foreignId('target_level_id')->nullable()->constrained('levels')->nullOnDelete();
            $t->timestamp('ends_at')->nullable();
        });
        Schema::table('exam_attempts', function (Blueprint $t) {
            $t->unsignedInteger('current_index')->default(0);
        });
        Schema::table('question_reports', function (Blueprint $t) {
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->text('resolution_note')->nullable();
        });
        Schema::create('payment_accounts', function (Blueprint $t) {
            $t->id();
            $t->string('method', 32)->index(); // bkash|nagad|rocket|bank|...
            $t->string('name_en');
            $t->string('name_bn')->nullable();
            $t->string('account_number');
            $t->string('account_name')->nullable();
            $t->text('instructions_en')->nullable();
            $t->text('instructions_bn')->nullable();
            $t->boolean('is_active')->default(true)->index();
            $t->unsignedInteger('sort_order')->default(0);
            $t->timestamps();
        });
    }
    public function down(): void {
        Schema::dropIfExists('payment_accounts');
        if (Schema::hasColumn('question_reports', 'resolved_by')) {
            Schema::table('question_reports', fn (Blueprint $t) => $t->dropConstrainedForeignId('resolved_by'));
        }
        Schema::table('question_reports', function (Blueprint $t) {
            foreach (['resolved_at','resolution_note'] as $c) {
                if (Schema::hasColumn('question_reports', $c)) $t->dropColumn($c);
            }
        });
        if (Schema::hasColumn('exam_attempts', 'current_index')) {
            Schema::table('exam_attempts', fn (Blueprint $t) => $t->dropColumn('current_index'));
        }
        if (Schema::hasColumn('announcements', 'target_level_id')) {
            Schema::table('announcements', fn (Blueprint $t) => $t->dropConstrainedForeignId('target_level_id'));
        }
        if (Schema::hasColumn('announcements', 'target_type')) {
            Schema::table('announcements', fn (Blueprint $t) => $t->dropIndex(['target_type']));
        }
        Schema::table('announcements', function (Blueprint $t) {
            foreach (['target_type','target_role','ends_at'] as $c) {
                if (Schema::hasColumn('announcements', $c)) $t->dropColumn($c);
            }
        });
        Schema::table('notifications', function (Blueprint $t) {
            foreach (['body_en','body_bn'] as $c) {
                if (Schema::hasColumn('notifications', $c)) $t->dropColumn($c);
            }
        });
    }
}
;
