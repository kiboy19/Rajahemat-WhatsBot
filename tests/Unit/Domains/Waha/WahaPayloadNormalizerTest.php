<?php

namespace Tests\Unit\Domains\Waha;

use App\Domains\Waha\Services\WahaPayloadNormalizer;
use Carbon\CarbonImmutable;
use Tests\TestCase;

class WahaPayloadNormalizerTest extends TestCase
{
    public function test_normalizes_inbound_personal_text_message_and_generates_stable_dedup_key(): void
    {
        $normalizer = new WahaPayloadNormalizer;

        $raw = [
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'false_6281234567890@c.us_MSG001',
                'from' => '6281234567890@c.us',
                'to' => '628999000111@c.us',
                'fromMe' => false,
                'body' => 'MENU',
                'timestamp' => 1764680400,
                'hasMedia' => false,
            ],
        ];

        $event = $normalizer->normalize($raw);
        $repeat = $normalizer->normalize($raw);

        $this->assertSame('message', $event->eventType);
        $this->assertSame('rajahemat_cs_1', $event->sessionName);
        $this->assertFalse($event->fromMe);
        $this->assertFalse($event->isIgnored);
        $this->assertNull($event->ignoreReason);
        $this->assertSame('6281234567890@c.us', $event->externalChatId);
        $this->assertNull($event->externalLid);
        $this->assertSame('+6281234567890', $event->phoneE164);
        $this->assertSame('MENU', $event->body);
        $this->assertEquals(CarbonImmutable::createFromTimestampUTC(1764680400), $event->providerTimestampUtc);
        $this->assertSame(64, strlen($event->dedupKey));
        $this->assertSame($event->dedupKey, $repeat->dedupKey);
    }

    public function test_normalizes_lid_chat_id_without_fake_phone_e164(): void
    {
        $normalizer = new WahaPayloadNormalizer;

        $event = $normalizer->normalize([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => ['_serialized' => 'false_10492837465@lid_MSG002'],
                'from' => '10492837465@lid',
                'fromMe' => false,
                'body' => 'STOP',
                'timestamp' => 1764680500,
            ],
        ]);

        $this->assertFalse($event->isIgnored);
        $this->assertSame('false_10492837465@lid_MSG002', $event->providerMessageId);
        $this->assertSame('10492837465@lid', $event->externalChatId);
        $this->assertSame('10492837465@lid', $event->externalLid);
        $this->assertNull($event->phoneE164);
        $this->assertSame('STOP', $event->body);
    }

    public function test_ignores_group_status_channel_and_malformed_payloads_safely(): void
    {
        $normalizer = new WahaPayloadNormalizer;

        $group = $normalizer->normalize([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'grp_1',
                'from' => '1203630123456789@g.us',
                'fromMe' => false,
                'body' => 'Halo grup',
                'timestamp' => 1764680500,
            ],
        ]);
        $this->assertTrue($group->isIgnored);
        $this->assertSame('group_chat', $group->ignoreReason);

        $status = $normalizer->normalize([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'st_1',
                'from' => 'status@broadcast',
                'fromMe' => false,
            ],
        ]);
        $this->assertTrue($status->isIgnored);
        $this->assertSame('status_broadcast', $status->ignoreReason);

        $channel = $normalizer->normalize([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'ch_1',
                'from' => '1203630999@newsletter',
                'fromMe' => false,
            ],
        ]);
        $this->assertTrue($channel->isIgnored);
        $this->assertSame('newsletter_channel', $channel->ignoreReason);

        $malformed = $normalizer->normalize([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [],
        ]);
        $this->assertTrue($malformed->isIgnored);
        $this->assertSame('malformed_payload', $malformed->ignoreReason);
    }

    public function test_normalizes_from_me_outbound_message_any_using_to_as_chat_id(): void
    {
        $normalizer = new WahaPayloadNormalizer;

        $event = $normalizer->normalize([
            'event' => 'message.any',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'true_628111@c.us_OUT1',
                'from' => '628999@c.us',
                'to' => '628111@c.us',
                'fromMe' => true,
                'body' => 'Balasan dari HP',
                'timestamp' => 1764680600,
            ],
        ]);

        $this->assertFalse($event->isIgnored);
        $this->assertTrue($event->fromMe);
        $this->assertSame('628111@c.us', $event->externalChatId);
        $this->assertSame('+628111', $event->phoneE164);
    }

    public function test_normalizes_message_ack_with_distinct_dedup_key_per_ack_level(): void
    {
        $normalizer = new WahaPayloadNormalizer;

        $delivered = $normalizer->normalize([
            'event' => 'message.ack',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'true_628111@c.us_OUT1',
                'from' => '628111@c.us',
                'ack' => 2,
                'timestamp' => 1764680605,
            ],
        ]);

        $read = $normalizer->normalize([
            'event' => 'message.ack',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'true_628111@c.us_OUT1',
                'from' => '628111@c.us',
                'ack' => 3,
                'timestamp' => 1764680610,
            ],
        ]);

        $this->assertFalse($delivered->isIgnored);
        $this->assertSame(2, $delivered->ackLevel);
        $this->assertSame(3, $read->ackLevel);
        $this->assertNotSame($delivered->dedupKey, $read->dedupKey);
    }

    public function test_normalizes_session_status_event_and_handles_media_caption(): void
    {
        $normalizer = new WahaPayloadNormalizer;

        $statusWorking = $normalizer->normalize([
            'event' => 'session.status',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'status' => 'WORKING',
            ],
            'timestamp' => 1764680700,
        ]);

        $this->assertFalse($statusWorking->isIgnored);
        $this->assertSame('working', $statusWorking->sessionStatus);

        $statusQr = $normalizer->normalize([
            'event' => 'session.status',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'status' => 'SCAN_QR_CODE',
            ],
        ]);
        $this->assertSame('scan_qr', $statusQr->sessionStatus);

        $mediaMsg = $normalizer->normalize([
            'event' => 'message',
            'session' => 'rajahemat_cs_1',
            'payload' => [
                'id' => 'false_62812@c.us_IMG1',
                'from' => '62812@c.us',
                'fromMe' => false,
                'body' => 'STOP',
                'hasMedia' => true,
                'media' => [
                    'url' => 'http://waha:3000/api/files/abc.jpg',
                    'mimetype' => 'image/jpeg',
                ],
                'timestamp' => 1764680705,
            ],
        ]);

        $this->assertFalse($mediaMsg->isIgnored);
        $this->assertTrue($mediaMsg->hasMedia);
        $this->assertSame('STOP', $mediaMsg->body);
        $this->assertSame('http://waha:3000/api/files/abc.jpg', $mediaMsg->mediaUrl);
        $this->assertSame('image/jpeg', $mediaMsg->mediaMimeType);
    }
}
