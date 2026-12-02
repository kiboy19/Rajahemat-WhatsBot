<?php

namespace App\Domains\Waha\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

class WahaLogRedactor
{
    private const SENSITIVE_KEY_PATTERN = '/(api[-_]?key|hmac|secret|authorization|password|token|^qr$|qr[-_]?code|body|caption|message[-_]?text)/i';

    public function __invoke(Logger $logger): void
    {
        $monolog = $logger->getLogger();
        if (method_exists($monolog, 'pushProcessor')) {
            $monolog->pushProcessor(fn (LogRecord $record): LogRecord => $this->redact($record));
        }
    }

    public function redact(LogRecord $record): LogRecord
    {
        $secrets = $this->configuredSecrets();

        return $record->with(
            message: $this->redactString($record->message, $secrets),
            context: $this->redactArray($record->context, $secrets),
        );
    }

    /**
     * @param  list<string>  $secrets
     */
    private function redactArray(array $data, array $secrets): array
    {
        $result = [];

        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match(self::SENSITIVE_KEY_PATTERN, $key) === 1) {
                $result[$key] = '[REDACTED]';
                continue;
            }

            if (is_array($value)) {
                $result[$key] = $this->redactArray($value, $secrets);
            } elseif (is_string($value)) {
                $result[$key] = $this->redactString($value, $secrets);
            } else {
                $result[$key] = $value;
            }
        }

        return $result;
    }

    /**
     * @param  list<string>  $secrets
     */
    private function redactString(string $value, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $value = str_replace($secret, '[REDACTED]', $value);
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    private function configuredSecrets(): array
    {
        $candidates = [
            (string) config('waha.api_key', ''),
            (string) config('waha.webhook_hmac_secret', ''),
        ];

        return array_values(array_filter($candidates, static fn (string $v): bool => $v !== ''));
    }
}
