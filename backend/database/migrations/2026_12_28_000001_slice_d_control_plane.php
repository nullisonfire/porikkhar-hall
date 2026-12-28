<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Slice D control plane: contact inbox, versioned policies + acceptance,
 * email center, feature flags, security center, backups metadata,
 * AI/JSON import history, landing content blocks, canned replies,
 * announcement dismissal, receipt wiring, voucher guardrails.
 * MySQL/MariaDB + SQLite compatible (no driver-specific types).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('name');
            $t->string('email');
            $t->string('subject');
            $t->text('body');
            $t->string('status', 32)->default('new')->index(); // new|read|replied|closed|spam
            $t->foreignId('replied_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('replied_at')->nullable();
            $t->text('reply_body')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });

        Schema::create('policies', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 64)->index(); // terms|privacy|refund|...
            $t->unsignedInteger('version')->default(1);
            $t->string('title_en');
            $t->string('title_bn')->nullable();
            $t->longText('body_en');
            $t->longText('body_bn')->nullable();
            $t->string('status', 32)->default('draft')->index(); // draft|published|archived
            $t->boolean('requires_acceptance')->default(false);
            $t->timestamp('published_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->unique(['kind', 'version']);
            $t->index(['kind', 'status', 'version']);
        });

        Schema::create('policy_acceptances', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('policy_id')->constrained()->cascadeOnDelete();
            $t->string('kind', 64)->index();
            $t->unsignedInteger('version');
            $t->string('ip_address', 45)->nullable();
            $t->timestamp('accepted_at');
            $t->timestamps();
            $t->unique(['user_id', 'policy_id']);
            $t->index(['user_id', 'kind']);
        });

        Schema::create('email_templates', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->string('name_en');
            $t->string('name_bn')->nullable();
            $t->string('subject_en');
            $t->string('subject_bn')->nullable();
            $t->longText('body_en');
            $t->longText('body_bn')->nullable();
            $t->boolean('is_active')->default(true)->index();
            $t->timestamps();
        });

        Schema::create('email_logs', function (Blueprint $t) {
            $t->id();
            $t->string('template_key')->nullable()->index();
            $t->string('to_email')->index();
            $t->foreignId('to_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('subject');
            $t->longText('body')->nullable();
            $t->string('status', 32)->default('queued')->index(); // queued|sent|failed
            $t->text('error')->nullable();
            $t->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $t->json('meta')->nullable();
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });

        Schema::create('email_verification_tokens', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->string('token_hash')->unique();
            $t->timestamp('expires_at');
            $t->timestamp('used_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'expires_at']);
        });

        Schema::create('feature_flags', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->string('name_en');
            $t->string('name_bn')->nullable();
            $t->text('description')->nullable();
            $t->boolean('is_enabled')->default(true)->index();
            $t->boolean('is_public')->default(true);
            $t->timestamps();
        });

        Schema::create('content_blocks', function (Blueprint $t) {
            $t->id();
            $t->string('key')->unique();
            $t->string('section', 64)->default('landing')->index();
            $t->string('title_en')->nullable();
            $t->string('title_bn')->nullable();
            $t->longText('body_en')->nullable();
            $t->longText('body_bn')->nullable();
            $t->unsignedInteger('sort_order')->default(0);
            $t->boolean('is_active')->default(true)->index();
            $t->json('meta')->nullable();
            $t->timestamps();
        });

        Schema::create('security_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('type', 64)->index();
            $t->string('severity', 16)->default('info')->index(); // info|warning|critical
            $t->string('ip_address', 45)->nullable()->index();
            $t->string('user_agent', 512)->nullable();
            $t->json('meta')->nullable();
            $t->timestamp('acknowledged_at')->nullable();
            $t->timestamps();
            $t->index(['user_id', 'created_at']);
        });

        Schema::create('login_attempts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('email')->index();
            $t->string('ip_address', 45)->nullable()->index();
            $t->string('user_agent', 512)->nullable();
            $t->boolean('success')->default(false)->index();
            $t->string('reason', 64)->nullable();
            $t->timestamps();
            $t->index(['email', 'created_at']);
        });

        Schema::create('ip_restrictions', function (Blueprint $t) {
            $t->id();
            $t->string('type', 16)->default('block')->index(); // block|allow
            $t->string('ip_or_cidr', 64);
            $t->string('reason')->nullable();
            $t->boolean('is_active')->default(true)->index();
            $t->timestamp('expires_at')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('hijack_reports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('reporter_id')->nullable()->constrained('users')->nullOnDelete();
            $t->foreignId('reported_user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('email')->nullable()->index();
            $t->text('description');
            $t->string('status', 32)->default('open')->index(); // open|reviewing|resolved|dismissed
            $t->text('resolution_note')->nullable();
            $t->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('resolved_at')->nullable();
            $t->string('ip_address', 45)->nullable();
            $t->timestamps();
            $t->index(['status', 'created_at']);
        });

        Schema::create('backups', function (Blueprint $t) {
            $t->id();
            // pending|completed|metadata_only|failed
            $t->string('status', 32)->default('pending')->index();
            $t->string('driver', 32)->nullable(); // mysql|sqlite|none
            $t->string('filename')->nullable();
            $t->string('storage_path')->nullable(); // local path or r2:<key>
            $t->unsignedBigInteger('size_bytes')->nullable();
            $t->string('checksum', 64)->nullable();
            $t->text('note')->nullable();
            $t->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
        });

        Schema::create('import_batches', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('source', 32)->default('json')->index(); // json|ai
            // draft|pending_review|approved|rejected|committed|failed
            $t->string('status', 32)->default('pending_review')->index();
            $t->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('chapter_id')->nullable()->constrained()->nullOnDelete();
            $t->longText('draft_questions')->nullable(); // JSON list awaiting human approval
            $t->unsignedInteger('question_count')->default(0);
            $t->unsignedInteger('imported_count')->default(0);
            $t->text('error')->nullable();
            $t->json('meta')->nullable();
            $t->timestamps();
        });

        Schema::create('canned_replies', function (Blueprint $t) {
            $t->id();
            $t->string('title');
            $t->text('body_en');
            $t->text('body_bn')->nullable();
            $t->boolean('is_active')->default(true)->index();
            $t->timestamps();
        });

        Schema::create('announcement_dismissals', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('announcement_id')->constrained()->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['user_id', 'announcement_id']);
        });

        // --- Column additions on existing tables (guarded for re-runs) ---
        $add = function (string $table, string $column, callable $define): void {
            if (! Schema::hasColumn($table, $column)) {
                Schema::table($table, $define);
            }
        };

        $add('users', 'admin_notes', fn (Blueprint $t) => $t->text('admin_notes')->nullable());
        $add('users', 'ban_reason', fn (Blueprint $t) => $t->string('ban_reason')->nullable());
        $add('users', 'restricted_until', fn (Blueprint $t) => $t->timestamp('restricted_until')->nullable());

        $add('payments', 'attachment_id', fn (Blueprint $t) => $t->foreignId('attachment_id')->nullable()->constrained()->nullOnDelete());
        $add('payments', 'sender_name', fn (Blueprint $t) => $t->string('sender_name')->nullable());
        $add('payments', 'sender_number', fn (Blueprint $t) => $t->string('sender_number', 64)->nullable());
        $add('payments', 'bank_name', fn (Blueprint $t) => $t->string('bank_name')->nullable());
        $add('payments', 'admin_note', fn (Blueprint $t) => $t->text('admin_note')->nullable());

        $add('questions', 'image_attachment_id', fn (Blueprint $t) => $t->foreignId('image_attachment_id')->nullable()->constrained('attachments')->nullOnDelete());
        $add('questions', 'source', fn (Blueprint $t) => $t->string('source')->nullable());
        $add('questions', 'tags', fn (Blueprint $t) => $t->json('tags')->nullable());

        $add('vouchers', 'min_order_amount', fn (Blueprint $t) => $t->decimal('min_order_amount', 12, 2)->nullable());
        $add('vouchers', 'max_discount_amount', fn (Blueprint $t) => $t->decimal('max_discount_amount', 12, 2)->nullable());
        $add('vouchers', 'allowed_email', fn (Blueprint $t) => $t->string('allowed_email')->nullable());

        $add('subscriptions', 'note', fn (Blueprint $t) => $t->text('note')->nullable());
        $add('subscriptions', 'cancelled_reason', fn (Blueprint $t) => $t->string('cancelled_reason')->nullable());

        $add('announcements', 'display_type', fn (Blueprint $t) => $t->string('display_type', 32)->default('banner'));
        $add('announcements', 'is_important', fn (Blueprint $t) => $t->boolean('is_important')->default(false));

        $add('support_conversations', 'internal_note', fn (Blueprint $t) => $t->text('internal_note')->nullable());
        $add('support_messages', 'read_at', fn (Blueprint $t) => $t->timestamp('read_at')->nullable());

        $add('exam_attempts', 'invalidated_by', fn (Blueprint $t) => $t->foreignId('invalidated_by')->nullable()->constrained('users')->nullOnDelete());
        $add('exam_attempts', 'invalidated_at', fn (Blueprint $t) => $t->timestamp('invalidated_at')->nullable());
        $add('exam_attempts', 'invalidation_reason', fn (Blueprint $t) => $t->string('invalidation_reason')->nullable());

        $add('audit_logs', 'user_agent', fn (Blueprint $t) => $t->string('user_agent', 512)->nullable());

        $this->seedDefaults();
    }

    private function seedDefaults(): void
    {
        $now = now()->toDateTimeString();

        $flags = [
            ['registration', 'Registration open', 'নিবন্ধন চালু', true],
            ['google_login', 'Google login', 'Google লগ ইন', true],
            ['support', 'Live support', 'লাইভ সাপোর্ট', true],
            ['vouchers', 'Vouchers', 'ভাউচার', true],
            ['leaderboard', 'Leaderboards', 'লিডারবোর্ড', true],
            ['practice_mode', 'Practice mode', 'অনুশীলন মোড', true],
            ['ai_import', 'AI question import', 'AI প্রশ্ন আমদানি', false],
            ['contact_form', 'Contact form', 'যোগাযোগ ফর্ম', true],
            ['question_bank', 'Question bank browse', 'প্রশ্ন ব্যাংক', true],
            ['email_verification_required', 'Require verified email', 'যাচাইকৃত ইমেইল বাধ্যতামূলক', false],
        ];
        foreach ($flags as [$key, $en, $bn, $enabled]) {
            DB::table('feature_flags')->insertOrIgnore([
                'key' => $key, 'name_en' => $en, 'name_bn' => $bn,
                'is_enabled' => $enabled, 'is_public' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        $templates = [
            ['welcome', 'Welcome', 'স্বাগতম', 'Welcome to {{site_name}}', '{{site_name}}-এ স্বাগতম',
                "Hello {{name}},\n\nWelcome to {{site_name}}. Start practising today.\n", "হ্যালো {{name}},\n\n{{site_name}}-এ স্বাগতম। আজই অনুশীলন শুরু করুন।\n"],
            ['email_verification', 'Email verification', 'ইমেইল যাচাই', 'Verify your email — {{site_name}}', 'ইমেইল যাচাই করুন — {{site_name}}',
                "Hello {{name}},\n\nVerify your email within 24 hours:\n{{link}}\n\nIf you did not register, ignore this email.\n",
                "হ্যালো {{name}},\n\n২৪ ঘণ্টার মধ্যে ইমেইল যাচাই করুন:\n{{link}}\n"],
            ['password_reset', 'Password reset', 'পাসওয়ার্ড রিসেট', 'Password reset — {{site_name}}', 'পাসওয়ার্ড রিসেট — {{site_name}}',
                "Hello {{name}},\n\nReset your password within 60 minutes:\n{{link}}\n\nIf you did not request this, ignore this email.\n",
                "হ্যালো {{name}},\n\n৬০ মিনিটের মধ্যে পাসওয়ার্ড রিসেট করুন:\n{{link}}\n"],
            ['contact_reply', 'Contact reply', 'যোগাযোগের উত্তর', 'Re: {{subject}}', 'Re: {{subject}}',
                "Hello {{name}},\n\n{{body}}\n\n— {{site_name}} support\n", "হ্যালো {{name}},\n\n{{body}}\n\n— {{site_name}} সাপোর্ট\n"],
            ['subscription_activated', 'Subscription activated', 'সাবস্ক্রিপশন চালু', 'Your subscription is active — {{site_name}}', 'সাবস্ক্রিপশন চালু হয়েছে — {{site_name}}',
                "Hello {{name}},\n\nYour subscription is active until {{expires_at}}.\n", "হ্যালো {{name}},\n\nআপনার সাবস্ক্রিপশন {{expires_at}} পর্যন্ত সক্রিয়।\n"],
            ['subscription_expiring', 'Subscription expiring', 'সাবস্ক্রিপশন শেষ হচ্ছে', 'Your subscription expires soon — {{site_name}}', 'সাবস্ক্রিপশন শীঘ্রই শেষ হচ্ছে — {{site_name}}',
                "Hello {{name}},\n\nYour subscription expires on {{expires_at}}. Renew to keep access.\n", "হ্যালো {{name}},\n\nআপনার সাবস্ক্রিপশন {{expires_at}}-এ শেষ হবে।\n"],
        ];
        foreach ($templates as [$key, $nameEn, $nameBn, $subjectEn, $subjectBn, $bodyEn, $bodyBn]) {
            DB::table('email_templates')->insertOrIgnore([
                'key' => $key, 'name_en' => $nameEn, 'name_bn' => $nameBn,
                'subject_en' => $subjectEn, 'subject_bn' => $subjectBn,
                'body_en' => $bodyEn, 'body_bn' => $bodyBn, 'is_active' => true,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ([
            ['terms', 'Terms of Service', 'সেবার শর্তাবলি',
                "By using Porikkhar Hall you agree to use the platform for your own exam preparation, keep your account credentials private, and accept that paid access is granted after payment verification. Admins may suspend accounts that abuse the platform.",
                'পরীক্ষার হল ব্যবহার করে আপনি নিজের প্রস্তুতির জন্য প্ল্যাটফর্ম ব্যবহার, অ্যাকাউন্টের তথ্য গোপন রাখা এবং পেমেন্ট যাচাইয়ের পর পেইড অ্যাক্সেস পাওয়ার শর্তে সম্মত হচ্ছেন।'],
            ['privacy', 'Privacy Policy', 'গোপনীয়তা নীতি',
                'We store your account details, exam attempts and payment references to run the service. We never sell personal data. Contact support to export or delete your data.',
                'সেবা চালানোর জন্য আমরা আপনার অ্যাকাউন্ট, পরীক্ষার প্রচেষ্টা ও পেমেন্টের তথ্য সংরক্ষণ করি। আমরা ব্যক্তিগত তথ্য বিক্রি করি না।'],
            ['refund', 'Refund Policy', 'রিফান্ড নীতি',
                'If a payment was verified in error or access was not granted, contact support within 7 days for a refund review.',
                'ভুলভাবে পেমেন্ট যাচাই হলে বা অ্যাক্সেস না পেলে ৭ দিনের মধ্যে সাপোর্টে যোগাযোগ করুন।'],
        ] as [$kind, $titleEn, $titleBn, $bodyEn, $bodyBn]) {
            DB::table('policies')->insertOrIgnore([
                'kind' => $kind, 'version' => 1, 'title_en' => $titleEn, 'title_bn' => $titleBn,
                'body_en' => $bodyEn, 'body_bn' => $bodyBn, 'status' => 'published',
                'requires_acceptance' => false, 'published_at' => $now,
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }

        foreach ([
            ['landing.hero', 'landing', 'Prepare smarter, score higher', 'স্মার্ট প্রস্তুতি, বেশি নম্বর',
                'MCQ practice for school, admission, ICAB and ICMAB — in Bangla and English.',
                'স্কুল, ভর্তি, ICAB ও ICMAB-এর জন্য বাংলা ও ইংরেজিতে MCQ অনুশীলন।', 0],
            ['landing.features', 'landing', 'Why Porikkhar Hall', 'কেন পরীক্ষার হল',
                'Timed exams, instant results, wrong-question review and leaderboards.',
                'সময়ভিত্তিক পরীক্ষা, তাৎক্ষণিক ফল, ভুল প্রশ্ন রিভিউ ও লিডারবোর্ড।', 1],
            ['landing.faq', 'landing', 'Frequently asked questions', 'সাধারণ প্রশ্ন',
                'Free levels need no payment. Paid plans unlock every question in a level.',
                'ফ্রি লেভেলে পেমেন্ট লাগে না। পেইড প্ল্যানে লেভেলের সব প্রশ্ন খুলে যায়।', 2],
            ['footer.about', 'footer', 'About', 'সম্পর্কে',
                'Porikkhar Hall — MCQ exam practice for Bangladesh.',
                'পরীক্ষার হল — বাংলাদেশের জন্য MCQ পরীক্ষা অনুশীলন।', 3],
        ] as [$key, $section, $titleEn, $titleBn, $bodyEn, $bodyBn, $sort]) {
            DB::table('content_blocks')->insertOrIgnore([
                'key' => $key, 'section' => $section, 'title_en' => $titleEn, 'title_bn' => $titleBn,
                'body_en' => $bodyEn, 'body_bn' => $bodyBn, 'sort_order' => $sort,
                'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        foreach ([
            'announcement_dismissals', 'canned_replies', 'import_batches', 'backups',
            'hijack_reports', 'ip_restrictions', 'login_attempts', 'security_events',
            'content_blocks', 'feature_flags', 'email_verification_tokens', 'email_logs',
            'email_templates', 'policy_acceptances', 'policies', 'contact_messages',
        ] as $table) {
            Schema::dropIfExists($table);
        }

        $drop = function (string $table, array $columns): void {
            foreach ($columns as $column) {
                if (Schema::hasColumn($table, $column)) {
                    Schema::table($table, fn (Blueprint $t) => $t->dropColumn($column));
                }
            }
        };
        // FK columns first (dropConstrainedForeignId where the FK exists).
        foreach ([
            ['payments', 'attachment_id'], ['questions', 'image_attachment_id'],
            ['exam_attempts', 'invalidated_by'],
        ] as [$table, $column]) {
            if (Schema::hasColumn($table, $column)) {
                Schema::table($table, fn (Blueprint $t) => $t->dropConstrainedForeignId($column));
            }
        }
        $drop('users', ['admin_notes', 'ban_reason', 'restricted_until']);
        $drop('payments', ['sender_name', 'sender_number', 'bank_name', 'admin_note']);
        $drop('questions', ['source', 'tags']);
        $drop('vouchers', ['min_order_amount', 'max_discount_amount', 'allowed_email']);
        $drop('subscriptions', ['note', 'cancelled_reason']);
        $drop('announcements', ['display_type', 'is_important']);
        $drop('support_conversations', ['internal_note']);
        $drop('support_messages', ['read_at']);
        $drop('exam_attempts', ['invalidated_at', 'invalidation_reason']);
        $drop('audit_logs', ['user_agent']);
    }
};
