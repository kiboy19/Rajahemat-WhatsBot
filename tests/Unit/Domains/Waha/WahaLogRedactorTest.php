<?php

namespace Tests\Unit\Domains\Waha;

use App\Domains\Waha\Logging\WahaLogRedactor;
use DateTimeImmutable;
use Monolog\Level;
use Monolog\LogRecord;
use Tests\TestCase;

class WahaLogRedactorTest extends TestCase
{
    public function test_redacts_secrets_qr_and_chat_body_from_log_context_and_message(): void
    {
        config([
            'waha.api_key' => 'secret-api-key-777',
            'waha.webhook_hmac_secret' => 'secret-hmac-888',
        ]);

        $redactor = new WahaLogRedactor;
        $record = new LogRecord(
            datetime: new DateTimeImmutable,
            channel: 'testing',
            level: Level::Error,
            message: 'WAHA call failed with secret-api-key-777 and secret-hmac-888',
            context: [
                'X-Api-Key' => 'secret-api-key-777',
                'hmac_secret' => 'secret-hmac-888',
                'qr' => 'data:image/png;base64,ABCDEFG',
                'body' => 'Pesan pribadi pelanggan rahasia',
                'caption' => 'Bukti transfer 500rb',
                'nested' => [
                    'authorization' => 'Bearer top-secret',
                    'safe_field' => 'rajahemat_cs_1',
                ],
            ],
        );

        $redacted = $redactor->redact($record);

        $this->assertStringNotContainsString('secret-api-key-777', $redacted->message);
        $this->assertStringNotContainsString('secret-hmac-888', $redacted->message);
        $this->assertSame('[REDACTED]', $redacted->context['X-Api-Key']);
        $this->assertSame('[REDACTED]', $redacted->context['hmac_secret']);
        $this->assertSame('[REDACTED]', $redacted->context['qr']);
        $this->assertSame('[REDACTED]', $redacted->context['body']);
        $this->assertSame('[REDACTED]', $redacted->context['caption']);
        $this->assertSame('[REDACTED]', $redacted->context['nested']['authorization']);
        $this->assertSame('rajahemat_cs_1', $redacted->context['nested']['safe_field']);
    }
}
