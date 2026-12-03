<?php

namespace Tests\Feature\Domains\System;

use Tests\TestCase;

class ProductionOpsArtifactsTest extends TestCase
{
    public function test_production_caddyfile_blocks_internal_paths_and_sets_security_headers(): void
    {
        $path = base_path('docker/caddy/Caddyfile');
        $this->assertFileExists($path);
        $content = (string) file_get_contents($path);

        $this->assertStringContainsString('/internal/*', $content);
        $this->assertStringContainsString('/index.php/*', $content);
        $this->assertStringContainsString('respond 404', $content);
        $this->assertStringContainsString('Strict-Transport-Security', $content);
        $this->assertStringContainsString('X-Content-Type-Options', $content);
        $this->assertStringContainsString('X-Frame-Options', $content);
        $this->assertStringContainsString('reverse_proxy nginx:80', $content);
    }

    public function test_production_docker_compose_override_adds_caddy_tls_and_hardens_app(): void
    {
        $path = base_path('docker-compose.prod.yml');
        $this->assertFileExists($path);
        $content = (string) file_get_contents($path);

        $this->assertStringContainsString('caddy:', $content);
        $this->assertStringContainsString('"80:80"', $content);
        $this->assertStringContainsString('"443:443"', $content);
        $this->assertStringContainsString('!reset []', $content);
        $this->assertStringContainsString('APP_DEBUG: "false"', $content);
        $this->assertStringContainsString('SESSION_SECURE_COOKIE: "true"', $content);
    }

    public function test_backup_script_enforces_strict_mode_encryption_checksum_and_14_day_retention(): void
    {
        $path = base_path('scripts/backup.sh');
        $this->assertFileExists($path);
        $content = (string) file_get_contents($path);

        $this->assertStringNotContainsString("\r\n", $content, 'backup.sh must use Unix LF line endings');
        $this->assertStringContainsString('set -euo pipefail', $content);
        $this->assertStringContainsString('BACKUP_ENCRYPTION_KEY', $content);
        $this->assertStringContainsString('openssl enc -aes-256-cbc -pbkdf2', $content);
        $this->assertStringContainsString('pg_dump', $content);
        $this->assertStringContainsString('sha256sum', $content);
        $this->assertStringContainsString('basename', $content);
        $this->assertStringContainsString('-mtime +14', $content);
    }

    public function test_restore_script_stops_workers_first_and_runs_post_restore_lock_before_restarting_workers(): void
    {
        $path = base_path('scripts/restore.sh');
        $this->assertFileExists($path);
        $content = (string) file_get_contents($path);

        $this->assertStringNotContainsString("\r\n", $content, 'restore.sh must use Unix LF line endings');
        $this->assertStringContainsString('set -euo pipefail', $content);
        $this->assertStringContainsString('sha256sum -c', $content);

        $executableLines = implode("\n", array_filter(
            explode("\n", $content),
            static fn (string $line): bool => ! str_starts_with(ltrim($line), '#'),
        ));

        $stopPos = strpos($executableLines, 'stop nginx worker-high worker-broadcast scheduler');
        $restorePos = strpos($executableLines, 'pg_restore');
        $cacheClearPos = strpos($executableLines, 'php artisan cache:clear');
        $lockPos = strpos($executableLines, 'php artisan app:post-restore-lock');
        $startPos = strpos($executableLines, 'start nginx worker-high worker-broadcast scheduler');

        $this->assertNotFalse($stopPos);
        $this->assertNotFalse($restorePos);
        $this->assertNotFalse($cacheClearPos);
        $this->assertNotFalse($lockPos);
        $this->assertNotFalse($startPos);
        $this->assertLessThan($restorePos, $stopPos, 'Nginx and workers must be stopped BEFORE pg_restore');
        $this->assertLessThan($cacheClearPos, $restorePos, 'cache:clear must run AFTER pg_restore');
        $this->assertLessThan($lockPos, $restorePos, 'post-restore-lock must run AFTER pg_restore');
        $this->assertLessThan($startPos, $lockPos, 'post-restore-lock must run BEFORE restarting nginx and workers');
    }

    public function test_dr_and_pilot_runbook_covers_deployment_backup_restore_and_waha_spike(): void
    {
        $path = base_path('docs/ops/PRODUCTION-DEPLOYMENT-AND-DR-RUNBOOK.md');
        $this->assertFileExists($path);
        $content = (string) file_get_contents($path);

        $this->assertStringContainsString('npm run build', $content);
        $this->assertStringContainsString('--sessions=', $content);
        $this->assertStringContainsString('set -a', $content);
        $this->assertStringContainsString('app:post-restore-lock', $content);
        $this->assertStringContainsString('waha:spike-verify', $content);
        $this->assertStringContainsString('scripts/backup.sh', $content);
        $this->assertStringContainsString('scripts/restore.sh', $content);
        $this->assertStringContainsString('docker-compose.prod.yml', $content);
    }
}
