<?php
namespace App\Services;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;
/**
 * Laravel -> Cloudflare Durable Object relay broadcast (persist-first).
 * Contract: cloudflare/README.md §1.1/§1.3. Failure NEVER fails the send:
 * clients recover via polling. Config-gated: no relay URL or no internal
 * secret => no-op. Secrets are distinct: CHAT_TOKEN_SECRET mints connect
 * tokens, CHAT_INTERNAL_SECRET signs these server-to-server calls.
 */
class ChatBroadcaster {
    public function messageCreated(SupportConversation $conversation, SupportMessage $message, string $senderRole): void {
        $event = [
            'type' => 'message.created',
            'conversationId' => (string) $conversation->id,
            'message' => [
                'id' => (int) $message->id,
                'senderId' => (int) $message->sender_id,
                'senderRole' => $senderRole,
                'body' => (string) $message->body,
                'attachmentId' => $message->attachment_id !== null ? (int) $message->attachment_id : null,
                'createdAt' => $message->created_at?->toIso8601String(),
            ],
        ];
        $this->post((string) $conversation->id, $event);
        if ($senderRole === 'student') {
            $inbox = $event; $inbox['type'] = 'inbox.new_message';
            $this->post('inbox', $inbox);
        }
    }
    public function conversationEvent(SupportConversation $conversation, string $type): void {
        $this->post((string) $conversation->id, [
            'type' => $type,
            'conversationId' => (string) $conversation->id,
            'status' => $conversation->status,
            'assignedTo' => $conversation->assigned_to !== null ? (int) $conversation->assigned_to : null,
        ]);
    }
    /** @param array<string,mixed> $event */
    public function post(string $room, array $event): bool {
        $base = config('services.chat.relay_url') ?: env('CHAT_RELAY_URL');
        $secret = config('services.chat.internal_secret') ?: env('CHAT_INTERNAL_SECRET');
        if (!is_string($base) || trim($base) === '' || !is_string($secret) || trim($secret) === '') {
            return false; // polling-only mode
        }
        try {
            $body = json_encode($event, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $timestamp = (string) time();
            $signature = self::base64UrlEncode(hash_hmac('sha256', $timestamp.'.'.$body, $secret, true));
            $response = Http::timeout(3)
                ->withHeaders([
                    'X-PH-Timestamp' => $timestamp,
                    'X-PH-Signature' => $signature,
                    'Content-Type' => 'application/json',
                ])
                ->withBody($body, 'application/json')
                ->post(rtrim(trim($base), '/').'/internal/broadcast/'.rawurlencode($room));
            if ($response->failed()) {
                Log::warning('chat broadcast failed', ['room'=>$room,'status'=>$response->status()]);
                return false;
            }
            return true;
        } catch (Throwable $e) {
            Log::warning('chat broadcast error', ['room'=>$room,'error'=>$e->getMessage()]);
            return false;
        }
    }
    public static function base64UrlEncode(string $v): string {
        return rtrim(strtr(base64_encode($v), '+/', '-_'), '=');
    }
}
