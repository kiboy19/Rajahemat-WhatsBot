<?php

namespace Tests\Feature;

use Tests\TestCase;

class DockerAndNginxSecurityConfigTest extends TestCase
{
    public function test_docker_compose_isolates_internal_services_and_separates_worker_pools(): void
    {
        $compose = @file_get_contents(base_path('docker-compose.yml'));

        $this->assertNotFalse($compose);
        $this->assertStringContainsString('internal: true', $compose);
        $this->assertStringContainsString('devlikeapro/waha:gows', $compose);
        $this->assertStringContainsString('--queue=inbound,admin', $compose);
        $this->assertStringContainsString('--queue=broadcast', $compose);
        $this->assertStringContainsString('--tries=1', $compose);
        $this->assertStringNotContainsString('"3000:3000"', $compose);
        $this->assertStringNotContainsString('"5432:5432"', $compose);
        $this->assertStringNotContainsString('"6379:6379"', $compose);
    }

    public function test_nginx_blocks_internal_routes_on_public_listener(): void
    {
        $nginx = @file_get_contents(base_path('docker/nginx/default.conf'));

        $this->assertNotFalse($nginx);
        $this->assertMatchesRegularExpression('/location\s+\^~\s+\/internal\/[\s\S]*return\s+404;/', $nginx);
        $this->assertMatchesRegularExpression('/location\s+~\*\s+\^\/index\\\\\.php\/[\s\S]*return\s+404;/', $nginx);
        $this->assertMatchesRegularExpression('/location\s+=\s+\/index\.php\s*\{[\s\S]*internal;/', $nginx);
        $this->assertStringContainsString('listen 8081;', $nginx);
    }

    public function test_docker_hardening_sets_waha_base_url_localhost_bind_dockerignore_and_php_ini(): void
    {
        $compose = @file_get_contents(base_path('docker-compose.yml'));
        $dockerfile = @file_get_contents(base_path('docker/php/Dockerfile'));
        $dockerignore = @file_get_contents(base_path('.dockerignore'));
        $dockerEnv = @file_get_contents(base_path('.env.docker.example'));

        $this->assertNotFalse($compose);
        $this->assertStringContainsString('WAHA_BASE_URL: "http://waha:3000"', $compose);
        $this->assertStringContainsString('${APP_HTTP_BIND:-127.0.0.1}:${APP_HTTP_PORT:-8080}:80', $compose);

        $this->assertNotFalse($dockerfile);
        $this->assertStringContainsString('zend.exception_ignore_args = On', $dockerfile);
        $this->assertStringContainsString('upload_max_filesize = 8M', $dockerfile);
        $this->assertStringContainsString('post_max_size = 10M', $dockerfile);
        $this->assertStringContainsString('composer install', $dockerfile);
        $this->assertStringContainsString('mkdir -p /var/www/html/storage/app/private_media', $dockerfile);

        $this->assertNotFalse($dockerignore);
        $this->assertStringContainsString('.env', $dockerignore);
        $this->assertStringContainsString('.git', $dockerignore);
        $this->assertStringContainsString('.agents', $dockerignore);

        $this->assertNotFalse($dockerEnv);
        $this->assertStringContainsString('DB_CONNECTION=pgsql', $dockerEnv);
        $this->assertStringContainsString('QUEUE_CONNECTION=redis', $dockerEnv);
    }
}
