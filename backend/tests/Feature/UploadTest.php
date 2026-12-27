<?php

namespace Tests\Feature;

use App\Models\Attachment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class UploadTest extends TestCase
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

    public function test_presign_returns_501_when_r2_unconfigured(): void
    {
        $user = $this->makeUser();

        $this->assertErrorEnvelope($this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'support',
            'content_type' => 'image/png',
            'size_bytes' => 1024,
            'original_name' => 'screenshot.png',
        ]), 501, 'storage_not_configured');

        $this->assertSame(0, Attachment::count());
    }

    public function test_presign_rejects_bad_content_type_and_oversize(): void
    {
        $user = $this->makeUser();

        $badType = $this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'avatar',
            'content_type' => 'application/x-msdownload',
            'size_bytes' => 1024,
        ]);
        $this->assertErrorEnvelope($badType, 422, 'validation_failed');
        $this->assertArrayHasKey('content_type', $badType->json('error.errors'));

        $oversize = $this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'avatar',
            'content_type' => 'image/png',
            'size_bytes' => 3 * 1024 * 1024, // avatar cap is 2 MB
        ]);
        $this->assertErrorEnvelope($oversize, 422, 'validation_failed');
        $this->assertArrayHasKey('size_bytes', $oversize->json('error.errors'));

        $this->assertSame(0, Attachment::count());
    }

    public function test_presign_with_fake_r2_config_returns_signed_url_and_pending_attachment(): void
    {
        $secret = 'fake-r2-secret-'.uniqid();
        $this->setEnvVars([
            'R2_ACCOUNT_ID' => 'fakeaccount123',
            'R2_ACCESS_KEY_ID' => 'fake-access-key',
            'R2_SECRET_ACCESS_KEY' => $secret,
            'R2_BUCKET' => 'porikkhar-test',
        ]);
        $user = $this->makeUser();

        $response = $this->actingAs($user)->postJson('/api/uploads/presign', [
            'purpose' => 'support',
            'content_type' => 'image/png',
            'size_bytes' => 2048,
            'original_name' => 'screenshot.png',
        ]);

        $response->assertCreated()
            ->assertJsonPath('attachment.status', 'pending')
            ->assertJsonPath('attachment.purpose', 'support')
            ->assertJsonPath('upload.method', 'PUT');

        $url = $response->json('upload.url');
        $this->assertIsString($url);
        $this->assertStringContainsString('X-Amz-Signature=', $url);
        $this->assertStringContainsString('fakeaccount123.r2.cloudflarestorage.com', $url);
        $this->assertStringContainsString('/porikkhar-test/support/'.$user->id.'/', $url);
        $this->assertSame($url, $response->json('upload_url'));
        // The R2 secret must never appear in the response.
        $this->assertStringNotContainsString($secret, $response->getContent());

        $attachment = Attachment::find($response->json('attachment.id'));
        $this->assertNotNull($attachment);
        $this->assertSame('pending', $attachment->status);
        $this->assertSame($user->id, $attachment->user_id);
        $this->assertStringStartsWith('support/'.$user->id.'/', $attachment->r2_key);
    }
}
