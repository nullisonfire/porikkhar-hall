<?php

namespace Tests\Feature;

use App\Models\Attachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class AvatarUrlTest extends TestCase
{
    use PorikkharFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearIntegrationConfig();
    }

    protected function tearDown(): void
    {
        $this->restoreIntegrationEnv();
        parent::tearDown();
    }

    private function attachment($user, string $purpose, string $status): Attachment
    {
        return Attachment::create([
            'user_id' => $user->id, 'purpose' => $purpose,
            'r2_key' => $purpose.'/'.$user->id.'/abc def-'.uniqid().'.jpg',
            'content_type' => 'image/jpeg', 'size_bytes' => 123,
            'status' => $status, 'original_name' => 'a.jpg',
        ]);
    }

    public function test_verified_avatar_uses_public_url_when_configured(): void
    {
        config(['services.r2.public_url' => 'https://cdn.example.com/']);
        $user = $this->makeUser();
        $att = $this->attachment($user, 'avatar', 'verified');
        $user->forceFill(['avatar_attachment_id' => $att->id])->save();

        $this->actingAs($user)->getJson('/api/auth/me')
            ->assertOk()
            ->assertJsonPath('user.avatar_url',
                'https://cdn.example.com/'.str_replace(' ', '%20', $att->r2_key));
    }

    public function test_verified_avatar_signed_url_when_no_public_url(): void
    {
        $this->setEnvVars([
            'R2_ACCOUNT_ID' => 'fakeaccount123', 'R2_ACCESS_KEY_ID' => 'fake-key',
            'R2_SECRET_ACCESS_KEY' => 'fake-secret', 'R2_BUCKET' => 'porikkhar-test',
        ]);
        config(['services.r2.public_url' => null]);
        $user = $this->makeUser();
        $att = $this->attachment($user, 'avatar', 'verified');
        $user->forceFill(['avatar_attachment_id' => $att->id])->save();

        $url = $this->actingAs($user)->getJson('/api/auth/me')
            ->assertOk()->json('user.avatar_url');
        $this->assertIsString($url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
        $this->assertStringNotContainsString('fake-secret', $url);
    }

    public function test_unverified_avatar_and_private_purposes_have_no_url(): void
    {
        config(['services.r2.public_url' => 'https://cdn.example.com']);
        $user = $this->makeUser();
        $pending = $this->attachment($user, 'avatar', 'pending');
        $user->forceFill(['avatar_attachment_id' => $pending->id])->save();
        $this->actingAs($user)->getJson('/api/auth/me')
            ->assertOk()->assertJsonPath('user.avatar_url', null);

        foreach (['payment_receipt', 'support', 'question_image', 'branding'] as $purpose) {
            $this->assertNull($this->attachment($user, $purpose, 'verified')->displayUrl(), $purpose);
        }
    }

    public function test_profile_patch_only_accepts_verified_own_avatar(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser();
        $pending = $this->attachment($user, 'avatar', 'pending');
        $foreign = $this->attachment($other, 'avatar', 'verified');
        $receipt = $this->attachment($user, 'payment_receipt', 'verified');

        foreach ([$pending->id, $foreign->id, $receipt->id] as $id) {
            $this->actingAs($user)->patchJson('/api/profile', ['avatar_attachment_id' => $id])
                ->assertStatus(404);
        }
        $good = $this->attachment($user, 'avatar', 'verified');
        config(['services.r2.public_url' => 'https://cdn.example.com']);
        $this->actingAs($user)->patchJson('/api/profile', ['avatar_attachment_id' => $good->id])
            ->assertOk()->assertJsonPath('user.avatar_attachment_id', $good->id)
            ->assertJsonPath('user.avatar_url',
                'https://cdn.example.com/'.str_replace(' ', '%20', $good->r2_key));
    }
}
