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

    public function test_seeder_targets_only_rajahemat_utama_and_populates_21_dec_2026_config(): void
    {
        Queue::fake();

        User::factory()->owner()->create(['is_active' => true]);

        // Simulate multi-account production setup (3 WhatsApp numbers)
        $otherAccountA = WhatsappAccount::create([
            'label' => 'BotPromo1',
            'waha_session_name' => 'bot_promo_1',
            'expected_phone_e164' => '+6285355911710',
            'connected_phone_e164' => '+6285355911710',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $otherAccountB = WhatsappAccount::create([
            'label' => 'BotPromo2',
            'waha_session_name' => 'bot_promo_2',
            'expected_phone_e164' => '+6283112294774',
            'connected_phone_e164' => '+6283112294774',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);
        $account = WhatsappAccount::create([
            'label' => 'RajahematUtama',
            'waha_session_name' => 'ariel',
            'expected_phone_e164' => '+6282112488834',
            'connected_phone_e164' => '+6282112488834',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
        ]);

        $this->seed(RajahematBotConfigSeeder::class);

        // Other 2 production accounts must remain completely untouched
        $this->assertNull($otherAccountA->fresh()->active_config_snapshot_id);
        $this->assertSame(0, $otherAccountA->catalogItems()->count());
        $this->assertNull($otherAccountB->fresh()->active_config_snapshot_id);
        $this->assertSame(0, $otherAccountB->catalogItems()->count());

        $account->refresh();
        $this->assertNotNull($account->active_config_snapshot_id);
        $this->assertSame(15, $account->stale_message_minutes);
        $this->assertSame(2, $account->fallback_repeat_limit);
        $this->assertSame(7, $account->businessHours()->count());
        $this->assertSame(0, $account->holidays()->count());
        $this->assertSame(36, $account->catalogItems()->count());
        $this->assertSame(0, CatalogItem::whereNotNull('product_url')->count());
        $this->assertSame(10, $account->menuNodes()->count());
        $this->assertSame(37, $account->keywordRules()->count());

        // Verify weekday (Mon-Fri 08:00-22:00) and weekend (Sat/Sun 10:00-18:00) shifts
        $shiftsByDay = $account->businessHours()->get()->keyBy('day_of_week');
        foreach ([1, 2, 3, 4, 5] as $weekday) {
            $this->assertSame('08:00:00', $shiftsByDay[$weekday]->start_time);
            $this->assertSame('22:00:00', $shiftsByDay[$weekday]->end_time);
        }
        foreach ([0, 6] as $weekend) {
            $this->assertSame('10:00:00', $shiftsByDay[$weekend]->start_time);
            $this->assertSame('18:00:00', $shiftsByDay[$weekend]->end_time);
        }

        // Verify zero website leaks in templates & catalog
        $this->assertStringNotContainsString('rajahemat.com', (string) $account->closed_message_template);
        $this->assertStringNotContainsString('rajahemat.com', (string) $account->fallback_message_template);
        $this->assertStringNotContainsString('rajahemat.com', (string) $account->admin_handoff_message);

        // Verify all 8 updated 21 Desember 2026 prices
        $expectedUpdatedPrices = [
            'TikTok Followers Real World' => 'Rp80.000',
            'TikTok Followers Real Indonesia' => 'Rp170.000',
            'TikTok Likes Real Indonesia' => 'Rp45.000',
            'TikTok Views Real World' => 'Rp1.600',
            'TikTok Views Real Indonesia' => 'Rp3.500',
            'Instagram Followers Real World' => 'Rp70.000',
            'YouTube Subscribers Real World' => 'Rp400.000',
            'YouTube Likes Real Indonesia' => 'Rp70.000',
        ];
        foreach ($expectedUpdatedPrices as $serviceName => $price) {
            $item = $account->catalogItems()->where('name', $serviceName)->first();
            $this->assertNotNull($item, "Missing catalog item: {$serviceName}");
            $this->assertStringContainsString($price, $item->short_description);
        }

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

        // Weekday open hours: Monday 21 Dec 2026 09:00 WIB -> 02:00 UTC
        $openWeekdayUtc = CarbonImmutable::parse('2026-12-21 02:00:00', 'UTC');
        Carbon::setTestNow($openWeekdayUtc);
        CarbonImmutable::setTestNow($openWeekdayUtc);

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
        [$d1, $reply1] = $sendInbound('Halo', $conversation, $contact, $openWeekdayUtc);
        $this->assertNotNull($d1->outboundMessageId);
        $this->assertStringContainsString('Produk Digital — ChatGPT Plus Private', $reply1);
        $this->assertStringContainsString('Pricelist Booster Sosial Media', $reply1);

        // 2. Option 1 renders ChatGPT Plus Private with clean multi-line indentation and no URL
        [$d2, $reply2] = $sendInbound('1', $conversation, $contact, $openWeekdayUtc);
        $this->assertNotNull($d2->outboundMessageId);
        $this->assertStringContainsString("1. *ChatGPT Plus Private 1 Bulan Bergaransi*\n   💰 Harga: *Rp100.000*\n   • Plan: Plus\n   • Akses: 100% Private\n   • Durasi: 30 Hari\n   • Model AI: Terbaru ChatGPT\n   • Garansi Akun: 7 Hari", $reply2);
        $this->assertStringNotContainsString('Tautan:', $reply2);

        // 3. Option 2 -> Option 1 opens Booster TikTok with clean 2-line format & updated 21 Des 2026 prices
        [$d3, $reply3] = $sendInbound('2', $conversation, $contact, $openWeekdayUtc);
        $this->assertNotNull($d3->outboundMessageId);
        $this->assertStringContainsString('TikTok Booster (11 Layanan)', $reply3);

        [$d4, $reply4] = $sendInbound('1', $conversation, $contact, $openWeekdayUtc);
        $this->assertNotNull($d4->outboundMessageId);
        $this->assertStringContainsString("1. *TikTok Followers Real World*\n   💰 *Rp80.000* / 1.000 Followers\n   📌 Min. Order: 100 Followers · 🛡️ Garansi: 1 Bulan Refill", $reply4);
        $this->assertStringContainsString('Rp170.000', $reply4);

        // 4. Keyword "youtube" shows Rp400.000 & 7 Hari Refill on Subscribers
        [$d5, $reply5] = $sendInbound('info youtube dong', $conversation, $contact, $openWeekdayUtc);
        $this->assertNotNull($d5->outboundMessageId);
        $this->assertStringContainsString('Rp400.000', $reply5);
        $this->assertStringContainsString('7 Hari Refill', $reply5);

        // 5. Fast-track CTA "Saya mau min" triggers immediate admin handoff
        [$d6, $reply6] = $sendInbound('Saya mau min ChatGPT Plus', $conversation, $contact, $openWeekdayUtc);
        $this->assertNotNull($d6->outboundMessageId);
        $this->assertSame(Conversation::MODE_ADMIN, $conversation->fresh()->mode);
        $this->assertStringContainsString('ChatGPT Plus Private 1 Bulan — Rp100.000', $reply6);

        // 6. Weekend closed hours: Saturday 26 Dec 2026 19:00 WIB (12:00 UTC) -> closes at 18:00 WIB!
        $weekendContact = Contact::create([
            'whatsapp_account_id' => $account->id,
            'external_chat_id' => '6281999999999@c.us',
            'phone_e164' => '+6281999999999',
        ]);
        $weekendConv = Conversation::create([
            'whatsapp_account_id' => $account->id,
            'contact_id' => $weekendContact->id,
            'mode' => Conversation::MODE_BOT,
            'mode_version' => 1,
        ]);
        $weekendClosedUtc = CarbonImmutable::parse('2026-12-26 12:00:00', 'UTC');
        Carbon::setTestNow($weekendClosedUtc);
        CarbonImmutable::setTestNow($weekendClosedUtc);

        [$d7, $reply7] = $sendInbound('Halo', $weekendConv, $weekendContact, $weekendClosedUtc);
        $this->assertSame('closed', $d7->stage);
        $this->assertStringContainsString('Senin – Jumat: 08.00 – 22.00 WIB', $reply7);
        $this->assertStringContainsString('Sabtu – Minggu: 10.00 – 18.00 WIB', $reply7);

        // 7. Weekend open hours: Sunday 27 Dec 2026 11:00 WIB (04:00 UTC) -> open!
        $weekendOpenUtc = CarbonImmutable::parse('2026-12-27 04:00:00', 'UTC');
        Carbon::setTestNow($weekendOpenUtc);
        CarbonImmutable::setTestNow($weekendOpenUtc);

        [$d8, $reply8] = $sendInbound('Halo', $weekendConv, $weekendContact, $weekendOpenUtc);
        $this->assertSame('keyword', $d8->stage);
        $this->assertStringContainsString('Menu Utama Official Rajahemat', $reply8);

        // 8. Re-running seeder is idempotent and increments published snapshot cleanly
        $this->seed(RajahematBotConfigSeeder::class);
        $account->refresh();
        $this->assertSame(36, $account->catalogItems()->count());
        $this->assertSame(10, $account->menuNodes()->count());
        $this->assertSame(37, $account->keywordRules()->count());
        $this->assertSame(2, $account->activeConfigSnapshot()->first()->version);
    }
}
