<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            PermissionSeeder::class,
            CatalogSeeder::class,
        ]);

        $this->seedRootUser();
    }

    /**
     * Root user is created ONLY when SEED_ROOT_EMAIL and
     * SEED_ROOT_PASSWORD are set in the environment. No credentials
     * are hardcoded, and no vouchers are seeded.
     * Production requires SEED_ROOT_ALLOW=1 for the one-time bootstrap; remove SEED_ROOT_* afterwards.
     */
    private function seedRootUser(): void
    {
        $email = env('SEED_ROOT_EMAIL');
        $password = env('SEED_ROOT_PASSWORD');

        if (! $email || ! $password) {
            return;
        }

        // S-21: in production the seeder must never silently resurrect or
        // reset root. Require an explicit one-time allowance, a strong
        // password, and never promote an existing non-root account.
        if (app()->environment('production') && ! filter_var(env('SEED_ROOT_ALLOW', false), FILTER_VALIDATE_BOOLEAN)) {
            $this->command?->warn('SEED_ROOT_* ignored in production without SEED_ROOT_ALLOW=1.');

            return;
        }
        if (strlen((string) $password) < 12) {
            $this->command?->error('SEED_ROOT_PASSWORD must be at least 12 characters.');

            return;
        }
        $existing = User::query()->where('email', $email)->first();
        if ($existing !== null && $existing->role !== 'root') {
            $this->command?->error('SEED_ROOT_EMAIL belongs to a non-root account; refusing to promote.');

            return;
        }

        // forceFill: email_verified_at is deliberately not mass-assignable.
        $root = User::query()->firstOrNew(['email' => $email]);
        $root->forceFill([
            'name' => env('SEED_ROOT_NAME', 'Root Admin'),
            'password' => Hash::make($password),
            'role' => 'root',
            'status' => 'active',
            'locale' => 'bn',
            'email_verified_at' => now(),
        ])->save();
    }
}
