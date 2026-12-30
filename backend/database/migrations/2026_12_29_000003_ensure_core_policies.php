<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Guarantee the three core policies (terms/privacy/refund) exist as
 * published rows, so the acceptance modal always has all three tabs
 * and GET /policies/refund never 404s. Only missing kinds are
 * inserted (consent-required, matching the live configuration);
 * existing rows — including admin-edited content/versions — are
 * never touched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('policies')) {
            return;
        }
        $now = now()->toDateTimeString();
        $defaults = [
            ['terms', 'Terms of Service', 'সেবার শর্তাবলি',
                'By using Porikkhar Hall you agree to use the platform for your own exam preparation, keep your account credentials private, and accept that paid access is granted after payment verification. Admins may suspend accounts that abuse the platform.',
                'পরীক্ষার হল ব্যবহার করে আপনি নিজের প্রস্তুতির জন্য প্ল্যাটফর্ম ব্যবহার, অ্যাকাউন্টের তথ্য গোপন রাখা এবং পেমেন্ট যাচাইয়ের পর পেইড অ্যাক্সেস পাওয়ার শর্তে সম্মত হচ্ছেন।'],
            ['privacy', 'Privacy Policy', 'গোপনীয়তা নীতি',
                'We store your account details, exam attempts and payment references to run the service. We never sell personal data. Contact support to export or delete your data.',
                'সেবা চালানোর জন্য আমরা আপনার অ্যাকাউন্ট, পরীক্ষার প্রচেষ্টা ও পেমেন্টের তথ্য সংরক্ষণ করি। আমরা ব্যক্তিগত তথ্য বিক্রি করি না।'],
            ['refund', 'Refund Policy', 'রিফান্ড নীতি',
                'If a payment was verified in error or access was not granted, contact support within 7 days for a refund review.',
                'ভুলভাবে পেমেন্ট যাচাই হলে বা অ্যাক্সেস না পেলে ৭ দিনের মধ্যে সাপোর্টে যোগাযোগ করুন।'],
        ];
        foreach ($defaults as [$kind, $titleEn, $titleBn, $bodyEn, $bodyBn]) {
            if (DB::table('policies')->where('kind', $kind)->exists()) {
                continue;
            }
            DB::table('policies')->insert([
                'kind' => $kind, 'version' => 1,
                'title_en' => $titleEn, 'title_bn' => $titleBn,
                'body_en' => $bodyEn, 'body_bn' => $bodyBn,
                'status' => 'published', 'requires_acceptance' => true,
                'published_at' => $now, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        // Content rows are not removed on rollback.
    }
};
