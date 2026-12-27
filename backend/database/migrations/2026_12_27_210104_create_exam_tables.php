<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->string('title_en');
            $table->string('title_bn')->nullable();
            // practice|adhoc|scheduled|model_test
            $table->string('mode', 32)->index();
            $table->foreignId('track_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('level_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedInteger('duration_minutes')->default(30);
            $table->unsignedInteger('question_count')->default(10);
            $table->boolean('negative_marking')->default(false);
            $table->boolean('leaderboard_enabled')->default(false);
            $table->unsignedInteger('attempt_limit')->default(1);
            $table->string('status', 32)->default('draft')->index(); // draft|active|archived
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['mode', 'status', 'starts_at']);
            $table->index(['level_id', 'status']);
        });

        Schema::create('exam_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->nullable()->constrained()->nullOnDelete();
            $table->string('mode', 32)->index(); // practice|adhoc|scheduled|model_test
            // in_progress|submitted|graded|expired|abandoned
            $table->string('status', 32)->default('in_progress')->index();
            $table->timestamp('started_at');
            $table->timestamp('deadline_at');
            $table->timestamp('submitted_at')->nullable();
            $table->decimal('score', 10, 2)->nullable();
            $table->decimal('max_score', 10, 2)->nullable();
            $table->unsignedInteger('correct_count')->default(0);
            $table->unsignedInteger('wrong_count')->default(0);
            $table->unsignedInteger('skipped_count')->default(0);
            $table->string('idempotency_key')->nullable()->unique();
            $table->json('config_snapshot')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'status', 'started_at']);
            $table->index(['exam_id', 'status', 'score']); // leaderboard
        });

        Schema::create('attempt_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attempt_id')->constrained('exam_attempts')->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('position');
            $table->json('option_order'); // shuffled question_option ids shown to the student
            $table->json('selected_option_ids')->nullable();
            $table->decimal('numeric_answer', 14, 4)->nullable();
            $table->boolean('flagged')->default(false);
            $table->timestamp('answered_at')->nullable();
            $table->boolean('is_correct')->nullable();
            $table->decimal('awarded_marks', 8, 2)->nullable();
            $table->timestamps();
            $table->unique(['attempt_id', 'question_id']);
            $table->index(['attempt_id', 'position']);
        });

        Schema::create('favourites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'question_id']);
        });

        Schema::create('question_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('question_id')->constrained()->cascadeOnDelete();
            $table->text('reason');
            $table->string('status', 32)->default('open')->index(); // open|reviewed|resolved|rejected
            $table->timestamps();
            $table->index(['question_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('question_reports');
        Schema::dropIfExists('favourites');
        Schema::dropIfExists('attempt_questions');
        Schema::dropIfExists('exam_attempts');
        Schema::dropIfExists('exams');
    }
};
