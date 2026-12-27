<?php
namespace Tests\Feature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\Support\PorikkharFixtures;
use Tests\TestCase;
class ChatBroadcastTest extends TestCase {
    use PorikkharFixtures, RefreshDatabase;
    protected function setUp(): void { parent::setUp(); $this->clearIntegrationConfig(); }
    protected function tearDown(): void { $this->restoreIntegrationEnv(); parent::tearDown(); }
    private function configureRelay(): void {
        config(['services.chat.relay_url'=>'https://chat.example.test',
            'services.chat.internal_secret'=>'internal-secret-for-tests',
            'services.chat.token_secret'=>'token-secret-for-tests']);
    }
    public function test_student_message_broadcasts_signed_to_room_and_inbox(): void {
        $this->configureRelay();
        Http::fake(['chat.example.test/*'=>Http::response(['ok'=>true],200)]);
        $user=$this->makeUser();
        $created=$this->actingAs($user)->postJson('/api/support/conversations',
            ['subject'=>'Help needed','body'=>'Exam is blank']);
        $created->assertCreated();
        $cid=$created->json('conversation.id');
        Http::assertSentCount(2); // room + inbox
        Http::assertSent(function (HttpRequest $req) use ($cid) {
            if (!str_contains($req->url(),"/internal/broadcast/{$cid}")) return false;
            $ts=$req->header('X-PH-Timestamp')[0] ?? null;
            $sig=$req->header('X-PH-Signature')[0] ?? null;
            $expected=rtrim(strtr(base64_encode(hash_hmac('sha256',$ts.'.'.$req->body(),'internal-secret-for-tests',true)),'+/','-_'),'=');
            $event=json_decode($req->body(),true);
            return $sig===$expected && abs(time()-(int)$ts)<60
                && $event['type']==='message.created' && $event['conversationId']===(string)$cid
                && $event['message']['senderRole']==='student' && !empty($event['message']['id']);
        });
        Http::assertSent(fn(HttpRequest $req)=>str_contains($req->url(),'/internal/broadcast/inbox')
            && (json_decode($req->body(),true)['type']??null)==='inbox.new_message');
    }
    public function test_broadcast_failure_never_fails_send(): void {
        $this->configureRelay();
        Http::fake(['chat.example.test/*'=>Http::response('boom',500)]);
        $user=$this->makeUser();
        $this->actingAs($user)->postJson('/api/support/conversations',
            ['subject'=>'Help','body'=>'hello'])->assertCreated();
        // Connection exception path also tolerated.
        Http::fake(fn()=>throw new \Illuminate\Http\Client\ConnectionException('down'));
        $cid=\App\Models\SupportConversation::first()->id;
        $this->actingAs($user)->postJson("/api/support/conversations/{$cid}/messages",['body'=>'again'])
            ->assertCreated();
        $this->assertDatabaseCount('support_messages',2);
    }
    public function test_unconfigured_relay_is_noop_and_staff_reply_skips_inbox(): void {
        Http::fake();
        $user=$this->makeUser();
        $cid=$this->actingAs($user)->postJson('/api/support/conversations',
            ['subject'=>'Help','body'=>'hi'])->assertCreated()->json('conversation.id');
        Http::assertNothingSent();
        $this->configureRelay();
        Http::fake(['chat.example.test/*'=>Http::response(['ok'=>true],200)]);
        $staff=$this->makeUser('admin'); $this->grant($staff,'manage_support');
        $this->actingAs($staff)->postJson("/api/support/conversations/{$cid}/messages",['body'=>'fixed'])
            ->assertCreated();
        Http::assertSentCount(1); // room only, no inbox for staff
        Http::assertSent(fn(HttpRequest $req)=>(json_decode($req->body(),true)['message']['senderRole']??null)==='staff');
    }
}
