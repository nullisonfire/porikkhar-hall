<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;

class SupportTest extends TestCase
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

    public function test_create_conversation_message_and_poll_with_since_id(): void
    {
        $user = $this->makeUser();

        $created = $this->actingAs($user)->postJson('/api/support/conversations', [
            'subject' => 'Cannot start exam',
            'body' => 'The exam page is blank.',
        ]);
        $created->assertCreated()->assertJsonPath('conversation.status', 'open');
        $conversationId = $created->json('conversation.id');

        $show = $this->actingAs($user)->getJson("/api/support/conversations/{$conversationId}");
        $show->assertOk();
        $this->assertCount(1, $show->json('messages'));
        $firstMessageId = $show->json('messages.0.id');

        $second = $this->actingAs($user)->postJson(
            "/api/support/conversations/{$conversationId}/messages",
            ['body' => 'It happens on my phone too.'],
        );
        $second->assertCreated();
        $secondMessageId = $second->json('message.id');

        // Polling cursor returns only newer messages.
        $poll = $this->actingAs($user)->getJson(
            "/api/support/conversations/{$conversationId}/messages?since_id={$firstMessageId}",
        );
        $poll->assertOk()->assertJsonPath('meta.last_id', $secondMessageId);
        $this->assertSame([$secondMessageId], collect($poll->json('data'))->pluck('id')->all());

        $empty = $this->actingAs($user)->getJson(
            "/api/support/conversations/{$conversationId}/messages?since_id={$secondMessageId}",
        );
        $empty->assertOk();
        $this->assertSame([], $empty->json('data'));
    }

    public function test_other_student_cannot_access_conversation_idor_404(): void
    {
        $owner = $this->makeUser();
        $other = $this->makeUser();

        $conversationId = $this->actingAs($owner)->postJson('/api/support/conversations', [
            'subject' => 'Private issue',
            'body' => 'Secret details',
        ])->assertCreated()->json('conversation.id');

        $this->assertErrorEnvelope(
            $this->actingAs($other)->getJson("/api/support/conversations/{$conversationId}"),
            404, 'conversation_not_found',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($other)->getJson("/api/support/conversations/{$conversationId}/messages"),
            404, 'conversation_not_found',
        );
        $this->assertErrorEnvelope(
            $this->actingAs($other)->postJson("/api/support/conversations/{$conversationId}/messages", [
                'body' => 'Intruding',
            ]),
            404, 'conversation_not_found',
        );

        // And it does not show up in the other student's list.
        $list = $this->actingAs($other)->getJson('/api/support/conversations');
        $list->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_manage_support_admin_can_read_and_reply(): void
    {
        $student = $this->makeUser();
        $admin = $this->makeUser('admin');
        $this->grant($admin, 'manage_support');

        $conversationId = $this->actingAs($student)->postJson('/api/support/conversations', [
            'subject' => 'Payment problem',
            'body' => 'I paid but no subscription.',
        ])->assertCreated()->json('conversation.id');

        $show = $this->actingAs($admin)->getJson("/api/support/conversations/{$conversationId}");
        $show->assertOk()->assertJsonPath('conversation.user.id', $student->id);
        $this->assertCount(1, $show->json('messages'));

        $reply = $this->actingAs($admin)->postJson(
            "/api/support/conversations/{$conversationId}/messages",
            ['body' => 'We are checking your payment now.'],
        );
        $reply->assertCreated()->assertJsonPath('message.sender_id', $admin->id);

        // Student sees the staff reply when polling.
        $poll = $this->actingAs($student)->getJson(
            "/api/support/conversations/{$conversationId}/messages?since_id=0",
        );
        $poll->assertOk();
        $bodies = collect($poll->json('data'))->pluck('body')->all();
        $this->assertContains('We are checking your payment now.', $bodies);

        // "My conversations" is caller-scoped even for staff (privacy);
        // other users' threads need explicit scope=all.
        $mine = $this->actingAs($admin)->getJson('/api/support/conversations');
        $mine->assertOk();
        $this->assertNotContains(
            $conversationId,
            collect($mine->json('data'))->pluck('id')->all(),
        );
        $list = $this->actingAs($admin)->getJson('/api/support/conversations?scope=all');
        $list->assertOk();
        $this->assertContains(
            $conversationId,
            collect($list->json('data'))->pluck('id')->all(),
        );
    }

    public function test_chat_token_501_when_unset_and_verifiable_hmac_when_configured(): void
    {
        $user = $this->makeUser();
        $conversationId = $this->actingAs($user)->postJson('/api/support/conversations', [
            'subject' => 'Live chat please',
            'body' => 'Hello',
        ])->assertCreated()->json('conversation.id');

        $this->assertErrorEnvelope(
            $this->actingAs($user)->postJson('/api/support/chat-token', [
                'conversation_id' => $conversationId,
            ]),
            501, 'chat_not_configured',
        );

        $secret = 'test-chat-relay-secret-'.uniqid();
        $this->setEnvVars(['CHAT_RELAY_SECRET' => $secret]);

        $response = $this->actingAs($user)->postJson('/api/support/chat-token', [
            'conversation_id' => $conversationId,
        ]);
        $response->assertOk()->assertJsonPath('conversation_id', $conversationId);
        $token = $response->json('token');
        $this->assertIsString($token);
        $this->assertStringNotContainsString($secret, $response->getContent());

        // Relay format (cloudflare/src/token.ts):
        // v1.<base64url(claims)>.<base64url(HMAC over "v1.<claims>")>
        [$version, $encodedPayload, $encodedSignature] = explode('.', $token, 3);
        $this->assertSame('v1', $version);
        $expected = rtrim(strtr(base64_encode(
            hash_hmac('sha256', "v1.{$encodedPayload}", $secret, true),
        ), '+/', '-_'), '=');
        $this->assertTrue(hash_equals($expected, $encodedSignature));

        $payload = json_decode(base64_decode(strtr($encodedPayload, '-_', '+/')), true);
        $this->assertSame('support-chat', $payload['typ']);
        $this->assertSame((string) $user->id, $payload['sub']);
        $this->assertSame((string) $conversationId, $payload['cid']);
        $this->assertSame('student', $payload['role']);
        $this->assertGreaterThan($payload['iat'], $payload['exp']);
        $this->assertLessThanOrEqual(900, $payload['exp'] - $payload['iat']);
        $this->assertNull($response->json('websocket_url'));
    }
}
