<?php

namespace Tests\Unit\Domains\Waha;

use App\Domains\Waha\Contracts\WahaContactDirectoryInterface;
use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Contracts\WahaGroupGatewayInterface;
use App\Domains\Waha\Data\WahaChatEntry;
use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaContactEntry;
use App\Domains\Waha\Data\WahaGroupEntry;
use App\Domains\Waha\Data\WahaLidMapping;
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

    public function test_list_contacts_parses_standard_and_serialized_ids_and_nullable_flags(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/contacts/all*' => Http::response([
                [
                    'id' => '6281234567890@c.us',
                    'number' => '6281234567890',
                    'name' => 'Budi Toko',
                    'pushname' => 'Budi',
                    'isMe' => false,
                    'isGroup' => false,
                    'isMyContact' => true,
                ],
                [
                    'id' => ['_serialized' => '1203630123456@g.us'],
                    'name' => 'Grup Reseller',
                    'isGroup' => true,
                ],
                [
                    'id' => '6281999888777@s.whatsapp.net',
                    'pushname' => 'Siti Tanpa Flag',
                ],
            ], 200),
        ]);

        $directory = app(WahaContactDirectoryInterface::class);
        $entries = $directory->listContacts('rajahemat_cs_1', 500, 0);

        $this->assertCount(3, $entries);
        $this->assertInstanceOf(WahaContactEntry::class, $entries[0]);
        $this->assertSame('6281234567890@c.us', $entries[0]->id);
        $this->assertSame('+6281234567890', $entries[0]->phoneE164);
        $this->assertSame('Budi Toko', $entries[0]->name);
        $this->assertSame('Budi', $entries[0]->pushName);
        $this->assertTrue($entries[0]->isMyContact);
        $this->assertFalse($entries[0]->isGroup);

        $this->assertSame('1203630123456@g.us', $entries[1]->id);
        $this->assertTrue($entries[1]->isGroup);
        $this->assertNull($entries[1]->phoneE164);

        $this->assertSame('+6281999888777', $entries[2]->phoneE164);
        $this->assertNull($entries[2]->isMyContact);
        $this->assertSame('Siti Tanpa Flag', $entries[2]->pushName);

        Http::assertSent(function (Request $request): bool {
            return str_starts_with($request->url(), 'http://waha.internal:3000/api/contacts/all')
                && $request->hasHeader('X-Api-Key', 'super-secret-waha-key-999')
                && $request['session'] === 'rajahemat_cs_1'
                && (int) $request['limit'] === 500
                && (int) $request['offset'] === 0;
        });
    }

    public function test_list_chats_and_list_lids_parse_entries_and_tolerate_lids_404(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/rajahemat_cs_1/chats*' => Http::response([
                [
                    'id' => ['_serialized' => '628111222333@c.us'],
                    'name' => 'Pelanggan Chat',
                    'timestamp' => 1764680400,
                ],
                [
                    'id' => '987654321@lid',
                    'name' => 'Pelanggan LID',
                    'timestamp' => 1764680500000,
                ],
            ], 200),
            'http://waha.internal:3000/api/rajahemat_cs_1/lids*' => Http::sequence()
                ->push([
                    ['lid' => '987654321@lid', 'pn' => '628555666777@c.us'],
                ], 200)
                ->push(['message' => 'Not Found'], 404),
        ]);

        $directory = app(WahaContactDirectoryInterface::class);

        $chats = $directory->listChats('rajahemat_cs_1', 200, 0);
        $this->assertCount(2, $chats);
        $this->assertInstanceOf(WahaChatEntry::class, $chats[0]);
        $this->assertSame('628111222333@c.us', $chats[0]->id);
        $this->assertSame('Pelanggan Chat', $chats[0]->name);
        $this->assertSame(1764680400, $chats[0]->lastMessageTimestampUtc);
        $this->assertSame(1764680500, $chats[1]->lastMessageTimestampUtc);

        $lids = $directory->listLids('rajahemat_cs_1', 1000, 0);
        $this->assertCount(1, $lids);
        $this->assertInstanceOf(WahaLidMapping::class, $lids[0]);
        $this->assertSame('987654321@lid', $lids[0]->lid);
        $this->assertSame('+628555666777', $lids[0]->phoneE164);
        $this->assertSame('628555666777@c.us', $lids[0]->chatId);

        // 404 on lids endpoint degrades gracefully to empty list
        $this->assertSame([], $directory->listLids('rajahemat_cs_1', 1000, 1000));
    }

    public function test_directory_parsers_handle_lid_number_field_empty_strings_scalar_last_message_and_raw_pn(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/contacts/all*' => Http::response([
                [
                    'id' => '14829104829104@lid',
                    'number' => '14829104829104',
                    'name' => '',
                    'shortName' => 'Nama Short',
                    'pushname' => '',
                    'pushName' => 'Push Fallback',
                    'isMyContact' => true,
                ],
            ], 200),
            'http://waha.internal:3000/api/rajahemat_cs_1/chats*' => Http::response([
                [
                    'id' => '6281234567890@c.us',
                    'name' => '',
                    'pushname' => 'Chat Pushname',
                    'lastMessage' => 'scalar-not-array',
                ],
            ], 200),
            'http://waha.internal:3000/api/rajahemat_cs_1/lids*' => Http::response([
                ['lid' => '14829104829104@lid', 'pn' => '6281999111222'],
            ], 200),
        ]);

        $directory = app(WahaContactDirectoryInterface::class);

        $contacts = $directory->listContacts('rajahemat_cs_1');
        $this->assertCount(1, $contacts);
        $this->assertNull($contacts[0]->phoneE164); // MUST NOT treat LID digits in `number` as E.164!
        $this->assertSame('Nama Short', $contacts[0]->name);
        $this->assertSame('Push Fallback', $contacts[0]->pushName);

        $chats = $directory->listChats('rajahemat_cs_1');
        $this->assertCount(1, $chats);
        $this->assertSame('Chat Pushname', $chats[0]->name);
        $this->assertNull($chats[0]->lastMessageTimestampUtc);

        $lids = $directory->listLids('rajahemat_cs_1');
        $this->assertCount(1, $lids);
        $this->assertSame('+6281999111222', $lids[0]->phoneE164);
    }

    public function test_list_groups_and_forward_message_handle_gows_shapes_and_5xx_ambiguous_timeout(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/rajahemat_cs_1/groups*' => Http::response([
                [
                    'id' => '1203630111@g.us',
                    'subject' => 'Grup Jual Beli Publik',
                    'announce' => false,
                    'size' => 120,
                ],
                [
                    'JID' => '1203630222@g.us',
                    'Name' => 'Grup Pengumuman Admin',
                    'IsAnnounce' => true,
                ],
                [
                    'id' => '628123456@c.us',
                    'name' => 'Not a group',
                ],
            ], 200),
            'http://waha.internal:3000/api/forwardMessage' => Http::sequence()
                ->push(['id' => 'true_1203630111@g.us_FWD1'], 201)
                ->push(['message' => 'Gateway Timeout'], 504),
        ]);

        $groupGateway = app(WahaGroupGatewayInterface::class);
        $groups = $groupGateway->listGroups('rajahemat_cs_1', 200, 0);

        $this->assertCount(2, $groups);
        $this->assertInstanceOf(WahaGroupEntry::class, $groups[0]);
        $this->assertSame('1203630111@g.us', $groups[0]->groupJid);
        $this->assertSame('Grup Jual Beli Publik', $groups[0]->subject);
        $this->assertFalse($groups[0]->isAnnounce);
        $this->assertSame(120, $groups[0]->participantCount);

        $this->assertSame('1203630222@g.us', $groups[1]->groupJid);
        $this->assertSame('Grup Pengumuman Admin', $groups[1]->subject);
        $this->assertTrue($groups[1]->isAnnounce);

        $res = $groupGateway->forwardMessage('rajahemat_cs_1', '1203630111@g.us', 'false_62812@c.us_SRC1');
        $this->assertSame('true_1203630111@g.us_FWD1', $res->providerMessageId);

        $this->expectException(WahaAmbiguousTimeoutException::class);
        $groupGateway->forwardMessage('rajahemat_cs_1', '1203630111@g.us', 'false_62812@c.us_SRC1');
    }

    public function test_join_group_and_get_group_join_info_parse_waha_responses(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/rajahemat_cs_1/groups/join-info*' => Http::response([
                'JID' => '1203630555@g.us',
                'Name' => 'Grup Jual Beli Jogja',
                'IsAnnounce' => false,
                'ParticipantCount' => 88,
            ], 200),
            'http://waha.internal:3000/api/rajahemat_cs_1/groups/join' => Http::sequence()
                ->push(['id' => '1203630555@g.us'], 201)
                ->push(['message' => 'Membership approval pending'], 202),
        ]);

        $groupGateway = app(WahaGroupGatewayInterface::class);
        $info = $groupGateway->getGroupJoinInfo('rajahemat_cs_1', 'https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv');
        $this->assertNotNull($info);
        $this->assertSame('1203630555@g.us', $info->groupJid);
        $this->assertSame('Grup Jual Beli Jogja', $info->subject);
        $this->assertFalse($info->isAnnounce);
        $this->assertSame(88, $info->participantCount);

        $joined = $groupGateway->joinGroup('rajahemat_cs_1', 'https://chat.whatsapp.com/AbCdEfGhIjKlMnOpQrStUv');
        $this->assertSame('1203630555@g.us', $joined->groupJid);
        $this->assertFalse($joined->pendingApproval);

        $pending = $groupGateway->joinGroup('rajahemat_cs_1', 'https://chat.whatsapp.com/ZyXwVuTsRqPoNmLkJiHgFe');
        $this->assertTrue($pending->pendingApproval);
    }

    public function test_create_and_start_session_falls_back_to_start_when_session_already_exists(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sessions' => Http::response([
                'message' => "Session 'ariel' already exists",
            ], 422),
            'http://waha.internal:3000/api/sessions/ariel/start' => Http::response([
                'name' => 'ariel',
                'status' => 'SCAN_QR_CODE',
            ], 200),
        ]);

        $client = app(WahaGatewayInterface::class);
        $info = $client->createAndStartSession('ariel');

        $this->assertSame('ariel', $info->sessionName);
        $this->assertSame('scan_qr', $info->status);

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r->url() === 'http://waha.internal:3000/api/sessions/ariel/start');
    }

    public function test_logout_session_stops_and_deletes_session_even_when_logout_endpoint_fails(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sessions/ariel/logout' => Http::response(['message' => 'Session stopped'], 422),
            'http://waha.internal:3000/api/sessions/ariel/stop' => Http::response(['name' => 'ariel', 'status' => 'STOPPED'], 200),
            'http://waha.internal:3000/api/sessions/ariel' => Http::response('', 200),
        ]);

        $client = app(WahaGatewayInterface::class);
        $client->logoutSession('ariel');

        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r->url() === 'http://waha.internal:3000/api/sessions/ariel/logout');
        Http::assertSent(fn (Request $r): bool => $r->method() === 'POST' && $r->url() === 'http://waha.internal:3000/api/sessions/ariel/stop');
        Http::assertSent(fn (Request $r): bool => $r->method() === 'DELETE' && $r->url() === 'http://waha.internal:3000/api/sessions/ariel');
    }

    public function test_get_session_returns_disconnected_cleanly_when_waha_returns_404(): void
    {
        Http::fake([
            'http://waha.internal:3000/api/sessions/ariel' => Http::response(['message' => 'Session not found'], 404),
        ]);

        $client = app(WahaGatewayInterface::class);
        $info = $client->getSession('ariel');

        $this->assertSame('ariel', $info->sessionName);
        $this->assertSame('disconnected', $info->status);
    }
}
