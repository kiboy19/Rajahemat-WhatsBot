<?php

namespace App\Console\Commands;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Throwable;

class WahaSpikeVerifyCommand extends Command
{
    // 1x1 transparent PNG used for lightweight sendImage verification
    private const TEST_PNG_BASE64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

    protected $signature = 'waha:spike-verify
        {--sessions=uji_1,uji_2 : Comma-separated WAHA session names}
        {--target= : Optional target chatId (e.g. 62812...@c.us) for sendText, sendImage & history checks}
        {--lid= : Optional @lid chatId to test resolveLid support}
        {--engine= : Engine label being benchmarked (defaults to config waha.default_engine)}
        {--report=docs/superpowers/reports/waha-engine-benchmark.md : Output Markdown report path}';

    protected $description = 'Verify 2-session WAHA Core capabilities (identity, sendText, sendImage, LID resolution, chat history) and generate a Markdown report';

    public function handle(WahaGatewayInterface $gateway): int
    {
        $sessions = array_values(array_filter(
            array_map('trim', explode(',', (string) $this->option('sessions'))),
            static fn (string $s): bool => $s !== '',
        ));

        if ($sessions === []) {
            $this->error('At least one session name must be provided via --sessions.');

            return self::FAILURE;
        }

        $engine = (string) ($this->option('engine') ?: config('waha.default_engine', 'GOWS'));
        $target = trim((string) $this->option('target'));
        $lid = trim((string) $this->option('lid'));
        $reportOption = (string) $this->option('report');
        $reportPath = $this->resolveReportPath($reportOption);

        $rows = [];
        $allPassed = true;

        foreach ($sessions as $sessionName) {
            $row = [
                'session' => $sessionName,
                'status' => 'FAIL',
                'identity' => '-',
                'send_text' => 'SKIP',
                'send_image' => 'SKIP',
                'history' => 'SKIP',
                'resolve_lid' => 'SKIP',
                'overall' => 'FAIL',
            ];

            try {
                $info = $gateway->getSession($sessionName);
                $row['identity'] = $info->connectedPhoneE164 ?? ($info->connectedWaId ?? '-');

                if ($info->status !== 'working') {
                    $statusLabel = strtoupper($info->status);
                    $row['status'] = "ACTION_REQUIRED ({$statusLabel})";
                    $row['overall'] = "ACTION_REQUIRED ({$statusLabel})";
                    $allPassed = false;
                    $rows[] = $row;
                    continue;
                }

                $row['status'] = 'PASS (WORKING)';
                $sessionOk = true;

                if ($target !== '') {
                    try {
                        $textRes = $gateway->sendText($sessionName, $target, "[Rajahemat WAHA Spike {$engine}] Uji teks sesi {$sessionName}");
                        $row['send_text'] = $textRes->providerMessageId !== '' ? 'PASS' : 'FAIL';
                    } catch (Throwable $e) {
                        $row['send_text'] = 'FAIL';
                        $this->warn("Session {$sessionName} sendText error: {$e->getMessage()}");
                    }
                    $sessionOk = $sessionOk && ($row['send_text'] === 'PASS');

                    try {
                        $imgRes = $gateway->sendImage(
                            $sessionName,
                            $target,
                            'image/png',
                            self::TEST_PNG_BASE64,
                            "[Rajahemat WAHA Spike {$engine}] Uji gambar sesi {$sessionName}",
                            'spike-test.png',
                        );
                        $row['send_image'] = $imgRes->providerMessageId !== '' ? 'PASS' : 'FAIL';
                    } catch (Throwable $e) {
                        $row['send_image'] = 'FAIL';
                        $this->warn("Session {$sessionName} sendImage error: {$e->getMessage()}");
                    }
                    $sessionOk = $sessionOk && ($row['send_image'] === 'PASS');

                    try {
                        $history = $gateway->getRecentChatMessages($sessionName, $target, 10);
                        $row['history'] = count($history) > 0 ? 'PASS' : 'WARN (EMPTY)';
                    } catch (Throwable $e) {
                        $row['history'] = 'FAIL';
                        $this->warn("Session {$sessionName} history error: {$e->getMessage()}");
                    }
                }

                if ($lid !== '') {
                    try {
                        $resolved = $gateway->resolveLid($sessionName, $lid);
                        $row['resolve_lid'] = $resolved !== null && $resolved->phoneE164 !== null ? 'PASS' : 'WARN (UNRESOLVED)';
                    } catch (Throwable $e) {
                        $row['resolve_lid'] = 'FAIL';
                        $this->warn("Session {$sessionName} resolveLid error: {$e->getMessage()}");
                    }
                }

                $row['overall'] = $sessionOk ? 'PASS' : 'FAIL';
                if (! $sessionOk) {
                    $allPassed = false;
                }
            } catch (Throwable $e) {
                $row['status'] = 'ERROR';
                $row['overall'] = 'FAIL';
                $allPassed = false;
                $this->warn("Session {$sessionName} error: {$e->getMessage()}");
            }

            $rows[] = $row;
        }

        $markdown = $this->renderMarkdown($engine, $rows);
        File::ensureDirectoryExists(dirname($reportPath));
        File::put($reportPath, $markdown);

        $this->info("WAHA spike report written to: {$reportPath}");

        return $allPassed ? self::SUCCESS : self::FAILURE;
    }

    private function resolveReportPath(string $path): string
    {
        if (str_starts_with($path, '/') || preg_match('/^[A-Za-z]:[\\\\\/]/', $path) === 1) {
            return $path;
        }

        return base_path($path);
    }

    /**
     * @param  list<array<string, string>>  $rows
     */
    private function renderMarkdown(string $engine, array $rows): string
    {
        $timestamp = now('UTC')->toIso8601String();
        $pinnedImage = (string) config('waha.pinned_image', 'devlikeapro/waha:2026.6.1');

        $lines = [
            '# Laporan Uji Benchmark Engine WAHA Core (Tahap 1)',
            '',
            "- **Tanggal (UTC):** {$timestamp}",
            "- **Image Docker:** `{$pinnedImage}`",
            "- **Engine Diuji:** `{$engine}`",
            '',
            '| Sesi | Status Sesi | Identitas Nomor | Send Text | Send Image | History API | Resolve @lid | Hasil |',
            '| --- | --- | --- | --- | --- | --- | --- | --- |',
        ];

        foreach ($rows as $row) {
            $lines[] = sprintf(
                '| %s | %s | %s | %s | %s | %s | %s | %s |',
                $row['session'],
                $row['status'],
                $row['identity'],
                $row['send_text'],
                $row['send_image'],
                $row['history'],
                $row['resolve_lid'],
                $row['overall'],
            );
        }

        $lines[] = '';

        return implode("\n", $lines);
    }
}
