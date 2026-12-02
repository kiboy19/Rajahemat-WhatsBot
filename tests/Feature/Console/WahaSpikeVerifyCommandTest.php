<?php

namespace Tests\Feature\Console;

use App\Domains\Waha\Contracts\WahaGatewayInterface;
use App\Domains\Waha\Data\WahaChatMessage;
use App\Domains\Waha\Data\WahaQrCode;
use App\Domains\Waha\Data\WahaResolvedContact;
use App\Domains\Waha\Data\WahaSendResult;
use App\Domains\Waha\Data\WahaSessionInfo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

class WahaSpikeVerifyCommandTest extends TestCase
{
    private string $reportPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->reportPath = storage_path('framework/testing/waha-spike-report.md');
        File::delete($this->reportPath);
    }

    protected function tearDown(): void
    {
        File::delete($this->reportPath);
        parent::tearDown();
    }

    public function test_spike_verify_command_runs_all_checks_for_two_sessions_and_writes_report(): void
    {
        $fakeGateway = new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return $this->getSession($sessionName);
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                $phone = $sessionName === 'uji_1' ? '+628110001' : '+628110002';

                return new WahaSessionInfo($sessionName, 'working', ltrim($phone, '+').'@c.us', $phone, $sessionName);
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', 'FAKEQR');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                return new WahaSendResult("txt_{$sessionName}_1");
            }

            public function sendImage(
                string $sessionName,
                string $chatId,
                string $mimeType,
                string $base64Data,
                ?string $caption = null,
                ?string $filename = null,
            ): WahaSendResult {
                return new WahaSendResult("img_{$sessionName}_1");
            }

            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
            {
                return new WahaResolvedContact($lid, '+6281234567890', '6281234567890@c.us');
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [
                    new WahaChatMessage("txt_{$sessionName}_1", true, 'Benchmark', CarbonImmutable::now('UTC')),
                ];
            }
        };

        $this->app->instance(WahaGatewayInterface::class, $fakeGateway);

        $this->artisan('waha:spike-verify', [
            '--sessions' => 'uji_1,uji_2',
            '--target' => '6281234567890@c.us',
            '--lid' => '10492837465@lid',
            '--engine' => 'GOWS',
            '--report' => $this->reportPath,
        ])->assertExitCode(0);

        $this->assertFileExists($this->reportPath);
        $report = File::get($this->reportPath);
        $this->assertStringContainsString('GOWS', $report);
        $this->assertStringContainsString('uji_1', $report);
        $this->assertStringContainsString('uji_2', $report);
        $this->assertStringContainsString('PASS', $report);
        $this->assertStringNotContainsString('FAKEQR', $report);
    }

    public function test_spike_verify_command_returns_non_zero_when_session_is_not_working(): void
    {
        $fakeGateway = new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return $this->getSession($sessionName);
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                if ($sessionName === 'uji_2') {
                    return new WahaSessionInfo('uji_2', 'scan_qr');
                }

                return new WahaSessionInfo($sessionName, 'working', '628110001@c.us', '+628110001');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', 'FAKEQR');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                return new WahaSendResult('txt_1');
            }

            public function sendImage(
                string $sessionName,
                string $chatId,
                string $mimeType,
                string $base64Data,
                ?string $caption = null,
                ?string $filename = null,
            ): WahaSendResult {
                return new WahaSendResult('img_1');
            }

            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        };

        $this->app->instance(WahaGatewayInterface::class, $fakeGateway);

        $this->artisan('waha:spike-verify', [
            '--sessions' => 'uji_1,uji_2',
            '--report' => $this->reportPath,
        ])->assertExitCode(1);

        $this->assertFileExists($this->reportPath);
        $report = File::get($this->reportPath);
        $this->assertStringContainsString('ACTION_REQUIRED (SCAN_QR)', $report);
    }

    public function test_spike_verify_preserves_working_status_when_send_step_fails(): void
    {
        $fakeGateway = new class implements WahaGatewayInterface
        {
            public function createAndStartSession(string $sessionName): WahaSessionInfo
            {
                return $this->getSession($sessionName);
            }

            public function getSession(string $sessionName): WahaSessionInfo
            {
                return new WahaSessionInfo($sessionName, 'working', '628110001@c.us', '+628110001');
            }

            public function stopSession(string $sessionName): void {}

            public function logoutSession(string $sessionName): void {}

            public function getQrCode(string $sessionName): WahaQrCode
            {
                return new WahaQrCode('image/png', 'FAKEQR');
            }

            public function sendText(string $sessionName, string $chatId, string $text): WahaSendResult
            {
                throw new \App\Domains\Waha\Exceptions\WahaClientException('Blocked target', 422);
            }

            public function sendImage(
                string $sessionName,
                string $chatId,
                string $mimeType,
                string $base64Data,
                ?string $caption = null,
                ?string $filename = null,
            ): WahaSendResult {
                return new WahaSendResult('img_1');
            }

            public function resolveLid(string $sessionName, string $lid): ?WahaResolvedContact
            {
                return null;
            }

            public function getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array
            {
                return [];
            }
        };

        $this->app->instance(WahaGatewayInterface::class, $fakeGateway);

        $this->artisan('waha:spike-verify', [
            '--sessions' => 'uji_1',
            '--target' => '62812@c.us',
            '--report' => $this->reportPath,
        ])->assertExitCode(1);

        $report = File::get($this->reportPath);
        $this->assertStringContainsString('PASS (WORKING)', $report);
        $this->assertStringContainsString('| FAIL |', $report);
    }
}
