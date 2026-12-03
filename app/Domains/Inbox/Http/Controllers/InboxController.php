<?php

namespace App\Domains\Inbox\Http\Controllers;

use App\Domains\Inbox\Services\InboxService;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

class InboxController extends Controller
{
    public function __construct(
        private readonly InboxService $inboxService,
    ) {}

    public function index(Request $request, ?Conversation $conversation = null): Response
    {
        /** @var User $user */
        $user = $request->user();

        $accountsQuery = WhatsappAccount::query()->orderBy('label');
        if (! $user->isOwner()) {
            $assignedIds = $user->assignedWhatsappAccounts()->pluck('whatsapp_accounts.id');
            $accountsQuery->whereIn('id', $assignedIds);
        }
        $accounts = $accountsQuery->get([
            'id',
            'label',
            'waha_session_name',
            'connection_status',
            'requires_manual_verification',
        ]);

        $allowedAccountIds = $accounts->pluck('id')->all();

        if ($conversation !== null) {
            Gate::authorize('view', $conversation);
            if ($conversation->unread_count > 0) {
                $conversation->update(['unread_count' => 0]);
            }
        }

        $accountIdFilter = $request->integer('account_id') ?: null;
        if ($accountIdFilter !== null && ! in_array($accountIdFilter, $allowedAccountIds, true)) {
            abort(403);
        }

        $modeFilter = $request->string('mode')->toString();
        $search = trim($request->string('search')->toString());

        $conversationsQuery = Conversation::query()
            ->with(['whatsappAccount:id,label,connection_status,requires_manual_verification', 'contact:id,external_chat_id,phone_e164,display_name,identity_needs_review,tags', 'assignedAdmin:id,name'])
            ->whereIn('whatsapp_account_id', $allowedAccountIds);

        if ($accountIdFilter !== null) {
            $conversationsQuery->where('whatsapp_account_id', $accountIdFilter);
        }

        if (in_array($modeFilter, [Conversation::MODE_BOT, Conversation::MODE_ADMIN], true)) {
            $conversationsQuery->where('mode', $modeFilter);
        }

        if ($search !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], mb_strtolower($search));
            $pattern = "%{$escaped}%";
            $conversationsQuery->whereHas('contact', function ($q) use ($pattern): void {
                $q->whereRaw('LOWER(COALESCE(display_name, \'\')) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(phone_e164, \'\')) LIKE ?', [$pattern])
                    ->orWhereRaw('LOWER(COALESCE(external_chat_id, \'\')) LIKE ?', [$pattern]);
            });
        }

        $conversations = $conversationsQuery
            ->orderByRaw('CASE WHEN last_message_at IS NULL THEN 1 ELSE 0 END, last_message_at DESC')
            ->limit(100)
            ->get()
            ->map(fn (Conversation $c): array => [
                'id' => $c->id,
                'whatsapp_account_id' => $c->whatsapp_account_id,
                'account_label' => $c->whatsappAccount?->label ?? '-',
                'account_can_send' => $c->whatsappAccount?->canSendOutbound() ?? false,
                'mode' => $c->mode,
                'assigned_admin_name' => $c->assignedAdmin?->name,
                'unread_count' => $c->unread_count,
                'last_message_preview' => $c->last_message_preview,
                'last_message_at' => $c->last_message_at?->toIso8601String(),
                'contact' => [
                    'id' => $c->contact?->id,
                    'display_name' => $c->contact?->display_name ?: ($c->contact?->phone_e164 ?: $c->contact?->external_chat_id),
                    'phone_e164' => $c->contact?->phone_e164,
                    'external_chat_id' => $c->contact?->external_chat_id,
                    'identity_needs_review' => (bool) $c->contact?->identity_needs_review,
                    'tags' => $c->contact?->tags ?? [],
                ],
            ]);

        $selectedConversation = null;
        $messages = [];

        if ($conversation !== null) {
            $conversation->load(['whatsappAccount', 'contact.consent', 'assignedAdmin:id,name']);
            $selectedConversation = [
                'id' => $conversation->id,
                'whatsapp_account_id' => $conversation->whatsapp_account_id,
                'account_label' => $conversation->whatsappAccount?->label ?? '-',
                'account_status' => $conversation->whatsappAccount?->connection_status,
                'account_requires_verification' => (bool) $conversation->whatsappAccount?->requires_manual_verification,
                'account_can_send' => $conversation->whatsappAccount?->canSendOutbound() ?? false,
                'mode' => $conversation->mode,
                'mode_version' => $conversation->mode_version,
                'assigned_admin_name' => $conversation->assignedAdmin?->name,
                'contact' => [
                    'id' => $conversation->contact?->id,
                    'display_name' => $conversation->contact?->display_name ?: ($conversation->contact?->phone_e164 ?: $conversation->contact?->external_chat_id),
                    'phone_e164' => $conversation->contact?->phone_e164,
                    'external_chat_id' => $conversation->contact?->external_chat_id,
                    'identity_needs_review' => (bool) $conversation->contact?->identity_needs_review,
                    'tags' => $conversation->contact?->tags ?? [],
                    'consent_status' => $conversation->contact?->consent?->status ?? 'unknown',
                ],
            ];

            $messages = Message::query()
                ->with(['senderUser:id,name', 'mediaAsset:id,mime_type,original_filename,size_bytes'])
                ->where('conversation_id', $conversation->id)
                ->orderByDesc('provider_timestamp')
                ->orderByDesc('id')
                ->limit(200)
                ->get()
                ->reverse()
                ->values()
                ->map(fn (Message $m): array => [
                    'id' => $m->id,
                    'direction' => $m->direction,
                    'sender_type' => $m->sender_type,
                    'sender_name' => $m->senderUser?->name,
                    'body' => $m->body,
                    'media' => $m->mediaAsset ? [
                        'id' => $m->mediaAsset->id,
                        'url' => route('media.show', $m->mediaAsset->id),
                        'mime_type' => $m->mediaAsset->mime_type,
                        'original_filename' => $m->mediaAsset->original_filename,
                    ] : null,
                    'media_placeholder' => $m->media_placeholder,
                    'delivery_status' => $m->delivery_status,
                    'ack_level' => $m->ack_level,
                    'error_message' => $m->error_message,
                    'provider_timestamp' => $m->provider_timestamp?->toIso8601String(),
                ])
                ->all();
        }

        return Inertia::render('Inbox/Index', [
            'accounts' => $accounts,
            'conversations' => $conversations,
            'selectedConversation' => $selectedConversation,
            'messages' => $messages,
            'filters' => [
                'account_id' => $accountIdFilter,
                'mode' => $modeFilter,
                'search' => $search,
            ],
        ]);
    }

    public function takeover(Request $request, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('takeover', $conversation);

        $this->inboxService->takeover($request->user(), $conversation, $request->ip());

        return back()->with('success', 'Percakapan diambil alih oleh Admin.');
    }

    public function release(Request $request, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('releaseToBot', $conversation);

        $this->inboxService->releaseToBot($request->user(), $conversation, $request->ip());

        return back()->with('success', 'Percakapan dikembalikan ke mode Bot.');
    }

    public function sendMessage(Request $request, Conversation $conversation): RedirectResponse
    {
        Gate::authorize('reply', $conversation);

        $data = $request->validate([
            'body' => ['nullable', 'string', 'max:4096'],
            'image' => ['nullable', 'file', 'max:5120', 'mimetypes:image/jpeg,image/png,image/webp'],
        ]);

        $this->inboxService->queueAdminReply(
            actor: $request->user(),
            conversation: $conversation,
            body: $data['body'] ?? null,
            image: $request->file('image'),
            ipAddress: $request->ip(),
        );

        return back()->with('success', 'Pesan masuk antrean pengiriman.');
    }
}
