<?php

namespace Tests\Feature\Domains\Automation;

use App\Domains\Automation\Services\AutoReplyEngine;
use App\Models\CatalogItem;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Database\Seeders\RajahematBotConfigSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class RajahematBotConfigSeederTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_seeder_populates_valid_catalog_bot_config_and_auto_reply_flows(): void
    {
        Queue::fake();

        User::factory()->owner()->create(['is_active' => true]);

        $account = WhatsappAccount::create([
            'label' => 'RajahematUtama',
            'waha_session_name' => 'rajahematbot',
            'expected_phone_e164' => '+6282112488834',
            'connected_phone_e164' => '+6282112488834',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        $this->seed(RajahematBotConfigSeeder::class);

        $account->refresh();
        $this->assertNotNull($account->active_config_snapshot_id);
        $this->assertSame(15, $account->stale_message_minutes);
        $this->assertSame(2, $account->fallback_repeat_limit);
        $this->assertSame(7, $account->businessHours()->count());
        $this->assertSame(3, $account->holidays()->count());
        $this->assertSame(36, $account->catalogItems()->count());
        $this->assertSame(0, CatalogItem::whereNotNull('product_url')->count());
        $this->assertSame(10, $account->menuNodes()->count());
        $this->assertSame(27, $account->keywordRules()->count());

        $contact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281234567890@c.us',
            'phone_e164' => '+6281234567890',
        ]);
        $conversation = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $contact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);

        $engine = app(AutoReplyEngine::class);

        // Open hours (Sunday 10:00 WIB -> 03:00 UTC)
        $openTimeUtc = CarbonImmutable::parse('2026-12-06 03:00:00', 'UTC');
        Carbon::setTestNow($openTimeUtc);
        CarbonImmutable::setTestNow($openTimeUtc);

        $sendInbound = function (string $body, Conversation $conv, Contact $ct, CarbonImmutable $ts) use ($account, $engine): array {
            $msg = Message::create([
                'conversation_id' => $conv->id,
                'whatsapp_account_id' => $account->id,
                'direction' => Message::DIRECTION_INBOUND,
                'sender_type' => Message::SENDER_CUSTOMER,
                'provider_message_id' => 'msg_'.uniqid(),
                'body' => $body,
                'delivery_status' => Message::STATUS_DELIVERED,
                'provider_timestamp' => $ts,
                'created_at' => $ts,
            ]);
            $decision = $engine->evaluateAndQueue($account, $ct, $conv->fresh(), $msg);
            $outbound = $decision->outboundMessageId !== null
                ? Message::query()->find($decision->outboundMessageId)
                : null;

            return [$decision, $outbound?->body ?? ''];
        };

        // 1. Greeting opens root menu
        [$d1, $reply1] = $sendInbound('Halo', $conversation, $contact, $openTimeUtc);
        $this->assertNotNull($d1->outboundMessageId);
        $this->assertStringContainsString('Promo ChatGPT AI Plus Private', $reply1);
        $this->assertStringContainsString('Pricelist Booster Sosial Media', $reply1);

        // 2. Option 1 shows ChatGPT Plus promo (no product_url)
        [$d2, $reply2] = $sendInbound('1', $conversation, $contact, $openTimeUtc);
        $this->assertNotNull($d2->outboundMessageId);
        $this->assertStringContainsString('Rp100.000', $reply2);
        $this->assertStringNotContainsString('Tautan:', $reply2);

        // 3. Option 2 -> Option 1 opens Booster TikTok (11 items)
        [$d3, $reply3] = $sendInbound('2', $conversation, $contact, $openTimeUtc);
        $this->assertNotNull($d3->outboundMessageId);
        $this->assertStringContainsString('TikTok Booster', $reply3);

        [$d4, $reply4] = $sendInbound('1', $conversation, $contact, $openTimeUtc);
        $this->assertNotNull($d4->outboundMessageId);
        $this->assertStringContainsString('TikTok Followers Real Indonesia', $reply4);
        $this->assertStringContainsString('Rp160.000', $reply4);

        // 4. Keyword "youtube" shows 7 Hari Refill on Subscribers
        [$d5, $reply5] = $sendInbound('info youtube dong', $conversation, $contact, $openTimeUtc);
        $this->assertNotNull($d5->outboundMessageId);
        $this->assertStringContainsString('7 Hari Refill', $reply5);

        // 5. Promo CTA "Saya mau min 5 akun" triggers immediate admin handoff
        [$d6, $reply6] = $sendInbound('Saya mau min 5 akun', $conversation, $contact, $openTimeUtc);
        $this->assertNotNull($d6->outboundMessageId);
        $this->assertSame(Conversation::MODE_ADMIN, $conversation->fresh()->mode);
        $this->assertStringContainsString('Promo ChatGPT AI Plus Private', $reply6);

        // 6. Outside hours (23:00 WIB -> 16:00 UTC) returns closed message with 08.00 - 22.00 WIB
        $closedContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281999999999@c.us',
            'phone_e164' => '+6281999999999',
        ]);
        $closedConv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $closedContact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);
        $closedTimeUtc = CarbonImmutable::parse('2026-12-06 16:00:00', 'UTC');
        Carbon::setTestNow($closedTimeUtc);
        CarbonImmutable::setTestNow($closedTimeUtc);

        [$d7, $reply7] = $sendInbound('Halo', $closedConv, $closedContact, $closedTimeUtc);
        $this->assertSame('closed', $d7->stage);
        $this->assertStringContainsString('08.00 – 22.00 WIB', $reply7);

        // 7. Holiday (31 Dec 2026 10:00 WIB -> 03:00 UTC) returns holiday notice
        $holidayContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281888888888@c.us',
            'phone_e164' => '+6281888888888',
        ]);
        $holidayConv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $holidayContact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);
        $holidayTimeUtc = CarbonImmutable::parse('2026-12-31 03:00:00', 'UTC');
        Carbon::setTestNow($holidayTimeUtc);
        CarbonImmutable::setTestNow($holidayTimeUtc);

        [$d8, $reply8] = $sendInbound('Halo', $holidayConv, $holidayContact, $holidayTimeUtc);
        $this->assertSame('holiday', $d8->stage);
        $this->assertStringContainsString('Libur Akhir Tahun', $reply8);
    }
}
