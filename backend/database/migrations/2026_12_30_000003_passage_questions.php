<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Passage (stimulus) questions + canonical question types.
 *
 * A passage is a parent question row (type=passage, parent_id null)
 * carrying the shared stimulus in passage_en/passage_bn (+ optional
 * titles; body_en/body_bn is the intro/instruction). Its answerable
 * children are normal question rows (single_choice / multiple_choice /
 * true_false / numeric) with parent_id set and sort_order within the
 * group. Children cascade-delete with the parent at the DB level;
 * the admin controller still blocks force-delete when any child was
 * attempted and archives the whole group together.
 *
 * attempt_questions snapshots the passage text/title, the parent ref
 * and the numeric tolerance/unit at attempt start, so later edits to
 * the passage never rewrite a running or graded attempt.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table) {
            $table->foreignId('parent_id')->nullable()->after('id')
                ->constrained('questions')->cascadeOnDelete();
            $table->unsignedInteger('sort_order')->default(0)->after('parent_id');
            $table->string('passage_title_en')->nullable();
            $table->string('passage_title_bn')->nullable();
            $table->text('passage_en')->nullable();
            $table->text('passage_bn')->nullable();
            $table->decimal('numeric_tolerance', 14, 4)->nullable();
            $table->string('numeric_unit', 64)->nullable();
            $table->index(['parent_id', 'sort_order']);
        });

        Schema::table('attempt_questions', function (Blueprint $table) {
            $table->foreignId('parent_question_id')->nullable()
                ->constrained('questions')->nullOnDelete();
            $table->string('passage_title_en_snapshot')->nullable();
            $table->string('passage_title_bn_snapshot')->nullable();
            $table->text('passage_en_snapshot')->nullable();
            $table->text('passage_bn_snapshot')->nullable();
            $table->text('passage_body_en_snapshot')->nullable();
            $table->text('passage_body_bn_snapshot')->nullable();
            $table->decimal('numeric_tolerance_snapshot', 14, 4)->nullable();
            $table->string('numeric_unit_snapshot', 64)->nullable();
        });

        // Canonical types only: fold legacy aliases into their
        // canonical names (single_choice/multiple_choice/true_false/
        // numeric/passage).
        DB::table('questions')->whereIn('type', ['mcq', 'single'])
            ->update(['type' => 'single_choice']);
        DB::table('questions')->where('type', 'multiple')
            ->update(['type' => 'multiple_choice']);
        DB::table('attempt_questions')->whereIn('question_type', ['mcq', 'single'])
            ->update(['question_type' => 'single_choice']);
        DB::table('attempt_questions')->where('question_type', 'multiple')
            ->update(['question_type' => 'multiple_choice']);
    }

    public function down(): void
    {
        Schema::table('attempt_questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_question_id');
            $table->dropColumn([
                'passage_title_en_snapshot', 'passage_title_bn_snapshot',
                'passage_en_snapshot', 'passage_bn_snapshot',
                'passage_body_en_snapshot', 'passage_body_bn_snapshot',
                'numeric_tolerance_snapshot', 'numeric_unit_snapshot',
            ]);
        });
        Schema::table('questions', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn([
                'sort_order', 'passage_title_en', 'passage_title_bn',
                'passage_en', 'passage_bn', 'numeric_tolerance', 'numeric_unit',
            ]);
        });
    }
};
