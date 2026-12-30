<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Attachment;
use App\Models\SupportConversation;
use App\Models\SupportMessage;
use App\Models\User;
use App\Services\ChatBroadcaster;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Support conversations with polling fallback and an HMAC chat-relay
 * token for the Cloudflare realtime relay.
 *
 * IDOR-safe: a conversation the caller neither owns nor may manage
 * (permission:manage_support) is indistinguishable from missing (404).
 */
class SupportController extends Controller
{
    public function __construct(private readonly ChatBroadcaster $chat) {}

    /** POST /support/conversations */
    public function storeConversation(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'subject' => ['required', 'string', 'min:3', 'max:255'],
            'body' => ['nullable', 'string', 'max:5000'],
            'message' => ['nullable', 'string', 'max:5000'],
            'attachment_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $body = $validated['body'] ?? $validated['message'] ?? null;
        $open = SupportConversation::query()->where('user_id', $request->user()->id)
            ->whereIn('status', ['open', 'pending'])->count();
        if ($open >= 5 && ! $this->canManage($request->user())) {
            throw new ApiException('too_many_open_conversations', 422,
                'You already have 5 open conversations. Please continue one of those.',
                'আপনার ইতিমধ্যে ৫টি খোলা কথোপকথন আছে। সেগুলোর একটিতে চালিয়ে যান।');
        }
        $attachment = $this->ownAttachment($request, $validated['attachment_id'] ?? null);

        $firstMessage = null;
        $conversation = DB::transaction(function () use ($request, $validated, $body, $attachment, &$firstMessage): SupportConversation {
            $conversation = SupportConversation::create([
                'user_id' => $request->user()->id,
                'subject' => trim($validated['subject']),
                'status' => 'open',
                'last_message_at' => ($body !== null && trim($body) !== '') || $attachment !== null ? now() : null,
            ]);

            if (($body !== null && trim($body) !== '') || $attachment !== null) {
                $firstMessage = SupportMessage::create([
                    'conversation_id' => $conversation->id,
                    'sender_id' => $request->user()->id,
                    'body' => $body !== null ? trim($body) : '',
                    'attachment_id' => $attachment?->id,
                ]);
                if ($attachment !== null && ! Attachment::claim(
                    (int) $attachment->id, (int) $request->user()->id, 'support',
                    'support_message:'.$firstMessage->id)) {
                    throw ValidationException::withMessages([
                        'attachment_id' => 'This attachment was already used.',
                    ]);
                }
            }

            return $conversation;
        });

        if ($firstMessage !== null) {
            $this->chat->messageCreated($conversation, $firstMessage, 'student');
        }

        return response()->json([
            'conversation' => $this->serializeConversation($conversation, $request->user()),
        ], 201);
    }

    /**
     * GET /support/conversations — "My conversations" is ALWAYS scoped
     * to the caller, staff included (QA privacy bug: a root/admin saw
     * other users' threads in their own list because manage_support
     * widened this endpoint). Staff see everyone's threads only via
     * the explicit ?scope=all (manage_support required; silently
     * downgraded to mine otherwise) or the admin inbox endpoint.
     */
    public function indexConversations(Request $request): JsonResponse
    {
        $request->validate([
            'status' => ['nullable', Rule::in(['open', 'pending', 'closed'])],
            'scope' => ['nullable', Rule::in(['mine', 'all'])],
        ]);

        $user = $request->user();
        $perPage = max(1, min((int) $request->query('per_page', 20), 50));
        $all = $request->query('scope') === 'all' && $this->canManage($user);

        $paginator = SupportConversation::query()
            ->when(! $all, fn ($q) => $q->where('user_id', $user->id))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderByRaw('last_message_at IS NULL, last_message_at DESC')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())
                ->map(fn (SupportConversation $conversation) => $this->serializeConversation($conversation, $user))
                ->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /** GET /support/conversations/{id} — owner or manage_support, else 404. */
    public function showConversation(Request $request, int $id): JsonResponse
    {
        $conversation = $this->accessibleConversation($request, $id);
        SupportMessage::query()->where('conversation_id', $conversation->id)
            ->where('sender_id', '!=', $request->user()->id)->whereNull('read_at')
            ->update(['read_at' => now()]);

        $messages = SupportMessage::query()
            ->where('conversation_id', $conversation->id)
            ->orderBy('id')
            ->limit(200)
            ->get();

        return response()->json([
            'conversation' => $this->serializeConversation($conversation, $request->user()),
            'messages' => $messages->map(fn (SupportMessage $m) => $this->serializeMessage($m))->all(),
        ]);
    }

    /** POST /support/conversations/{id}/messages */
    public function storeMessage(Request $request, int $id): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['nullable', 'string', 'max:5000'],
            'attachment_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $body = isset($validated['body']) ? trim($validated['body']) : '';
        if ($body === '' && empty($validated['attachment_id'])) {
            throw ValidationException::withMessages([
                'body' => 'A message body or an attachment is required.',
            ]);
        }

        $conversation = $this->accessibleConversation($request, $id);
        $user = $request->user();
        $isManager = $this->canManage($user) && (int) $conversation->user_id !== (int) $user->id;

        if ($conversation->status === 'closed') {
            throw new ApiException(
                'conversation_closed',
                422,
                'This conversation is closed. Please start a new one.',
                'এই কথোপকথন বন্ধ হয়ে গেছে। অনুগ্রহ করে নতুন একটি শুরু করুন।',
            );
        }

        $attachment = $this->ownAttachment($request, $validated['attachment_id'] ?? null);

        $message = DB::transaction(function () use ($conversation, $user, $body, $attachment, $isManager): SupportMessage {
            /** @var SupportConversation $locked */
            $locked = SupportConversation::query()->lockForUpdate()->findOrFail($conversation->id);
            if ($locked->status === 'closed') {
                throw new ApiException('conversation_closed', 422,
                    'This conversation is closed. Please start a new one.',
                    'এই কথোপকথন বন্ধ হয়ে গেছে। অনুগ্রহ করে নতুন একটি শুরু করুন।');
            }

            $message = SupportMessage::create([
                'conversation_id' => $locked->id,
                'sender_id' => $user->id,
                'body' => $body,
                'attachment_id' => $attachment?->id,
            ]);

            if ($attachment !== null && ! Attachment::claim(
                (int) $attachment->id, (int) $user->id, 'support',
                'support_message:'.$message->id)) {
                throw ValidationException::withMessages([
                    'attachment_id' => 'This attachment was already used.',
                ]);
            }
            $locked->forceFill([
                'last_message_at' => now(),
                // Student reply reopens; staff reply marks pending on student.
                'status' => $isManager ? 'pending' : 'open',
                'assigned_to' => $isManager && $locked->assigned_to === null
                    ? $user->id
                    : $locked->assigned_to,
            ])->save();

            return $message;
        });

        if ($isManager) {
            \App\Support\AuditLogger::log($request, 'support.staff_reply', SupportConversation::class, $conversation->id, []);
        }
        // Persist-first fan-out; failure only logs (polling recovers).
        $this->chat->messageCreated($conversation, $message, $isManager ? 'staff' : 'student');

        return response()->json(['message' => $this->serializeMessage($message)], 201);
    }

    /** GET /support/conversations/{id}/messages?since_id= — polling cursor. */
    public function indexMessages(Request $request, int $id): JsonResponse
    {
        $request->validate([
            'since_id' => ['nullable', 'integer', 'min:0'],
            'after_id' => ['nullable', 'integer', 'min:0'],
        ]);

        $conversation = $this->accessibleConversation($request, $id);
        // since_id is canonical; after_id accepted as a client alias.
        $sinceId = (int) ($request->query('since_id') ?? $request->query('after_id', 0));

        $messages = SupportMessage::query()
            ->where('conversation_id', $conversation->id)
            ->where('id', '>', $sinceId)
            ->orderBy('id')
            ->limit(100)
            ->get();

        // Polling an open thread counts as reading it (same as show),
        // so unread badges clear without a reload.
        SupportMessage::query()->where('conversation_id', $conversation->id)
            ->where('sender_id', '!=', $request->user()->id)->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json([
            'data' => $messages->map(fn (SupportMessage $m) => $this->serializeMessage($m))->all(),
            'meta' => [
                'conversation_id' => (int) $conversation->id,
                'status' => $conversation->status,
                'unread_count' => 0,
                'last_id' => $messages->isNotEmpty() ? (int) $messages->last()->id : $sinceId,
            ],
        ]);
    }

    /**
     * POST /support/chat-token {conversation_id}
     *
     * Issues a short-lived HMAC-SHA256 token for the Cloudflare chat
     * relay: v1.base64url(claims).base64url(signature), claims
     * {typ, sub, cid, role, iat, exp, jti} per cloudflare/src/token.ts.
     * The relay verifies with
     * the shared CHAT_TOKEN_SECRET (legacy CHAT_RELAY_SECRET fallback);
     * Laravel never exposes the secret.
     */
    public function chatToken(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'conversation_id' => ['required', 'integer', 'min:1'],
        ]);

        $conversation = $this->accessibleConversation($request, (int) $validated['conversation_id']);
        if ($conversation->status === 'closed') {
            throw new ApiException('conversation_closed', 422,
                'This conversation is closed.', 'এই কথোপকথন বন্ধ হয়ে গেছে।');
        }

        $secret = config('services.chat.token_secret') ?: config('services.chat.relay_secret') ?: env('CHAT_TOKEN_SECRET') ?: env('CHAT_RELAY_SECRET');
        if (! is_string($secret) || trim($secret) === '') {
            $secret = config('services.chat_relay.secret');
        }
        if (! is_string($secret) || trim($secret) === '') {
            throw new ApiException(
                'chat_not_configured',
                501,
                'Live chat is not configured yet. Please use messages here.',
                'লাইভ চ্যাট এখনো চালু হয়নি। অনুগ্রহ করে এখানে বার্তা পাঠান।',
            );
        }

        $user = $request->user();
        $now = time();
        $exp = $now + 300; // short-lived; relay must enforce single-use jti
        // Claims must match cloudflare/src/token.ts exactly:
        // v1.<base64url(claims)>.<base64url(HMAC over "v1.<claims>")>
        $payload = [
            'typ' => 'support-chat',
            'sub' => (string) $user->id,
            'cid' => (string) $conversation->id,
            'role' => ($this->canManage($user) && (int) $conversation->user_id !== (int) $user->id) ? 'staff' : 'student',
            'iat' => $now,
            'exp' => $exp,
            'jti' => bin2hex(random_bytes(16)),
        ];

        $signingInput = 'v1.'.self::base64UrlEncode(json_encode($payload, JSON_UNESCAPED_SLASHES));
        $signature = hash_hmac('sha256', $signingInput, $secret, true);
        $token = $signingInput.'.'.self::base64UrlEncode($signature);

        $relayUrl = config('services.chat.relay_url') ?: env('CHAT_RELAY_URL');
        $websocketUrl = null;
        if (is_string($relayUrl) && trim($relayUrl) !== '') {
            $base = rtrim(trim($relayUrl), '/');
            $base = preg_replace('#^https://#', 'wss://', $base);
            if (app()->environment('local', 'testing')) {
                $base = preg_replace('#^http://#', 'ws://', $base);
            } elseif (str_starts_with($base, 'http://') || str_starts_with($base, 'ws://')) {
                $base = preg_replace('#^(http|ws)://#', 'wss://', $base);
            }
            $websocketUrl = $base.'/chat/'.$conversation->id;
        }

        \App\Support\AuditLogger::log($request, 'support.chat_token_issued', SupportConversation::class, $conversation->id, []);

        return response()->json([
            'token' => $token,
            'websocket_url' => $websocketUrl,
            'conversation_id' => (int) $conversation->id,
            'expires_at' => date('c', $exp),
        ]);
    }

    private function canManage(User $user): bool
    {
        return method_exists($user, 'hasPermission') && $user->hasPermission('manage_support');
    }

    private function accessibleConversation(Request $request, int $id): SupportConversation
    {
        $conversation = SupportConversation::query()->find($id);
        $user = $request->user();

        if ($conversation === null
            || ((int) $conversation->user_id !== (int) $user->id && ! $this->canManage($user))) {
            throw new ApiException(
                'conversation_not_found',
                404,
                'Conversation not found.',
                'কথোপকথনটি পাওয়া যায়নি।',
            );
        }

        return $conversation;
    }

    /** Attachment must belong to the sender (prevents attaching others' files). */
    private function ownAttachment(Request $request, ?int $attachmentId): ?Attachment
    {
        if ($attachmentId === null) {
            return null;
        }

        $attachment = Attachment::query()
            ->where('user_id', $request->user()->id)
            ->where('purpose', 'support')
            ->where('status', 'verified')
            ->whereNull('used_at')
            ->find($attachmentId);

        if ($attachment === null) {
            throw ValidationException::withMessages([
                'attachment_id' => 'This attachment does not belong to you.',
            ]);
        }

        return $attachment;
    }

    /** @return array<string, mixed> */
    private function serializeConversation(SupportConversation $conversation, User $viewer): array
    {
        $data = [
            'id' => (int) $conversation->id,
            'user_id' => (int) $conversation->user_id,
            'subject' => $conversation->subject,
            'status' => $conversation->status,
            'assigned_to' => $conversation->assigned_to !== null ? (int) $conversation->assigned_to : null,
            'unread_count' => SupportMessage::query()->where('conversation_id', $conversation->id)
                ->where('sender_id', '!=', $viewer->id)->whereNull('read_at')->count(),
            'last_message_at' => $conversation->last_message_at?->toIso8601String(),
            'created_at' => $conversation->created_at?->toIso8601String(),
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];

        if ($this->canManage($viewer)) {
            $owner = User::query()->find($conversation->user_id);
            $data['user'] = $owner === null ? null : [
                'id' => (int) $owner->id,
                'name' => $owner->name,
                'email' => $owner->email,
            ];
        }

        return $data;
    }

    /** @return array<string, mixed> */
    private function serializeMessage(SupportMessage $message): array
    {
        $attachment = $this->serializeAttachment($message);

        return [
            'id' => (int) $message->id,
            'conversation_id' => (int) $message->conversation_id,
            'sender_id' => (int) $message->sender_id,
            'body' => $message->body,
            'attachment_id' => $message->attachment_id !== null ? (int) $message->attachment_id : null,
            // Full attachment object (type/name/size + short-lived
            // signed URL) so clients can preview images/video/audio
            // inline and always offer a download. Previously only a
            // bare attachment_url was sent and the UI rendered a
            // dead badge. Signed URL is minted per response (5 min);
            // polling refreshes it.
            'attachment' => $attachment,
            'attachment_url' => $attachment['download_url'] ?? null,
            'read_at' => $message->read_at?->toIso8601String(),
            'created_at' => $message->created_at?->toIso8601String(),
        ];
    }

    /** @return array<string, mixed>|null */
    private function serializeAttachment(SupportMessage $message): ?array
    {
        if ($message->attachment_id === null) {
            return null;
        }
        $attachment = Attachment::query()->find($message->attachment_id);
        if ($attachment === null) {
            return null;
        }
        $signer = \App\Services\R2Signer::fromEnv();

        return [
            'id' => (int) $attachment->id,
            'content_type' => $attachment->content_type,
            'original_name' => $attachment->original_name,
            'size_bytes' => $attachment->size_bytes !== null ? (int) $attachment->size_bytes : null,
            'download_url' => $signer?->presignGet($attachment->r2_key, 300),
            'signed_url' => $signer?->presignGet($attachment->r2_key, 300),
        ];
    }

    private static function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
