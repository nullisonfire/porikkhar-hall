<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class PermissionSeeder extends Seeder
{
    /** @var array<string, string> permission key => Bangla name */
    private array $permissions = [
        'manage_tracks' => 'ট্র্যাক ব্যবস্থাপনা',
        'manage_levels' => 'লেভেল ব্যবস্থাপনা',
        'manage_subjects' => 'বিষয় ব্যবস্থাপনা',
        'manage_chapters' => 'অধ্যায় ব্যবস্থাপনা',
        'manage_questions' => 'প্রশ্ন ব্যবস্থাপনা',
        'import_questions' => 'প্রশ্ন আমদানি',
        'manage_exams' => 'পরীক্ষা ব্যবস্থাপনা',
        'view_results' => 'ফলাফল দেখা',
        'manage_results' => 'ফলাফল ব্যবস্থাপনা',
        'manage_students' => 'শিক্ষার্থী ব্যবস্থাপনা',
        'manage_admins' => 'অ্যাডমিন ব্যবস্থাপনা',
        'manage_permissions' => 'অনুমতি ব্যবস্থাপনা',
        'manage_plans' => 'প্ল্যান ব্যবস্থাপনা',
        'view_orders' => 'অর্ডার দেখা',
        'approve_payments' => 'পেমেন্ট অনুমোদন',
        'reject_payments' => 'পেমেন্ট প্রত্যাখ্যান',
        'manage_vouchers' => 'ভাউচার ব্যবস্থাপনা',
        'manage_announcements' => 'ঘোষণা ব্যবস্থাপনা',
        'manage_support' => 'সাপোর্ট ব্যবস্থাপনা',
        'view_analytics' => 'বিশ্লেষণ দেখা',
        'manage_settings' => 'সেটিংস ব্যবস্থাপনা',
        'manage_policies' => 'নীতিমালা ব্যবস্থাপনা',
        'view_audit_logs' => 'অডিট লগ দেখা',
        'manage_backups' => 'ব্যাকআপ ব্যবস্থাপনা',
        'manage_email' => 'ইমেইল ব্যবস্থাপনা',
        'manage_reports' => 'রিপোর্ট ব্যবস্থাপনা',
        'manage_subscriptions' => 'সাবস্ক্রিপশন ব্যবস্থাপনা',
        'manage_payment_accounts' => 'পেমেন্ট অ্যাকাউন্ট ব্যবস্থাপনা',
        'manage_maintenance' => 'রক্ষণাবেক্ষণ ব্যবস্থাপনা',
        'manage_security' => 'নিরাপত্তা ব্যবস্থাপনা',
        'manage_content' => 'কনটেন্ট ব্যবস্থাপনা',
    ];

    public function run(): void
    {
        foreach ($this->permissions as $key => $nameBn) {
            Permission::query()->updateOrCreate(
                ['key' => $key],
                [
                    'name_en' => Str::headline(str_replace('_', ' ', $key)),
                    'name_bn' => $nameBn,
                ]
            );
        }

        // Root bypasses grants in hasPermission(), but keep every
        // root's grant rows complete/visible too (all 31, incl.
        // manage_results) so permission UIs never show root as
        // partially granted. Idempotent: syncWithoutDetaching on
        // re-run adds nothing. (Demoting root to admin resets grants
        // to the default preset in AdminOpsController::usersUpdate,
        // so these rows never become a silent full_admin.)
        $permissionIds = Permission::query()
            ->whereIn('key', array_keys($this->permissions))
            ->pluck('id')
            ->all();
        User::query()->where('role', 'root')->each(
            fn (User $root) => $root->permissions()->syncWithoutDetaching($permissionIds)
        );
    }
}
