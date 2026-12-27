<?php

namespace Tests\Unit;

use App\Services\R2Signer;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class R2SignerTest extends TestCase
{
    private string $secret = 'unit-test-r2-secret-do-not-leak';

    private function signer(): R2Signer
    {
        return new R2Signer(
            accessKeyId: 'test-access-key',
            secretAccessKey: $this->secret,
            bucket: 'porikkhar-test',
            accountId: 'fakeaccount123',
        );
    }

    public function test_presign_put_is_deterministic_and_does_not_leak_secret(): void
    {
        $now = new DateTimeImmutable('2026-12-27T12:00:00Z');
        $signer = $this->signer();

        $first = $signer->presignPut('support/1/abc.png', 'image/png', 600, $now);
        $second = $signer->presignPut('support/1/abc.png', 'image/png', 600, $now);

        $this->assertSame($first, $second, 'Same inputs + clock must give the same URL');
        $this->assertStringContainsString('X-Amz-Signature=', $first['url']);
        $this->assertStringContainsString('X-Amz-Algorithm=AWS4-HMAC-SHA256', $first['url']);
        $this->assertStringContainsString(
            'fakeaccount123.r2.cloudflarestorage.com/porikkhar-test/support/1/abc.png',
            $first['url'],
        );
        $this->assertSame(['Content-Type' => 'image/png'], $first['headers']);
        $this->assertSame(600, $first['expires_in']);

        $this->assertStringNotContainsString($this->secret, $first['url']);
        $this->assertStringNotContainsString($this->secret, json_encode($first['headers']));

        // Content-Type is signed: changing it changes the signature.
        $otherType = $signer->presignPut('support/1/abc.png', 'image/jpeg', 600, $now);
        $this->assertNotSame($first['url'], $otherType['url']);

        // A different secret produces a different signature.
        $otherSigner = new R2Signer('test-access-key', 'another-secret', 'porikkhar-test', 'fakeaccount123');
        $this->assertNotSame(
            $first['url'],
            $otherSigner->presignPut('support/1/abc.png', 'image/png', 600, $now)['url'],
        );
    }

    public function test_signed_head_is_deterministic_and_does_not_leak_secret(): void
    {
        $now = new DateTimeImmutable('2026-12-27T12:00:00Z');
        $signer = $this->signer();

        $first = $signer->signedHead('support/1/abc.png', $now);
        $second = $signer->signedHead('support/1/abc.png', $now);

        $this->assertSame($first, $second);
        $this->assertStringContainsString('AWS4-HMAC-SHA256', $first['headers']['Authorization']);
        $this->assertStringContainsString('Signature=', $first['headers']['Authorization']);
        $this->assertStringNotContainsString($this->secret, $first['url']);
        $this->assertStringNotContainsString($this->secret, json_encode($first['headers']));
    }
}
