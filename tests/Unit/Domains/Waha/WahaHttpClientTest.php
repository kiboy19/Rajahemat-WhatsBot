<?php

namespace Tests\Unit\Domains\Waha;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Exceptions\WahaAmbiguousTimeoutException;
use App\Domains\Waha\Exceptions\WahaClientException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WahaHttpClientTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config([
            'waha.base_url' => 'http://waha.internal:3000',
            'waha.api_key' => 'super-secret-waha-key-999',
            'waha.connect_timeout' => 5,
            'waha.timeout' => 25,
        ]);
    }

    public function test_send_text_sends_api_key_header_and_returns_provider_message_id(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sendText' => Http::response([
                'id' => 'true_62812@c.us_ABC123',
            ], 201),
        ]);

        $client = app(WahaGatewayInterface::class);
        $result = $client->sendText('rajahemat_cs_1', '6281234567890@c.us', 'Halo Rajahemat');

        $this->assertSame('true_62812@c.us_ABC123', $result->providerMessageId);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://waha.internal:3000/api/sendText'
                && $request->hasHeader('X-Api-Key', 'super-secret-waha-key-999')
                && $request['session'] === 'rajahemat_cs_1'
                && $request['chatId'] === '6281234567890@c.us'
                && $request['text'] === 'Halo Rajahemat';
        });
    }

    public function test_send_image_sends_base64_payload_with_caption(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sendImage' => Http::response([
                'id' => 'msg_img_1',
            ], 201),
        ]);

        $client = app(WahaGatewayInterface::class);
        $result = $client->sendImage(
            'rajahemat_cs_1',
            '6281234567890@c.us',
            'image/png',
            'iVBORw0KGgo=',
            'Promo Desember',
            'promo.png',
        );

        $this->assertSame('msg_img_1', $result->providerMessageId);

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'http://waha.internal:3000/api/sendImage'
                && $request['session'] === 'rajahemat_cs_1'
                && $request['chatId'] === '6281234567890@c.us'
                && $request['caption'] === 'Promo Desember'
                && ($request['file']['mimetype'] ?? null) === 'image/png'
                && ($request['file']['filename'] ?? null) === 'promo.png'
                && ($request['file']['data'] ?? null) === 'iVBORw0KGgo=';
        });
    }

    public function test_http_4xx_throws_deterministic_waha_client_exception_without_leaking_api_key(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sendText' => Http::response([
                'message' => 'Invalid chatId format super-secret-waha-key-999',
            ], 422),
        ]);

        $client = app(WahaGatewayInterface::class);

        try {
            $client->sendText('rajahemat_cs_1', 'invalid', 'Hi');
            $this->fail('Expected WahaClientException was not thrown.');
        } catch (WahaClientException $e) {
            $this->assertSame(422, $e->statusCode);
            $this->assertStringNotContainsString('super-secret-waha-key-999', $e->getMessage());
        }
    }

    public function test_connection_timeout_throws_ambiguous_timeout_exception(): void
    {
        Http::fake(function (): never {
            throw new ConnectionException('cURL error 28: Operation timed out after 25001 milliseconds');
        });

        $client = app(WahaGatewayInterface::class);

        $this->expectException(WahaAmbiguousTimeoutException::class);

        $client->sendText('rajahemat_cs_1', '6281234567890@c.us', 'Promo');
    }

    public function test_get_session_extracts_status_and_connected_phone_e164(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sessions/rajahemat_cs_1' => Http::response([
                'name' => 'rajahemat_cs_1',
                'status' => 'WORKING',
                'me' => [
                    'id' => '6281234567890@c.us',
                    'pushName' => 'Rajahemat',
                ],
            ], 200),
        ]);

        $client = app(WahaGatewayInterface::class);
        $info = $client->getSession('rajahemat_cs_1');

        $this->assertSame('rajahemat_cs_1', $info->sessionName);
        $this->assertSame('working', $info->status);
        $this->assertSame('6281234567890@c.us', $info->connectedWaId);
        $this->assertSame('+6281234567890', $info->connectedPhoneE164);
    }

    public function test_resolve_lid_returns_resolved_phone_or_null_on_404(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/rajahemat_cs_1/lids/12345%40lid' => Http::response([
                'lid' => '12345@lid',
                'pn' => '6281234567890@c.us',
            ], 200),
            'http://waha.internal:3000/api/rajahemat_cs_1/lids/99999%40lid' => Http::response([
                'message' => 'Not Found',
            ], 404),
        ]);

        $client = app(WahaGatewayInterface::class);

        $resolved = $client->resolveLid('rajahemat_cs_1', '12345@lid');
        $this->assertInstanceOf(WahaResolvedContact::class, $resolved);
        $this->assertSame('12345@lid', $resolved->lid);
        $this->assertSame('+6281234567890', $resolved->phoneE164);
        $this->assertSame('6281234567890@c.us', $resolved->chatId);

        $missing = $client->resolveLid('rajahemat_cs_1', '99999@lid');
        $this->assertNull($missing);
    }

    public function test_get_recent_chat_messages_parses_outbound_messages_for_reconciliation(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/rajahemat_cs_1/chats/6281234567890%40c.us/messages*' => Http::response([
                [
                    'id' => 'true_6281234567890@c.us_XYZ',
                    'fromMe' => true,
                    'body' => 'Promo spesial',
                    'timestamp' => 1764680400,
                ],
            ], 200),
        ]);

        $client = app(WahaGatewayInterface::class);
        $messages = $client->getRecentChatMessages('rajahemat_cs_1', '6281234567890@c.us', 10);

        $this->assertCount(1, $messages);
        $this->assertInstanceOf(WahaChatMessage::class, $messages[0]);
        $this->assertSame('true_6281234567890@c.us_XYZ', $messages[0]->providerMessageId);
        $this->assertTrue($messages[0]->fromMe);
        $this->assertSame('Promo spesial', $messages[0]->body);
        $this->assertEquals(CarbonImmutable::createFromTimestampUTC(1764680400), $messages[0]->timestampUtc);
    }

    public function test_send_text_5xx_or_missing_id_throws_ambiguous_timeout_exception(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sendText' => Http::sequence()
                ->push(['message' => 'Bad Gateway'], 502)
                ->push(['ok' => true], 201),
        ]);

        $client = app(WahaGatewayInterface::class);

        try {
            $client->sendText('rajahemat_cs_1', '62812@c.us', 'Test 502');
            $this->fail('Expected WahaAmbiguousTimeoutException on 502.');
        } catch (WahaAmbiguousTimeoutException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(WahaAmbiguousTimeoutException::class);
        $client->sendText('rajahemat_cs_1', '62812@c.us', 'Test missing id');
    }

    public function test_handles_scalar_json_array_validation_errors_and_millisecond_history_timestamps(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sessions/rajahemat_cs_1' => Http::response('"ok"', 200),
            'http://waha.internal:3000/api/sendText' => Http::response([
                'message' => ['chatId must be a string', 'text should not be empty'],
            ], 400),
            'http://waha.internal:3000/api/rajahemat_cs_1/chats/62812%40c.us/messages*' => Http::response([
                [
                    'id' => 'msg_ms_1',
                    'fromMe' => true,
                    'body' => 'Ms timestamp',
                    'timestamp' => 1764680400000,
                ],
            ], 200),
        ]);

        $client = app(WahaGatewayInterface::class);

        // Scalar JSON must not throw TypeError
        $session = $client->getSession('rajahemat_cs_1');
        $this->assertSame('rajahemat_cs_1', $session->sessionName);

        // Array validation error message flattened
        try {
            $client->sendText('rajahemat_cs_1', '62812@c.us', '');
            $this->fail('Expected WahaClientException.');
        } catch (WahaClientException $e) {
            $this->assertStringContainsString('chatId must be a string', $e->getMessage());
            $this->assertStringContainsString('text should not be empty', $e->getMessage());
        }

        // Millisecond timestamp normalized & downloadMedia=false passed
        $messages = $client->getRecentChatMessages('rajahemat_cs_1', '62812@c.us', 5);
        $this->assertCount(1, $messages);
        $this->assertEquals(CarbonImmutable::createFromTimestampUTC(1764680400), $messages[0]->timestampUtc);

        Http::assertSent(function (Request $request): bool {
            return str_contains($request->url(), '/chats/62812%40c.us/messages')
                && $request['downloadMedia'] === 'false';
        });
    }
}
