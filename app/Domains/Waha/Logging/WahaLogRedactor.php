<?php

namespace App\Domains\Waha\Logging;

use Illuminate\Log\Logger;
use Monolog\LogRecord;
use Throwable;

class WahaLogRedactor
{
    private const SENSITIVE_KEY_PATTERN = '/(api[-_]?key|hmac|secret|authorization|password|token|^qr$|qr[-_]?code|qr[-_]?base64|base64[-_]?data|^body$|^caption$|^text$|message[-_]?text)/i';

    private const DATA_URI_BASE64_PATTERN = '/data:image\/[a-zA-Z0-9.+-]+;base64,[A-Za-z0-9+\/=]+/';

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
            extra: $this->redactArray($record->extra, $secrets),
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

            if ($value instanceof Throwable) {
                $result[$key] = $this->redactThrowable($value, $secrets);
            } elseif (is_array($value)) {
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
    private function redactThrowable(Throwable $exception, array $secrets, int $depth = 0): array
    {
        $traceLines = [];
        foreach (array_slice($exception->getTrace(), 0, 20) as $frame) {
            $location = ($frame['file'] ?? '[internal]').':'.($frame['line'] ?? 0);
            $call = ($frame['class'] ?? '').($frame['type'] ?? '').($frame['function'] ?? '');
            $traceLines[] = trim("{$location} {$call}");
        }

        $data = [
            'class' => $exception::class,
            'code' => $exception->getCode(),
            'message' => $this->redactString($exception->getMessage(), $secrets),
            'file' => $exception->getFile().':'.$exception->getLine(),
            'trace' => $traceLines,
        ];

        if ($exception->getPrevious() !== null && $depth < 3) {
            $data['previous'] = $this->redactThrowable($exception->getPrevious(), $secrets, $depth + 1);
        }

        return $data;
    }

    /**
     * @param  list<string>  $secrets
     */
    private function redactString(string $value, array $secrets): string
    {
        foreach ($secrets as $secret) {
            $value = str_replace($secret, '[REDACTED]', $value);
        }

        return (string) preg_replace(self::DATA_URI_BASE64_PATTERN, '[REDACTED_IMAGE_DATA_URI]', $value);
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
