<?php

namespace Tests\Feature\Domains\GroupForwarding;

use App\Domains\GroupForwarding\Services\PromoStudioService;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaSendResult;
use App\Models\AuditLog;
use App\Models\GroupForwardJob;
use App\Models\MediaAsset;
use App\Models\PromoTemplate;
use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappGroup;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Tests\TestCase;

class PromoStudioTest extends TestCase
{
    use RefreshDatabase;

    private function makeAccount(array $overrides = []): WhatsappAccount
    {
        return WhatsappAccount::create(array_merge([
            'label' => 'Rajahemat Promo',
            'waha_session_name' => 'rajahemat_promo',
            'connection_status' => WhatsappAccount::STATUS_WORKING,
            'requires_manual_verification' => false,
            'timezone' => 'Asia/Jakarta',
        ], $overrides));
    }

    public function test_admin_is_forbidden_from_promo_studio_endpoints(): void
    {
        $admin = User::factory()->admin()->create();
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $template = PromoTemplate::create([
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo Test',
            'title' => 'PROMO',
            'created_by_user_id' => $owner->id,
        ]);

        $this->actingAs($admin)->get('/group-forwards/promo-studio')->assertForbidden();
        $this->actingAs($admin)->post('/group-forwards/promo-studio/templates', ['title' => 'X'])->assertForbidden();
        $this->actingAs($admin)->postJson('/group-forwards/promo-studio/stage', ['title' => 'X'])->assertForbidden();
        $this->actingAs($admin)->delete("/group-forwards/promo-studio/templates/{$template->id}")->assertForbidden();

        $this->actingAs($owner)
            ->get('/group-forwards/promo-studio')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('GroupForwards/PromoStudio')
                ->has('accounts', 1)
                ->has('templates', 1)
            );
    }

    public function test_normalizes_staging_phone_and_composes_whatsapp_native_caption(): void
    {
        $service = app(PromoStudioService::class);

        $normalizedLocal = $service->normalizeStagingTarget('0821-1248-8834');
        $this->assertSame('6282112488834', $normalizedLocal['phone']);
        $this->assertSame('6282112488834@c.us', $normalizedLocal['chat_id']);

        $normalizedJid = $service->normalizeStagingTarget('6282112488834@c.us');
        $this->assertSame('6282112488834@c.us', $normalizedJid['chat_id']);

        try {
            $service->normalizeStagingTarget('12345');
            $this->fail('Expected ValidationException for invalid phone.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        $fixedUtc = CarbonImmutable::parse('2026-12-17 03:19:00', 'UTC'); // 10:19 WIB
        $caption = $service->composeCaption([
            'title' => '🔥 PROMO SPESIAL — OFFICIAL RAJAHEMAT',
            'auto_timestamp' => true,
            'product_title' => '✅ ChatGPT Plus 1 Bulan Private',
            'product_subtitle' => '🔹 BILL PIX - Garansi 1 Hari (Stok: 13)',
            'price_tiers' => [
                ['qty' => '1-4 pcs', 'price_idr' => 'Rp30.000', 'price_usdt' => '≈ 1.64 USDT'],
                ['qty' => '15+ pcs', 'price_idr' => 'Rp25.000', 'price_usdt' => '≈ 1.37 USDT'],
            ],
            'highlights' => '⚡ *Kirim Otomatis 24/7* — Langsung masuk.',
            'cta_heading' => '👇 Amankan stok Anda:',
            'cta_links' => [
                ['label' => '⚡ Order Bot', 'url' => 'https://t.me/OfficialRajahematBot'],
            ],
        ], 'Asia/Jakarta', $fixedUtc);

        $this->assertStringContainsString('*🔥 PROMO SPESIAL — OFFICIAL RAJAHEMAT*', $caption);
        $this->assertStringContainsString('_Diperbarui: 17 Dec 2026, 10:19 WIB_', $caption);
        $this->assertStringContainsString('> *✅ ChatGPT Plus 1 Bulan Private*', $caption);
        $this->assertStringContainsString('> 🔹 BILL PIX - Garansi 1 Hari (Stok: 13)', $caption);
        $this->assertStringContainsString("```\n1-4 pcs : Rp30.000 (≈ 1.64 USDT)\n15+ pcs : Rp25.000 (≈ 1.37 USDT)\n```", $caption);
        $this->assertStringContainsString("*⚡ Order Bot:*\nhttps://t.me/OfficialRajahematBot", $caption);

        // Custom caption overrides structured fields
        $custom = $service->composeCaption([
            'title' => 'Ignored',
            'custom_caption' => 'Custom *Promo* Text',
        ]);
        $this->assertSame('Custom *Promo* Text', $custom);
    }

    public function test_owner_can_save_update_and_delete_promo_template_with_banner(): void
    {
        Storage::fake('private_media');
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $banner = UploadedFile::fake()->image('poster-rajahemat.png', 640, 360);

        $this->actingAs($owner)
            ->post('/group-forwards/promo-studio/templates', [
                'whatsapp_account_id' => $account->id,
                'template_name' => 'Template ChatGPT Plus',
                'title' => '🔥 PROMO SPESIAL',
                'auto_timestamp' => '1',
                'product_title' => 'ChatGPT Plus',
                'price_tiers' => json_encode([
                    ['qty' => '1-4 pcs', 'price_idr' => 'Rp30.000', 'price_usdt' => '≈ 1.64 USDT'],
                ]),
                'cta_links' => json_encode([
                    ['label' => 'Order Store', 'url' => 'https://rajahemat.id'],
                ]),
                'banner_image' => $banner,
            ])
            ->assertRedirect();

        $template = PromoTemplate::query()->first();
        $this->assertNotNull($template);
        $this->assertSame('Template ChatGPT Plus', $template->name);
        $this->assertNotNull($template->banner_media_asset_id);
        $this->assertCount(1, $template->price_tiers);
        $this->assertCount(1, $template->cta_links);

        // Update existing template
        $this->actingAs($owner)
            ->post('/group-forwards/promo-studio/templates', [
                'template_id' => $template->id,
                'whatsapp_account_id' => $account->id,
                'template_name' => 'Template ChatGPT Plus V2',
                'title' => '🔥 PROMO SPESIAL V2',
                'auto_timestamp' => '0',
                'price_tiers' => json_encode([]),
                'cta_links' => json_encode([]),
            ])
            ->assertRedirect();

        $template->refresh();
        $this->assertSame('Template ChatGPT Plus V2', $template->name);
        $this->assertFalse($template->auto_timestamp);
        $this->assertNotNull($template->banner_media_asset_id);

        // Delete template
        $this->actingAs($owner)
            ->delete("/group-forwards/promo-studio/templates/{$template->id}")
            ->assertRedirect();

        $this->assertDatabaseMissing('promo_templates', ['id' => $template->id]);
    }

    public function test_auto_stage_sends_image_to_personal_number_prefills_forward_create_and_creates_group_forward_job(): void
    {
        Storage::fake('private_media');
        Queue::fake();

        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();
        $group = WhatsappGroup::create([
            'whatsapp_account_id' => $account->id,
            'group_jid' => '120363999@g.us',
            'subject' => 'Grup Jual Beli Promo',
            'is_announce' => false,
            'is_member' => true,
        ]);

        $wahaMock = Mockery::mock(WahaGatewayInterface::class);
        $wahaMock->shouldReceive('sendImage')
            ->once()
            ->withArgs(function (string $session, string $chatId, string $mimeType, string $base64, ?string $caption, ?string $filename): bool {
                return $session === 'rajahemat_promo'
                    && $chatId === '6282112488834@c.us'
                    && str_starts_with($mimeType, 'image/')
                    && $base64 !== ''
                    && str_contains((string) $caption, '*🔥 PROMO SPESIAL — OFFICIAL RAJAHEMAT*')
                    && str_contains((string) $caption, 'https://rajahemat.id');
            })
            ->andReturn(new WahaSendResult('true_6282112488834@c.us_MASTER001'));

        $this->app->instance(WahaGatewayInterface::class, $wahaMock);

        $banner = UploadedFile::fake()->image('promo-banner.jpg', 800, 450);

        $stageResp = $this->actingAs($owner)
            ->postJson('/group-forwards/promo-studio/stage', [
                'whatsapp_account_id' => $account->id,
                'template_name' => 'Promo ChatGPT Harian',
                'title' => '🔥 PROMO SPESIAL — OFFICIAL RAJAHEMAT',
                'auto_timestamp' => '1',
                'product_title' => '✅ ChatGPT Plus 1 Bulan Private',
                'product_subtitle' => '🔹 BILL PIX (Stok: 13)',
                'price_tiers' => json_encode([
                    ['qty' => '1-4 pcs', 'price_idr' => 'Rp30.000', 'price_usdt' => '≈ 1.64 USDT'],
                ]),
                'highlights' => '⚡ *Kirim Otomatis 24/7*',
                'cta_heading' => '👇 Order sekarang:',
                'cta_links' => json_encode([
                    ['label' => '🌐 Store', 'url' => 'https://rajahemat.id'],
                ]),
                'banner_image' => $banner,
                'staging_phone' => '0821-1248-8834',
                'save_default_staging_phone' => '1',
                'save_as_template' => '1',
            ]);

        $stageResp->assertOk()
            ->assertJsonPath('staged.provider_message_id', 'true_6282112488834@c.us_MASTER001')
            ->assertJsonPath('staged.chat_id', '6282112488834@c.us')
            ->assertJsonPath('staged.staging_phone', '6282112488834')
            ->assertJsonPath('staged.has_media', true);

        $account->refresh();
        $this->assertSame('6282112488834', $account->default_staging_phone);

        $template = PromoTemplate::query()->first();
        $this->assertNotNull($template);
        $this->assertSame('true_6282112488834@c.us_MASTER001', $template->last_staged_provider_message_id);
        $this->assertSame('6282112488834', $template->last_staged_phone);

        $this->assertDatabaseHas('audit_logs', [
            'action' => 'group_forward.promo_staged',
            'whatsapp_account_id' => $account->id,
        ]);

        // Wizard create page reads stagedSource from session
        $this->actingAs($owner)
            ->get('/group-forwards/create?from_promo_studio=1')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('GroupForwards/Create')
                ->where('stagedSource.source_type', GroupForwardJob::SOURCE_PROMO_STUDIO)
                ->where('stagedSource.source_provider_message_id', 'true_6282112488834@c.us_MASTER001')
                ->where('stagedSource.source_chat_id', '6282112488834@c.us')
                ->where('stagedSource.source_has_media', true)
            );

        // Wizard create page also supports ?staged_template_id=ID for instant re-forward
        $this->actingAs($owner)
            ->get("/group-forwards/create?staged_template_id={$template->id}")
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('GroupForwards/Create')
                ->where('stagedSource.source_type', GroupForwardJob::SOURCE_PROMO_STUDIO)
                ->where('stagedSource.source_provider_message_id', 'true_6282112488834@c.us_MASTER001')
            );

        // Creating the GroupForwardJob with SOURCE_PROMO_STUDIO succeeds
        $this->actingAs($owner)
            ->post('/group-forwards', [
                'whatsapp_account_id' => $account->id,
                'name' => 'Promo ChatGPT Harian',
                'source_type' => GroupForwardJob::SOURCE_PROMO_STUDIO,
                'source_chat_id' => '6282112488834@c.us',
                'source_provider_message_id' => 'true_6282112488834@c.us_MASTER001',
                'source_preview' => '🔥 PROMO SPESIAL — OFFICIAL RAJAHEMAT',
                'source_has_media' => true,
                'source_sender_label' => 'Promo Studio (+6282112488834)',
                'target_group_jids' => [$group->group_jid],
                'schedule_mode' => GroupForwardJob::MODE_NOW,
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('group_forward_jobs', [
            'whatsapp_account_id' => $account->id,
            'name' => 'Promo ChatGPT Harian',
            'source_type' => GroupForwardJob::SOURCE_PROMO_STUDIO,
            'source_provider_message_id' => 'true_6282112488834@c.us_MASTER001',
        ]);
    }

    public function test_auto_stage_without_banner_uses_send_text(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();

        $wahaMock = Mockery::mock(WahaGatewayInterface::class);
        $wahaMock->shouldReceive('sendText')
            ->once()
            ->withArgs(fn (string $session, string $chatId, string $text): bool => $session === 'rajahemat_promo'
                && $chatId === '6281299988877@c.us'
                && str_contains($text, 'Teks Promo Saja')
            )
            ->andReturn(new WahaSendResult('true_6281299988877@c.us_TEXT001'));

        $this->app->instance(WahaGatewayInterface::class, $wahaMock);

        $this->actingAs($owner)
            ->postJson('/group-forwards/promo-studio/stage', [
                'whatsapp_account_id' => $account->id,
                'custom_caption' => 'Teks Promo Saja tanpa banner',
                'staging_phone' => '6281299988877',
                'save_as_template' => '0',
            ])
            ->assertOk()
            ->assertJsonPath('staged.provider_message_id', 'true_6281299988877@c.us_TEXT001')
            ->assertJsonPath('staged.has_media', false);
    }

    public function test_retention_pruner_protects_media_referenced_by_promo_template(): void
    {
        Storage::fake('private_media');
        $owner = User::factory()->owner()->create();

        Storage::disk('private_media')->put('promo/protected.jpg', 'img-bytes');
        Storage::disk('private_media')->put('promo/orphan.jpg', 'img-bytes');

        $protected = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'promo/protected.jpg',
            'original_filename' => 'protected.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 9,
            'sha256_hash' => hash('sha256', 'img-bytes'),
            'uploaded_by_user_id' => $owner->id,
            'created_at' => now()->subDays(120),
        ]);

        $orphan = MediaAsset::create([
            'disk' => 'private_media',
            'storage_path' => 'promo/orphan.jpg',
            'original_filename' => 'orphan.jpg',
            'mime_type' => 'image/jpeg',
            'size_bytes' => 9,
            'sha256_hash' => hash('sha256', 'orphan-bytes'),
            'uploaded_by_user_id' => $owner->id,
            'created_at' => now()->subDays(120),
        ]);

        PromoTemplate::create([
            'name' => 'Template Protected Banner',
            'title' => 'PROMO',
            'banner_media_asset_id' => $protected->id,
            'created_by_user_id' => $owner->id,
        ]);

        Artisan::call('app:prune-retention');

        $this->assertDatabaseHas('media_assets', ['id' => $protected->id]);
        $this->assertDatabaseMissing('media_assets', ['id' => $orphan->id]);
    }

    public function test_calculates_exact_usdt_from_idr_at_default_and_custom_rates(): void
    {
        $service = app(PromoStudioService::class);

        $this->assertSame('≈ 1.64 USDT', $service->calculateUsdtFromIdr('Rp30.000', 18300));
        $this->assertSame('≈ 1.54 USDT', $service->calculateUsdtFromIdr('Rp28.000', 18300));
        $this->assertSame('≈ 1.43 USDT', $service->calculateUsdtFromIdr('Rp26.000', 18300));
        $this->assertSame('≈ 1.37 USDT', $service->calculateUsdtFromIdr('Rp25.000', 18300));
        $this->assertSame('≈ 2.00 USDT', $service->calculateUsdtFromIdr('Rp36.600', 18300));
        $this->assertSame('≈ 2.00 USDT', $service->calculateUsdtFromIdr('33000', 16500));
        $this->assertSame('', $service->calculateUsdtFromIdr('', 18300));
    }

    public function test_multi_product_promo_composes_all_blocks_and_persists_with_usdt_rate(): void
    {
        $owner = User::factory()->owner()->create();
        $account = $this->makeAccount();
        $service = app(PromoStudioService::class);

        $products = [
            [
                'title' => '✅ ChatGPT Plus 1 Bulan Private',
                'subtitle' => '🔹 BILL PIX (Stok: 13)',
                'price_tiers' => [
                    ['qty' => '1-4 pcs', 'price_idr' => 'Rp30.000', 'price_usdt' => ''],
                ],
            ],
            [
                'title' => '✅ Canva Pro 1 Tahun Private',
                'subtitle' => '🔹 Garansi Full (Stok: 25)',
                'price_tiers' => [
                    ['qty' => '1-4 pcs', 'price_idr' => 'Rp25.000', 'price_usdt' => ''],
                ],
            ],
        ];

        $caption = $service->composeCaption([
            'title' => '🔥 PROMO BUNDLING',
            'auto_timestamp' => false,
            'products' => $products,
            'auto_convert_usdt' => true,
            'usdt_rate_idr' => 18300,
        ]);

        $this->assertStringContainsString('> *✅ ChatGPT Plus 1 Bulan Private*', $caption);
        $this->assertStringContainsString('1-4 pcs : Rp30.000 (≈ 1.64 USDT)', $caption);
        $this->assertStringContainsString('> *✅ Canva Pro 1 Tahun Private*', $caption);
        $this->assertStringContainsString('1-4 pcs : Rp25.000 (≈ 1.37 USDT)', $caption);

        $this->actingAs($owner)
            ->post('/group-forwards/promo-studio/templates', [
                'whatsapp_account_id' => $account->id,
                'template_name' => 'Template Multi Produk',
                'title' => '🔥 PROMO BUNDLING',
                'auto_timestamp' => '1',
                'products' => json_encode($products),
                'usdt_rate_idr' => 18300,
                'auto_convert_usdt' => '1',
            ])
            ->assertRedirect();

        $saved = PromoTemplate::query()->where('name', 'Template Multi Produk')->first();
        $this->assertNotNull($saved);
        $this->assertCount(2, $saved->products);
        $this->assertSame(18300, $saved->usdt_rate_idr);
        $this->assertTrue($saved->auto_convert_usdt);
        $this->assertSame('≈ 1.64 USDT', $saved->products[0]['price_tiers'][0]['price_usdt']);
        $this->assertSame('≈ 1.37 USDT', $saved->products[1]['price_tiers'][0]['price_usdt']);

        $this->actingAs($owner)
            ->get('/group-forwards/promo-studio')
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('GroupForwards/PromoStudio')
                ->where('activeTemplateId', $saved->id)
                ->where('templates.0.id', $saved->id)
                ->where('templates.0.usdt_rate_idr', 18300)
                ->where('templates.0.auto_convert_usdt', true)
                ->has('templates.0.products', 2)
            );
    }
}
