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
     * Re-running the seeder with those vars resets the root password.
     */
    private function seedRootUser(): void
    {
        $email = env('SEED_ROOT_EMAIL');
        $password = env('SEED_ROOT_PASSWORD');

        if (! $email || ! $password) {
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
