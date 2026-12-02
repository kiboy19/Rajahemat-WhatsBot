<?php

namespace Tests\Feature\Domains\Media;

use App\Domains\Media\Services\PrivateMediaService;
use App\Models\Contact;
use App\Models\Conversation;
use App\Models\Message;
use App\Models\User;
use App\Models\WhatsappAccount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PrivateMediaAccessAndSsrfTest extends TestCase
{
    use RefreshDatabase;

    private string $tinyPng;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private_media');
        config([
            'waha.base_url' => 'http://waha.internal:3000',
            'waha.api_key' => 'secret-waha-key',
        ]);

        $this->tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==', true);
    }

    public function test_store_uploaded_image_saves_valid_image_on_private_disk_and_rejects_oversized_or_non_image(): void
    {
        $owner = User::factory()->owner()->create();
        $service = app(PrivateMediaService::class);

        $validFile = UploadedFile::fake()->createWithContent('produk.png', $this->tinyPng);
        $asset = $service->storeUploadedImage($validFile, $owner);

        $this->assertSame('private_media', $asset->disk);
        $this->assertSame('image/png', $asset->mime_type);
        $this->assertSame(strlen($this->tinyPng), $asset->size_bytes);
        $this->assertSame(hash('sha256', $this->tinyPng), $asset->sha256_hash);
        Storage::disk('private_media')->assertExists($asset->storage_path);
        $this->assertSame(base64_encode($this->tinyPng), $service->readAsBase64($asset));

        // Disguised PHP/text file as .jpg must be rejected by real finfo MIME check
        $fakeJpg = UploadedFile::fake()->createWithContent('shell.jpg', '<?php echo 1; ?>');
        try {
            $service->storeUploadedImage($fakeJpg, $owner);
            $this->fail('Expected ValidationException for disguised PHP file.');
        } catch (ValidationException) {
            $this->addToAssertionCount(1);
        }

        // Oversized > 5MB file must be rejected
        $oversized = UploadedFile::fake()->createWithContent('huge.png', $this->tinyPng.str_repeat('0', 5 * 1024 * 1024));
        $this->expectException(ValidationException::class);
        $service->storeUploadedImage($oversized, $owner);
    }

    public function test_admin_can_view_media_from_assigned_account_but_gets_403_for_unassigned_account(): void
    {
        $owner = User::factory()->owner()->create();
        $adminA = User::factory()->admin()->create();
        $adminB = User::factory()->admin()->create();

        $accountA = WhatsappAccount::create(['label' => 'CS A', 'waha_session_name' => 'cs_a']);
        $accountB = WhatsappAccount::create(['label' => 'CS B', 'waha_session_name' => 'cs_b']);
        $adminA->assignedWhatsappAccounts()->attach($accountA->id);
        $adminB->assignedWhatsappAccounts()->attach($accountB->id);

        $service = app(PrivateMediaService::class);
        $asset = $service->storeUploadedImage(UploadedFile::fake()->createWithContent('bukti.png', $this->tinyPng), $owner);

        $contactB = Contact::create([
            'whatsapp_account_id' => $accountB->id,
            'external_chat_id' => '62812@c.us',
            'phone_e164' => '+62812',
        ]);
        $convB = Conversation::create([
            'whatsapp_account_id' => $accountB->id,
            'contact_id' => $contactB->id,
        ]);
        Message::create([
            'conversation_id' => $convB->id,
            'whatsapp_account_id' => $accountB->id,
            'direction' => Message::DIRECTION_INBOUND,
            'sender_type' => Message::SENDER_CUSTOMER,
            'media_asset_id' => $asset->id,
            'delivery_status' => Message::STATUS_DELIVERED,
            'provider_timestamp' => now('UTC'),
        ]);

        // Unassigned admin A blocked with 403 (IDOR protection)
        $this->actingAs($adminA)->get("/media/{$asset->id}")->assertStatus(403);

        // Assigned admin B allowed with secure headers
        $respB = $this->actingAs($adminB)->get("/media/{$asset->id}");
        $respB->assertOk();
        $respB->assertHeader('X-Content-Type-Options', 'nosniff');

        // Owner allowed
        $this->actingAs($owner)->get("/media/{$asset->id}")->assertOk();
    }

    public function test_download_waha_inbound_media_blocks_ssrf_foreign_hosts_without_sending_http_request(): void
    {
        Http::fake();

        $service = app(PrivateMediaService::class);

        $resMetadata = $service->downloadWahaInboundMedia('http://169.254.169.254/latest/meta-data', 'image/jpeg');
        $resPostgres = $service->downloadWahaInboundMedia('http://postgres:5432/secret', 'image/png');
        $resCreds = $service->downloadWahaInboundMedia('http://user:pass@waha.internal:3000/api/files/a.png', 'image/png');

        Http::assertNothingSent();
        $this->assertNull($resMetadata['asset']);
        $this->assertNotNull($resMetadata['placeholder']);
        $this->assertNull($resPostgres['asset']);
        $this->assertNotNull($resPostgres['placeholder']);
        $this->assertNull($resCreds['asset']);
        $this->assertNotNull($resCreds['placeholder']);
    }

    public function test_download_waha_inbound_media_downloads_allowed_image_and_placeholders_video(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/files/pic.png' => Http::response($this->tinyPng, 200, ['Content-Type' => 'image/png']),
            'http://waha.internal:3000/api/files/clip.mp4' => Http::response('fake-mp4-bytes', 200, ['Content-Type' => 'video/mp4']),
        ]);

        $service = app(PrivateMediaService::class);

        $imgResult = $service->downloadWahaInboundMedia('http://waha.internal:3000/api/files/pic.png', 'image/png');
        $this->assertNotNull($imgResult['asset']);
        $this->assertNull($imgResult['placeholder']);
        $this->assertSame('image/png', $imgResult['asset']->mime_type);
        Storage::disk('private_media')->assertExists($imgResult['asset']->storage_path);

        $vidResult = $service->downloadWahaInboundMedia('http://waha.internal:3000/api/files/clip.mp4', 'video/mp4');
        $this->assertNull($vidResult['asset']);
        $this->assertSame('[Media: video/mp4 tidak diunduh]', $vidResult['placeholder']);

        // Spaced MIME parameter (e.g. "image/png ; charset=binary") still accepted
        $spaced = $service->downloadWahaInboundMedia('http://waha.internal:3000/api/files/pic.png', 'image/png ; charset=binary');
        $this->assertNotNull($spaced['asset']);

        // Oversized Content-Length header short-circuits cleanly to placeholder
        Http::fake([
            'http://waha.internal:3000/api/files/big.pdf' => Http::response('%PDF-1.4', 200, [
                'Content-Type' => 'application/pdf',
                'Content-Length' => (string) (10 * 1024 * 1024),
            ]),
        ]);
        $big = $service->downloadWahaInboundMedia('http://waha.internal:3000/api/files/big.pdf', 'application/pdf');
        $this->assertNull($big['asset']);
        $this->assertSame('[Media: melebihi batas 5 MB tidak diunduh]', $big['placeholder']);
    }
}
