<?php

namespace Tests\Feature\Domains\Campaigns;

use App\Domains\Campaigns\Jobs\ProcessCampaignNextRecipientJob;
use App\Domains\Campaigns\Services\CampaignReconciliationService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\CampaignRecipient;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Tests\TestCase;

class CampaignReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function makeNeedsReviewScenario(): array
    {
        $owner = User::factory()->owner()->create();
        $account = WhatsappAccount::create([
            'label' => 'CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '628111111111@c.us',
            'phone_e164' => '+628111111111',
        ]);
        $claimedAt = CarbonImmutable::now('UTC')->subMinutes(3);
        $campaign = Campaign::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo Rekonsiliasi',
            'status' => Campaign::STATUS_COMPLETED_WITH_ERRORS,
            'content_type' => Campaign::CONTENT_TEXT,
            'body_snapshot' => 'Promo spesial diskon 40% hari ini!',
            'content_fingerprint' => hash('sha256', 'text|Promo spesial diskon 40% hari ini!|'),
            'expires_at' => CarbonImmutable::now('UTC')->addHours(6),
            'created_by_user_id' => $owner->id,
            'total_recipients' => 1,
        ]);
        $recipient = CampaignRecipient::create([
            'campaign_id' => $campaign->id,
            'contact_id' => $contact->id,
            'target_chat_id_snapshot' => $contact->external_chat_id,
            'status' => CampaignRecipient::STATUS_NEEDS_REVIEW,
            'skip_or_fail_reason' => 'ambiguous_timeout',
            'claimed_at' => $claimedAt,
            'attempt_count' => 1,
        ]);

        return [$owner, $account, $contact, $campaign, $recipient, $claimedAt];
    }

    private function bindFakeRecentMessages(callable $cb): void
    {
        $this->app->instance(WahaGatewayInterface::class, new class($cb) implements WahaGatewayInterface
        {
            public function __construct(private $cb) {}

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
                return new WahaSendResult('id');
            }

            public function sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult
            {
                return new WahaSendResult('id');
            }

            public function resolveLid(string $sessionName, string $lid): ?\App\Domains\Waha\Data\WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return ($this->cb)($sessionName, $chatId, $limit);
            }
        });
    }

    public function test_check_waha_resolves_via_local_messages_match_and_recalculates_campaign(): void
    {
        [$owner, $account, $contact, $campaign, $recipient, $claimedAt] = $this->makeNeedsReviewScenario();

        $conv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);

        Message::create([
            'conversation_id' => $conv->id,
            'whatsapp_account_id' => $account->id,
            'direction' => Message::DIRECTION_OUTBOUND,
            'sender_type' => Message::SENDER_SYSTEM_EXTERNAL,
            'body' => 'Promo spesial diskon 40% hari ini!',
            'provider_message_id' => 'local_match_123',
            'delivery_status' => Message::STATUS_DELIVERED,
            'ack_level' => 2,
            'provider_timestamp' => $claimedAt->addSeconds(8),
        ]);

        $this->bindFakeRecentMessages(fn (): array => []);

        $result = app(CampaignReconciliationService::class)->checkWahaStatus($owner, $recipient);

        $this->assertTrue($result['resolved']);
        $this->assertSame('local_messages', $result['source']);
        $this->assertSame(CampaignRecipient::STATUS_CONFIRMED, $recipient->fresh()->status);
        $this->assertSame('local_match_123', $recipient->fresh()->provider_message_id);
        $this->assertSame(Campaign::STATUS_COMPLETED, $campaign->fresh()->status);
        $this->assertTrue(AuditLog::where('action', 'campaign.recipient_reconciled_auto')->exists());
    }

    public function test_check_waha_resolves_via_waha_recent_chat_history(): void
    {
        [$owner, , , $campaign, $recipient, $claimedAt] = $this->makeNeedsReviewScenario();

        $this->bindFakeRecentMessages(fn (): array => [
            new WahaChatMessage(
                providerMessageId: 'waha_hist_777',
                fromMe: true,
                body: 'Promo spesial diskon 40% hari ini!',
                timestampUtc: $claimedAt->addSeconds(15),
            ),
        ]);

        $result = app(CampaignReconciliationService::class)->checkWahaStatus($owner, $recipient);

        $this->assertTrue($result['resolved']);
        $this->assertSame('waha_history', $result['source']);
        $this->assertSame(CampaignRecipient::STATUS_SUBMITTED, $recipient->fresh()->status);
        $this->assertSame('waha_hist_777', $recipient->fresh()->provider_message_id);
        $this->assertSame(Campaign::STATUS_COMPLETED, $campaign->fresh()->status);
    }

    public function test_check_waha_degrades_safely_on_error_or_out_of_window_messages(): void
    {
        [$owner, , , , $recipient, $claimedAt] = $this->makeNeedsReviewScenario();

        // Out-of-window message -> not matched
        $this->bindFakeRecentMessages(fn (): array => [
            new WahaChatMessage(
                providerMessageId: 'too_old_1',
                fromMe: true,
                body: 'Promo spesial diskon 40% hari ini!',
                timestampUtc: $claimedAt->subMinutes(10),
            ),
        ]);

        $r1 = app(CampaignReconciliationService::class)->checkWahaStatus($owner, $recipient);
        $this->assertFalse($r1['resolved']);
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $recipient->fresh()->status);

        // WAHA throws exception -> safe unresolved response (no crash!)
        $this->bindFakeRecentMessages(fn () => throw new RuntimeException('WAHA history unsupported'));
        $r2 = app(CampaignReconciliationService::class)->checkWahaStatus($owner, $recipient);
        $this->assertFalse($r2['resolved']);
        $this->assertSame(CampaignRecipient::STATUS_NEEDS_REVIEW, $recipient->fresh()->status);
    }

    public function test_manual_resolution_requires_audit_note_and_supports_mark_sent_and_retry(): void
    {
        Queue::fake();
        [$owner, , , $campaign, $recipient] = $this->makeNeedsReviewScenario();
        $service = app(CampaignReconciliationService::class);

        // Blank note rejected
        try {
            $service->resolveManually($owner, $recipient, 'mark_sent', '   ');
            $this->fail('Expected ValidationException for blank audit note.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('note', $e->errors());
        }

        // Retry resets to pending, re-queues/promotes campaign, logs AuditLog
        $retried = $service->resolveManually($owner, $recipient, 'retry', 'Sudah dicek di HP CS, pesan tidak terkirim.');
        $this->assertSame(CampaignRecipient::STATUS_PENDING, $retried->status);
        $this->assertSame(Campaign::STATUS_RUNNING, $campaign->fresh()->status);
        Queue::assertPushedOn('broadcast', ProcessCampaignNextRecipientJob::class);

        // Put back to needs_review and test mark_sent
        $retried->update(['status' => CampaignRecipient::STATUS_NEEDS_REVIEW]);
        $campaign->update(['status' => Campaign::STATUS_COMPLETED_WITH_ERRORS]);

        $marked = $service->resolveManually($owner, $retried->fresh(), 'mark_sent', 'Terlihat centang dua di HP CS.');
        $this->assertSame(CampaignRecipient::STATUS_CONFIRMED, $marked->status);
        $this->assertSame(Campaign::STATUS_COMPLETED, $campaign->fresh()->status);
        $this->assertSame(2, AuditLog::where('action', 'campaign.recipient_reconciled_manual')->count());

        // Cannot retry needs_review on a cancelled campaign; paused campaign resets recipient to paused
        $marked->update(['status' => CampaignRecipient::STATUS_NEEDS_REVIEW]);
        $campaign->update(['status' => Campaign::STATUS_CANCELLED]);
        try {
            $service->resolveManually($owner, $marked->fresh(), 'retry', 'Coba ulangi setelah batal');
            $this->fail('Expected ValidationException when retrying on cancelled campaign.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('campaign', $e->errors());
        }

        $campaign->update(['status' => Campaign::STATUS_PAUSED]);
        $pausedRec = $service->resolveManually($owner, $marked->fresh(), 'retry', 'Ulangi saat kampanye dijeda');
        $this->assertSame(CampaignRecipient::STATUS_PAUSED, $pausedRec->status);
    }
}
