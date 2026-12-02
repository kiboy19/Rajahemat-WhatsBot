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
        $this->assertStringContainsString('devlikeapro/waha:2026.6.1', $compose);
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
        $this->assertStringContainsString('listen 8081;', $nginx);
    }
}
