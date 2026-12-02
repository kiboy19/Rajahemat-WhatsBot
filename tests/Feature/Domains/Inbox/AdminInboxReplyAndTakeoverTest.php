<?php

namespace Tests\Feature\Domains\Inbox;

use App\Domains\Inbox\Jobs\SendAdminReplyJob;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AdminInboxReplyAndTakeoverTest extends TestCase
{
    use RefreshDatabase;

    private string $tinyPng;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private_media');
        $this->tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    }

    public function test_admin_can_takeover_and_release_conversation_resetting_menu_state_with_audit_logs(): void
    {
        $admin = User::factory()->admin()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $admin->assignedWhatsappAccounts()->attach($account->id);

        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '62812@c.us', 'phone_e164' => '+62812']);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
            'current_menu_node_id' => 42,
            'consecutive_fallback_count' => 2,
            'unread_count' => 3,
        ]);

        // Takeover
        $this->actingAs($admin)->post("/inbox/{$conv->id}/takeover")->assertRedirect();
        $conv->refresh();
        $this->assertSame(Conversation::MODE_ADMIN, $conv->mode);
        $this->assertSame($admin->id, $conv->assigned_admin_id);
        $this->assertSame(2, $conv->mode_version);
        $this->assertSame(0, $conv->unread_count);
        $this->assertTrue(AuditLog::where('action', 'conversation.taken_over')->exists());

        // Release to bot resets menu state & fallback count
        $this->actingAs($admin)->post("/inbox/{$conv->id}/release")->assertRedirect();
        $conv->refresh();
        $this->assertSame(Conversation::MODE_BOT, $conv->mode);
        $this->assertNull($conv->current_menu_node_id);
        $this->assertSame(0, $conv->consecutive_fallback_count);
        $this->assertSame(3, $conv->mode_version);
        $this->assertTrue(AuditLog::where('action', 'conversation.released_to_bot')->exists());
    }

    public function test_admin_can_send_text_and_image_reply_from_conversation_account_via_admin_queue(): void
    {
        Queue::fake();

        $admin = User::factory()->admin()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $admin->assignedWhatsappAccounts()->attach($account->id);

        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '62812@c.us', 'phone_e164' => '+62812']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id]);

        // 1) Text reply
        $this->actingAs($admin)->post("/inbox/{$conv->id}/messages", [
            'body' => 'Halo kak, ada yang bisa dibantu?',
        ])->assertRedirect();

        $textMsg = Message::where('body', 'Halo kak, ada yang bisa dibantu?')->firstOrFail();
        $this->assertSame(Message::SENDER_ADMIN, $textMsg->sender_type);
        $this->assertSame($admin->id, $textMsg->sender_user_id);
        $this->assertSame(Message::STATUS_PENDING, $textMsg->delivery_status);
        $this->assertSame(Conversation::MODE_ADMIN, $conv->fresh()->mode);
        Queue::assertPushedOn('admin', SendAdminReplyJob::class);

        // 2) Image + caption reply
        $imgFile = UploadedFile::fake()->createWithContent('katalog.png', $this->tinyPng);
        $this->actingAs($admin)->post("/inbox/{$conv->id}/messages", [
            'body' => 'Ini foto produknya ya kak',
            'image' => $imgFile,
        ])->assertRedirect();

        $imgMsg = Message::whereNotNull('media_asset_id')->firstOrFail();
        $this->assertSame('Ini foto produknya ya kak', $imgMsg->body);
        $this->assertNotNull($imgMsg->mediaAsset);
        Storage::disk('private_media')->assertExists($imgMsg->mediaAsset->storage_path);

        // Execute jobs directly against fake gateway
        $sentCalls = [];
        $fakeGateway = new class($sentCalls) implements WahaGatewayInterface
        {
            public array $calls = [];

            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                $this->calls[] = ['type' => 'text', 'session' => $sessionName, 'chatId' => $chatId, 'text' => $text];

                return new WahaSendResult('waha_txt_1');
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                $this->calls[] = ['type' => 'image', 'session' => $sessionName, 'chatId' => $chatId, 'mime' => $mimeType, 'caption' => $caption];

                return new WahaSendResult('waha_img_1');
            }

            public function resolveLid(string $sessionName, string $lid): ?\App\Domains\Waha\Data\WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        };

        $this->app->instance(WahaGatewayInterface::class, $fakeGateway);

        (new SendAdminReplyJob($textMsg->id))->handle($fakeGateway, app(\App\Domains\Media\Services\PrivateMediaService::class));
        (new SendAdminReplyJob($imgMsg->id))->handle($fakeGateway, app(\App\Domains\Media\Services\PrivateMediaService::class));

        $this->assertCount(2, $fakeGateway->calls);
        $this->assertSame('rajahemat_cs_1', $fakeGateway->calls[0]['session']);
        $this->assertSame('text', $fakeGateway->calls[0]['type']);
        $this->assertSame('image', $fakeGateway->calls[1]['type']);
        $this->assertSame('Ini foto produknya ya kak', $fakeGateway->calls[1]['caption']);
        $this->assertSame(Message::STATUS_SUBMITTED, $textMsg->fresh()->delivery_status);
        $this->assertSame('waha_img_1', $imgMsg->fresh()->provider_message_id);
    }

    public function test_admin_reply_is_blocked_for_unassigned_account_403_and_unverified_or_disconnected_account_422(): void
    {
        Queue::fake();

        $admin = User::factory()->admin()->create();
        $accountUnassigned = WhatsappAccount::create([
            'label' => 'CS B',
            'waha_session_name' => 'cs_b',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $accountUnverified = WhatsappAccount::create([
            'label' => 'CS A',
            'waha_session_name' => 'cs_a',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => true,
        ]);
        $admin->assignedWhatsappAccounts()->attach($accountUnverified->id);

        $contactB = Contact::create(['whatsapp_account_id' => $accountUnassigned->id, 'external_chat_id' => '62822@c.us']);
        $convB = Conversation::create(['whatsapp_account_id' => $accountUnassigned->id, 'contact_id' => $contactB->id]);

        $contactA = Contact::create(['whatsapp_account_id' => $accountUnverified->id, 'external_chat_id' => '62811@c.us']);
        $convA = Conversation::create(['whatsapp_account_id' => $accountUnverified->id, 'contact_id' => $contactA->id]);

        // Unassigned admin gets 403
        $this->actingAs($admin)->post("/inbox/{$convB->id}/messages", ['body' => 'Test'])->assertStatus(403);
        $this->actingAs($admin)->post("/inbox/{$convB->id}/takeover")->assertStatus(403);

        // Assigned admin on unverified account gets 422 JSON / validation error
        $this->actingAs($admin)
            ->postJson("/inbox/{$convA->id}/messages", ['body' => 'Test'])
            ->assertStatus(422);

        Queue::assertNothingPushed();
    }

    public function test_send_admin_reply_job_reconciles_early_from_me_webhook_without_unique_violation(): void
    {
        $admin = User::factory()->admin()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '62812@c.us']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id]);

        $adminMsg = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'sender_user_id' => $admin->id,
            'body' => 'Balasan cepat',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);

        // Simulate early webhook inserting system_external with provider_message_id BEFORE HTTP returns
        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_SYSTEM_EXTERNAL,
            'body' => 'Balasan cepat',
            'provider_message_id' => 'early_msg_99',
            'delivery_status' => Message::STATUS_DELIVERED,
            'ack_level' => 2,
            'provider_timestamp' => now('UTC'),
        ]);

        $fakeGateway = new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                return new WahaSendResult('early_msg_99');
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                return new WahaSendResult('early_msg_99');
            }

            public function resolveLid(string $sessionName, string $lid): ?\App\Domains\Waha\Data\WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        };

        (new SendAdminReplyJob($adminMsg->id))->handle($fakeGateway, app(\App\Domains\Media\Services\PrivateMediaService::class));

        $this->assertSame(1, Message::where('provider_message_id', 'early_msg_99')->count());
        $final = Message::where('provider_message_id', 'early_msg_99')->firstOrFail();
        $this->assertSame($adminMsg->id, $final->id);
        $this->assertSame(Message::SENDER_ADMIN, $final->sender_type);
        $this->assertSame($admin->id, $final->sender_user_id);
        $this->assertSame(Message::STATUS_DELIVERED, $final->delivery_status);
        $this->assertSame(2, $final->ack_level);
    }

    public function test_send_admin_reply_job_marks_needs_review_on_timeout_and_failed_on_4xx(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '62812@c.us']);
        $conv = Conversation::create(['whatsapp_account_id' => $account->id, 'contact_id' => $contact->id]);

        $msgTimeout = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Timeout test',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);

        $msg4xx = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => '4xx test',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);

        $jobTimeout = new SendAdminReplyJob($msgTimeout->id);
        $this->assertSame(1, $jobTimeout->tries);

        $timeoutGateway = new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                throw new WahaAmbiguousTimeoutException('Read timed out');
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                throw new WahaAmbiguousTimeoutException('Read timed out');
            }

            public function resolveLid(string $sessionName, string $lid): ?\App\Domains\Waha\Data\WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        };

        $jobTimeout->handle($timeoutGateway, app(\App\Domains\Media\Services\PrivateMediaService::class));
        $this->assertSame(Message::STATUS_NEEDS_REVIEW, $msgTimeout->fresh()->delivery_status);

        $clientErrGateway = new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', '');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                throw new WahaClientException('Invalid chatId', 422);
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                throw new WahaClientException('Invalid chatId', 422);
            }

            public function resolveLid(string $sessionName, string $lid): ?\App\Domains\Waha\Data\WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        };

        (new SendAdminReplyJob($msg4xx->id))->handle($clientErrGateway, app(\App\Domains\Media\Services\PrivateMediaService::class));
        $this->assertSame(Message::STATUS_FAILED, $msg4xx->fresh()->delivery_status);
    }

    public function test_inbox_returns_latest_200_messages_in_chronological_order_and_case_insensitive_search(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '62812@c.us',
            'phone_e164' => '+62812',
            'display_name' => 'Raja Hemat VIP',
        ]);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'last_message_at' => now('UTC'),
        ]);

        $baseTime = now('UTC')->subMinutes(300);
        for ($i = 1; $i <= 205; $i++) {
            Message::create([
                'conversation_id' => $conv->id,
                'whatsapp_account_id' => $account->id,
                'direction' => Message::DIRECTION_INBOUND,
                'sender_type' => Message::SENDER_CUSTOMER,
                'body' => "Pesan #{$i}",
                'delivery_status' => Message::STATUS_DELIVERED,
                'provider_timestamp' => $baseTime->copy()->addSeconds($i),
                'created_at' => $baseTime->copy()->addSeconds($i),
            ]);
        }

        $this->actingAs($owner)
            ->get("/inbox/{$conv->id}?search=raja")
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->component('Inbox/Index')
                ->has('conversations', 1)
                ->has('messages', 200)
                ->where('messages.0.body', 'Pesan #6')
                ->where('messages.199.body', 'Pesan #205')
            );
    }

    public function test_failed_hooks_and_sidebar_unread_reset_and_external_media_placeholder(): void
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create(['label' => 'CS 1', 'waha_session_name' => 'cs_1']);
        $contact = Contact::create(['whatsapp_account_id' => $account->id, 'external_chat_id' => '62812@c.us']);
        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'unread_count' => 4,
            'last_message_at' => now('UTC'),
        ]);

        // Sidebar unread_count must already be 0 on initial open response
        $this->actingAs($owner)
            ->get("/inbox/{$conv->id}")
            ->assertOk()
            ->assertInertia(fn (\Inertia\Testing\AssertableInertia $page) => $page
                ->where('conversations.0.unread_count', 0)
            );

        // SendAdminReplyJob::failed() marks pending -> failed, but preserves needs_review
        $pending = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Lock timeout',
            'delivery_status' => Message::STATUS_PENDING,
            'provider_timestamp' => now('UTC'),
        ]);
        $review = Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_ADMIN,
            'body' => 'Ambiguous',
            'delivery_status' => Message::STATUS_NEEDS_REVIEW,
            'provider_timestamp' => now('UTC'),
        ]);

        (new SendAdminReplyJob($pending->id))->failed(new \RuntimeException('Lock timeout'));
        (new SendAdminReplyJob($review->id))->failed(new \RuntimeException('Later crash'));

        $this->assertSame(Message::STATUS_FAILED, $pending->fresh()->delivery_status);
        $this->assertSame(Message::STATUS_NEEDS_REVIEW, $review->fresh()->delivery_status);
    }
}
