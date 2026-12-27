<?php

namespace Tests\Feature;

use Database\Seeders\PermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class RbacTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
        $this->seed(PermissionSeeder::class);
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    public function test_student_and_ungranted_admin_are_denied_admin_endpoints(): void
    {
        $student = $this->makeUser('student');
        $this->assertErrorEnvelope(
            $this->actingAs($student)->getJson('/api/admin/tracks'),
            403,
            'forbidden',
        );

        $admin = $this->makeUser('admin'); // no grants
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->getJson('/api/admin/tracks'),
            403,
            'forbidden',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->postJson('/api/admin/tracks', [
                'name_en' => 'Nope', 'slug' => 'nope-'.Str::lower(Str::random(6)),
            ]),
            403,
            'forbidden',
        );
    }

    public function test_admin_with_grant_is_allowed_but_only_for_that_permission(): void
    {
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_tracks');

        $this->actingAs($admin)->getJson('/api/admin/tracks')->assertOk();

        $slug = 'granted-'.Str::lower(Str::random(8));
        $this->actingAs($admin)->postJson('/api/admin/tracks', [
            'name_en' => 'Granted Track',
            'name_bn' => 'ট্র্যাক',
            'slug' => $slug,
            'is_active' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('tracks', ['slug' => $slug]);

        // The grant does not bleed into other permissions.
        $this->assertErrorEnvelope(
            $this->actingAs($admin)->getJson('/api/admin/questions'),
            403,
            'forbidden',
        );
    }

    public function test_root_bypasses_permission_grants(): void
    {
        $root = $this->makeUser('root');

        $this->actingAs($root)->getJson('/api/admin/tracks')->assertOk();
        $this->actingAs($root)->getJson('/api/admin/questions')->assertOk();
        $this->actingAs($root)->getJson('/api/admin/orders')->assertOk();

        $slug = 'root-'.Str::lower(Str::random(8));
        $this->actingAs($root)->postJson('/api/admin/tracks', [
            'name_en' => 'Root Track',
            'slug' => $slug,
            'is_active' => true,
        ])->assertCreated();
        $this->assertDatabaseHas('tracks', ['slug' => $slug]);
    }
}
