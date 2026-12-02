# Tahap 0 & Tahap 1: Fondasi Repositori, Docker & Integrasi WAHA Core Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun fondasi proyek Laravel + React (Inertia.js) + Docker Compose jaringan internal, serta lapisan integrasi WAHA Core (`WahaGatewayInterface`, `WahaPayloadNormalizer`, webhook HMAC idempoten, dan CLI benchmark 2 sesi) yang teruji penuh secara otomatis dan siap dilanjutkan ke Tahap 2 (Auth, RBAC, QR & Inbox).

**Architecture:** Aplikasi dibangun sebagai Laravel Modular Monolith (`app/Domains/Waha`) yang mengisolasi seluruh panggilan REST API dan variasi payload antar-engine WAHA (`GOWS`/`NOWEB`/`WEBJS`) di balik interface dan DTO terstandar. Endpoint `/internal/webhooks/waha` hanya dapat diakses dari jaringan internal Docker, memverifikasi HMAC-SHA512 atas raw body, menyimpan event secara idempoten ke `webhook_events`, dan melempar pemrosesan ke queue `inbound`.

**Tech Stack:** PHP 8.5+, Laravel 12, React 19 + TypeScript + Inertia.js + Tailwind CSS, PostgreSQL 16 (produksi/Docker) & SQLite in-memory (test lokal), Redis 7, WAHA Core (`devlikeapro/waha >= 2026.6.1`), PHPUnit/Pest, Docker Compose.

**Spec:** `docs/superpowers/specs/2026-12-02-rajahemat-waha-bot-final-design.md`

## Global Constraints

- Seluruh timestamp database disimpan dalam UTC (`APP_TIMEZONE=UTC`); tampilan & jadwal operasional menggunakan `Asia/Jakarta` (WIB).
- WAHA Core (`devlikeapro/waha:2026.6.1` atau tag terkunci pasca-uji), PostgreSQL, Redis, dan `/internal/webhooks/waha` wajib berada pada jaringan internal Docker dan tidak terekspos ke publik.
- Seluruh komunikasi WAHA wajib melalui `WahaGatewayInterface` dan `WahaPayloadNormalizer`; payload mentah WAHA dilarang bocor ke lapisan domain.
- Verifikasi webhook HMAC wajib menggunakan perbandingan timing-safe (`hash_equals`) atas raw request body (`getContent()`), dengan allowlist algoritma `['sha512', 'sha256']`.
- HTTP timeout WAHA wajib dipisahkan secara eksplisit (`WahaAmbiguousTimeoutException`, tanpa auto-retry) dari kegagalan pra-kirim 4xx (`WahaClientException`).
- Log aplikasi dilarang memuat isi chat pelanggan, gambar/string QR base64, `X-Api-Key`, maupun secret HMAC.
- Tidak ada ketergantungan wajib pada `docker` lokal untuk menjalankan unit/feature test PHPUnit (`php artisan test` wajib lulus lokal dengan SQLite in-memory; konfigurasi PostgreSQL & Docker Compose terverifikasi di container/staging).

## Review Focus

- **Forcing weak/invalid HMAC algorithm or raw-body mutation:** Header `X-Webhook-Hmac-Algorithm: md5` atau `none`, atau body JSON dengan spasi berbeda dari signature, wajib ditolak dengan `401 Unauthorized` tanpa mengeksekusi controller (dipin di Task 5).
- **Concurrent duplicate webhook race:** Dua webhook identik yang tiba bersamaan tidak boleh memicu 2 job `ProcessWahaEventJob`; deduplikasi wajib mengandalkan `UNIQUE(dedup_key)` di database via `insertOrIgnore` (dipin di Task 5).
- **Conflating ambiguous network timeout with deterministic 4xx failure:** Connection/read timeout saat memanggil WAHA wajib melempar `WahaAmbiguousTimeoutException`, bukan `WahaClientException`, agar broadcast/reply tidak pernah melakukan retry ganda secara membabi-buta (dipin di Task 3).
- **Malformed or non-personal WAHA payloads (`@g.us`, `status@broadcast`, `@newsletter`, missing `payload.from`):** `WahaPayloadNormalizer` wajib menandainya sebagai `isIgnored = true` dengan `ignoreReason` yang jelas tanpa melempar exception PHP tak tertangani (dipin di Task 4).
- **Sensitive secret/PII leakage on failure logs:** Ketika verifikasi HMAC gagal atau panggilan WAHA HTTP error, `WahaLogRedactor` wajib menyensor `X-Api-Key`, `hmac_secret`, `qr`, dan `body` sebelum log ditulis (dipin di Task 5).

---

## File Structure

- **Root & Infra:**
  - `.gitignore`, `.env.example`, `composer.json`, `package.json`, `phpunit.xml` — Konfigurasi proyek Laravel 12 + Inertia React + test suite.
  - `docker-compose.yml` — Topologi layanan produksi/staging (`proxy`, `app`, `worker-high`, `worker-broadcast`, `scheduler`, `waha`, `postgres`, `redis`) dengan jaringan `backend_internal` (`internal: true`).
  - `docker/php/Dockerfile` — Image PHP-FPM + ekstensi `pdo_pgsql`, `redis`, `gd`, `intl`, `bcmath`.
  - `docker/nginx/default.conf` — Server publik (memblokir `/internal/*`) dan internal listener khusus webhook WAHA.
  - `config/waha.php` — Konfigurasi WAHA (`base_url`, `api_key`, `webhook_hmac_secret`, `connect_timeout`, `timeout`, `default_engine`, `pinned_image`).
  - `config/filesystems.php` — Disk `private_media` (root `storage/app/private_media`, `visibility => 'private'`).
- **Database & Models (Fondasi Tahap 0–1):**
  - `database/migrations/2026_12_02_000001_create_whatsapp_accounts_table.php`
  - `database/migrations/2026_12_02_000002_create_webhook_events_table.php`
  - `database/migrations/2026_12_02_000003_create_audit_logs_table.php`
  - `app/Models/WhatsappAccount.php`
  - `app/Models/WebhookEvent.php`
  - `app/Models/AuditLog.php`
- **Domain WAHA (`app/Domains/Waha/`):**
  - `app/Domains/Waha/Contracts/WahaGatewayInterface.php` — Kontrak resmi seluruh panggilan ke WAHA.
  - `app/Domains/Waha/Data/WahaSessionInfo.php`, `WahaQrCode.php`, `WahaSendResult.php`, `WahaResolvedContact.php`, `WahaChatMessage.php`, `NormalizedWahaEvent.php` — Readonly DTO.
  - `app/Domains/Waha/Exceptions/WahaClientException.php`, `WahaAmbiguousTimeoutException.php` — Taksonomi error WAHA.
  - `app/Domains/Waha/Services/WahaHttpClient.php` — Implementasi HTTP Client berbasis `Illuminate\Support\Facades\Http`.
  - `app/Domains/Waha/Services/WahaPayloadNormalizer.php` — Normalisasi event `GOWS`/`NOWEB`/`WEBJS`, filter non-personal, dan generator `dedupKey`.
  - `app/Domains/Waha/Logging/WahaLogRedactor.php` — Monolog processor untuk menyensor rahasia & isi chat.
  - `app/Domains/Waha/Http/Middleware/VerifyWahaHmacMiddleware.php` — Verifikasi HMAC raw body.
  - `app/Domains/Waha/Http/Controllers/WahaWebhookController.php` — Ingest webhook idempoten & guard `identity_mismatch`.
  - `app/Domains/Waha/Jobs/ProcessWahaEventJob.php` — Worker skeleton pada queue `inbound`.
  - `app/Console/Commands/WahaSpikeVerifyCommand.php` — CLI `waha:spike-verify` untuk benchmark 2 sesi live dan generator laporan Markdown.
- **Tests (`tests/`):**
  - `tests/Feature/FoundationConfigTest.php`
  - `tests/Feature/DockerAndNginxSecurityConfigTest.php`
  - `tests/Unit/Domains/Waha/WahaHttpClientTest.php`
  - `tests/Unit/Domains/Waha/WahaPayloadNormalizerTest.php`
  - `tests/Feature/Domains/Waha/WahaWebhookIngestTest.php`
  - `tests/Unit/Domains/Waha/WahaLogRedactorTest.php`
  - `tests/Feature/Console/WahaSpikeVerifyCommandTest.php`

---

### Task 1: Project Scaffolding, Git Init & Base Migrations

**Files:**
- Create: `composer.json`, `package.json`, `phpunit.xml`, `.env.example`, `config/waha.php`
- Modify: `config/app.php`, `config/filesystems.php`, `routes/web.php`
- Create: `database/migrations/2026_12_02_000001_create_whatsapp_accounts_table.php`
- Create: `database/migrations/2026_12_02_000002_create_webhook_events_table.php`
- Create: `database/migrations/2026_12_02_000003_create_audit_logs_table.php`
- Create: `app/Models/WhatsappAccount.php`, `app/Models/WebhookEvent.php`, `app/Models/AuditLog.php`
- Test: `tests/Feature/FoundationConfigTest.php`

**Interfaces:**
- Consumes: none
- Produces:
  - `config('waha.*')`: `base_url`, `api_key`, `webhook_hmac_secret`, `connect_timeout` (5), `timeout` (25), `default_engine` (`GOWS`), `display_timezone` (`Asia/Jakarta`)
  - `Storage::disk('private_media')` (local private disk)
  - Models: `App\Models\WhatsappAccount` (constants/casts for `connection_status`, `requires_manual_verification`), `App\Models\WebhookEvent` (unique `dedup_key`, `processing_status`), `App\Models\AuditLog`

- [ ] **Step 1: Initialize Git repository and scaffold Laravel 12 + Inertia React (TypeScript + Tailwind)**

Run in `e:\Project\WhatsBOT`:
- Initialize git (`git init`) while preserving existing `docs/` and `.agents/` untouched.
- Scaffold Laravel 12 (with React + Inertia + Tailwind starter or `laravel/framework`, `inertiajs/inertia-laravel`, `@inertiajs/react`, `tailwindcss`, `vite`).
- Configure `phpunit.xml` with `DB_CONNECTION=sqlite`, `DB_DATABASE=:memory:`, `QUEUE_CONNECTION=sync`, `CACHE_STORE=array`.

- [ ] **Step 2: Write the failing test `tests/Feature/FoundationConfigTest.php`**

```php
<?php

namespace Tests\Feature;

use App\Models\WebhookEvent;
use App\Models\WhatsappAccount;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FoundationConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_utc_storage_timezone_and_waha_defaults_are_configured(): void
    {
        $this->assertSame('UTC', config('app.timezone'));
        $this->assertSame('Asia/Jakarta', config('waha.display_timezone'));
        $this->assertSame(5, config('waha.connect_timeout'));
        $this->assertSame(25, config('waha.timeout'));
        $this->assertSame('private', config('filesystems.disks.private_media.visibility'));
    }

    public function test_whatsapp_account_defaults_to_requiring_manual_verification(): void
    {
        $account = WhatsappAccount::create([
            'label' => 'Rajahemat CS 1',
            'waha_session_name' => 'rajahemat_cs_1',
        ]);

        $account->refresh();
        $this->assertTrue($account->requires_manual_verification);
        $this->assertSame('disconnected', $account->connection_status);
        $this->assertSame('Asia/Jakarta', $account->timezone);
        $this->assertSame(15, $account->stale_message_minutes);
        $this->assertSame(2, $account->fallback_repeat_limit);
        $this->assertSame(4, $account->broadcast_delay_min_sec);
        $this->assertSame(12, $account->broadcast_delay_max_sec);
    }

    public function test_webhook_events_enforces_unique_dedup_key(): void
    {
        WebhookEvent::create([
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message',
            'dedup_key' => str_repeat('a', 64),
            'processing_status' => 'received',
            'received_at' => now(),
        ]);

        $this->expectException(QueryException::class);

        WebhookEvent::create([
            'waha_session_name' => 'rajahemat_cs_1',
            'event_type' => 'message',
            'dedup_key' => str_repeat('a', 64),
            'processing_status' => 'received',
            'received_at' => now(),
        ]);
    }
}
```

- [ ] **Step 3: Run test to verify it fails**

Run: `php artisan test tests/Feature/FoundationConfigTest.php`
Expected: FAIL (missing `config/waha.php`, models, or migrations).

- [ ] **Step 4: Create `config/waha.php`, configure `private_media` disk, create the 3 migrations and 3 Eloquent models**

- `config/waha.php`: read env vars `WAHA_BASE_URL`, `WAHA_API_KEY`, `WAHA_WEBHOOK_HMAC_SECRET`, `WAHA_DEFAULT_ENGINE` (default `GOWS`), `WAHA_CONNECT_TIMEOUT` (5), `WAHA_TIMEOUT` (25), `WAHA_DISPLAY_TIMEZONE` (`Asia/Jakarta`).
- `config/filesystems.php`: register `private_media` disk with `'driver' => 'local'`, `'root' => storage_path('app/private_media')`, `'visibility' => 'private'`, `'throw' => true`.
- Migrations match Spec §4.2 exact column names, types, defaults (`requires_manual_verification = true`, `connection_status = 'disconnected'`, `timezone = 'Asia/Jakarta'`, `stale_message_minutes = 15`, `fallback_repeat_limit = 2`, `broadcast_delay_min_sec = 4`, `broadcast_delay_max_sec = 12`), and unique constraints (`waha_session_name`, `dedup_key`).
- `WhatsappAccount`, `WebhookEvent`, `AuditLog`: define `$fillable` and `$casts` (boolean/datetime/array).

- [ ] **Step 5: Run test to verify it passes**

Run: `php artisan test tests/Feature/FoundationConfigTest.php`
Expected: PASS (3 tests passing).

- [ ] **Step 6: Commit**

```bash
git add -A
git commit -m "chore: scaffold Laravel Inertia project with base WAHA schema and config"
```

---

### Task 2: Docker Compose Stack & Internal Network Trust Boundary

**Files:**
- Create: `docker-compose.yml`
- Create: `docker/php/Dockerfile`
- Create: `docker/nginx/default.conf`
- Modify: `.env.example`
- Test: `tests/Feature/DockerAndNginxSecurityConfigTest.php`

**Interfaces:**
- Consumes: `config/waha.php` env var names from Task 1
- Produces:
  - Docker Compose services: `nginx`, `app`, `worker-high` (`--queue=inbound,admin`), `worker-broadcast` (`--queue=broadcast --tries=1`), `scheduler`, `waha` (`devlikeapro/waha:2026.6.1`), `postgres` (`postgres:16-alpine`), `redis` (`redis:7-alpine`)
  - Network isolation: `backend_internal` (`internal: true`) vs `public_edge`
  - Nginx config blocking `/internal/` on public server block (`return 404;`) while exposing internal listener `:8081` only on `backend_internal` for WAHA webhooks

- [ ] **Step 1: Write the failing test `tests/Feature/DockerAndNginxSecurityConfigTest.php`**

```php
<?php

namespace Tests\Feature;

use Tests\TestCase;

class DockerAndNginxSecurityConfigTest extends TestCase
{
    public function test_docker_compose_isolates_internal_services_and_separates_worker_pools(): void
    {
        $compose = file_get_contents(base_path('docker-compose.yml'));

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
        $nginx = file_get_contents(base_path('docker/nginx/default.conf'));

        $this->assertNotFalse($nginx);
        $this->assertMatchesRegularExpression('/location\s+\^~\s+\/internal\/[\s\S]*return\s+404;/', $nginx);
        $this->assertStringContainsString('listen 8081;', $nginx);
    }
}
```

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/DockerAndNginxSecurityConfigTest.php`
Expected: FAIL (`docker-compose.yml` and `docker/nginx/default.conf` do not exist).

- [ ] **Step 3: Create `docker-compose.yml`, `docker/php/Dockerfile`, `docker/nginx/default.conf`, and update `.env.example`**

- `docker-compose.yml`:
  - Only `nginx` attaches to `public_edge` (ports `80:80` / behind HTTPS reverse proxy Caddy or TLS terminator) and `backend_internal`.
  - `app`, `worker-high`, `worker-broadcast`, `scheduler`, `waha`, `postgres`, `redis` attach ONLY to `backend_internal` (no host port bindings for WAHA `3000`, Postgres `5432`, Redis `6379`).
  - `waha` mounts persistent volume `waha_sessions:/app/.sessions`, sets `WHATSAPP_DEFAULT_ENGINE=${WAHA_DEFAULT_ENGINE:-GOWS}`, `WAHA_API_KEY=${WAHA_API_KEY}`, `WHATSAPP_HOOK_URL=http://nginx:8081/internal/webhooks/waha`, `WHATSAPP_HOOK_HMAC_KEY=${WAHA_WEBHOOK_HMAC_SECRET}`, `WHATSAPP_HOOK_EVENTS=message,message.any,message.ack,session.status`.
  - `app`, `worker-high`, `worker-broadcast`, `scheduler` share named volume `private_media:/var/www/html/storage/app/private_media`.
- `docker/nginx/default.conf`:
  - Server block 1 (`listen 80;`): public dashboard + `location ^~ /internal/ { return 404; }`.
  - Server block 2 (`listen 8081;`): internal-only listener routing `/internal/webhooks/waha` to `app:9000`.
- `docker/php/Dockerfile`: PHP 8.4/8.5 FPM Alpine with `pdo_pgsql`, `redis`, `gd`, `intl`, `bcmath`, `pcntl`, Composer, non-root user.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Feature/DockerAndNginxSecurityConfigTest.php`
Expected: PASS (2 tests passing).

- [ ] **Step 5: Commit**

```bash
git add docker-compose.yml docker/ .env.example tests/Feature/DockerAndNginxSecurityConfigTest.php
git commit -m "infra: add isolated Docker Compose topology and Nginx internal boundary"
```

---

### Task 3: WAHA Gateway Interface, DTOs, Exceptions & HTTP Client

**Files:**
- Create: `app/Domains/Waha/Contracts/WahaGatewayInterface.php`
- Create: `app/Domains/Waha/Data/WahaSessionInfo.php`
- Create: `app/Domains/Waha/Data/WahaQrCode.php`
- Create: `app/Domains/Waha/Data/WahaSendResult.php`
- Create: `app/Domains/Waha/Data/WahaResolvedContact.php`
- Create: `app/Domains/Waha/Data/WahaChatMessage.php`
- Create: `app/Domains/Waha/Exceptions/WahaClientException.php`
- Create: `app/Domains/Waha/Exceptions/WahaAmbiguousTimeoutException.php`
- Create: `app/Domains/Waha/Services/WahaHttpClient.php`
- Modify: `app/Providers/AppServiceProvider.php` (bind `WahaGatewayInterface` -> `WahaHttpClient`)
- Test: `tests/Unit/Domains/Waha/WahaHttpClientTest.php`

**Interfaces:**
- Consumes: `config('waha.*')` from Task 1
- Produces:
  - `WahaGatewayInterface`:
    - `createAndStartSession(string $sessionName): WahaSessionInfo`
    - `getSession(string $sessionName): WahaSessionInfo`
    - `stopSession(string $sessionName): void`
    - `logoutSession(string $sessionName): void`
    - `getQrCode(string $sessionName): WahaQrCode`
    - `sendText(string $sessionName, string $chatId, string $text): WahaSendResult`
    - `sendImage(string $sessionName, string $chatId, string $mimeType, string $base64Data, ?string $caption = null, ?string $filename = null): WahaSendResult`
    - `resolveLid(string $sessionName, string $lid): ?WahaResolvedContact`
    - `getRecentChatMessages(string $sessionName, string $chatId, int $limit = 10): array` (`list<WahaChatMessage>`)
  - Exceptions: `WahaClientException` (4xx / guaranteed non-send), `WahaAmbiguousTimeoutException` (connection/read timeout or 5xx/reset after write — NEVER auto-retry)

- [ ] **Step 1: Write the failing test `tests/Unit/Domains/Waha/WahaHttpClientTest.php`**

Test assertions to write:
1. `test_send_text_sends_api_key_header_and_returns_provider_message_id`: fakes `POST */api/sendText` returning `201` with `['id' => 'true_62812@c.us_ABC123']`; asserts header `X-Api-Key` matches config, payload has `session`, `chatId`, `text`, and returned `WahaSendResult->providerMessageId === 'true_62812@c.us_ABC123'`.
2. `test_send_image_sends_base64_payload_with_caption`: fakes `POST */api/sendImage` returning `201` with `['id' => 'msg_img_1']`; asserts payload carries `session`, `chatId`, `caption`, and `file` (`mimetype`, `filename`, `data`).
3. `test_http_4xx_throws_deterministic_waha_client_exception`: fakes `422` response; asserts `WahaClientException` is thrown with HTTP status `422` and message does NOT contain `config('waha.api_key')`.
4. `test_connection_timeout_throws_ambiguous_timeout_exception`: fakes `ConnectionException` (simulating cURL read timeout); asserts `WahaAmbiguousTimeoutException` is thrown (NOT `WahaClientException`) — **pins Review Focus #3**.
5. `test_get_session_extracts_status_and_connected_phone_e164`: fakes `GET */api/sessions/rajahemat_cs_1` returning `['name' => 'rajahemat_cs_1', 'status' => 'WORKING', 'me' => ['id' => '6281234567890@c.us', 'pushName' => 'Rajahemat']]`; asserts `WahaSessionInfo` maps `status = 'working'`, `connectedWaId = '6281234567890@c.us'`, `connectedPhoneE164 = '+6281234567890'`.
6. `test_resolve_lid_returns_resolved_phone_or_null_on_404`: fakes `200` returning `['lid' => '12345@lid', 'pn' => '6281234567890@c.us']` -> returns `WahaResolvedContact(lid: '12345@lid', phoneE164: '+6281234567890', chatId: '6281234567890@c.us')`; fakes `404` -> returns `null` without throwing.
7. `test_get_recent_chat_messages_parses_outbound_messages_for_reconciliation`: fakes `GET */api/rajahemat_cs_1/chats/*/messages?limit=10` returning array of messages -> returns typed `WahaChatMessage[]` with `providerMessageId`, `fromMe`, `body`, `timestampUtc`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Unit/Domains/Waha/WahaHttpClientTest.php`
Expected: FAIL (classes not found).

- [ ] **Step 3: Implement DTOs, Exceptions, `WahaGatewayInterface`, `WahaHttpClient`, and service provider binding**

- `WahaHttpClient`: uses `Http::baseUrl($baseUrl)->withHeaders(['X-Api-Key' => $apiKey])->connectTimeout($connectTimeout)->timeout($timeout)->acceptJson()`.
- Error mapping:
  - Catch `Illuminate\Http\Client\ConnectionException` -> throw `WahaAmbiguousTimeoutException`.
  - Response `$response->status() >= 500` on send endpoints (`sendText`/`sendImage`) -> throw `WahaAmbiguousTimeoutException` (server may have forwarded to WhatsApp before failing response).
  - Response `$response->clientError()` (4xx) -> throw `WahaClientException` with sanitized error summary (never echoing API key or base64 image data).
- `AppServiceProvider::register()`: bind `WahaGatewayInterface::class` to `WahaHttpClient::class`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Unit/Domains/Waha/WahaHttpClientTest.php`
Expected: PASS (7 tests passing).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Waha/Contracts/ app/Domains/Waha/Data/ app/Domains/Waha/Exceptions/ app/Domains/Waha/Services/WahaHttpClient.php app/Providers/AppServiceProvider.php tests/Unit/Domains/Waha/WahaHttpClientTest.php
git commit -m "feat(waha): add WahaGatewayInterface, DTOs, exception taxonomy, and HTTP client"
```

---

### Task 4: WAHA Payload Normalizer & Non-Service Event Filter

**Files:**
- Create: `app/Domains/Waha/Data/NormalizedWahaEvent.php`
- Create: `app/Domains/Waha/Services/WahaPayloadNormalizer.php`
- Test: `tests/Unit/Domains/Waha/WahaPayloadNormalizerTest.php`

**Interfaces:**
- Consumes: none
- Produces:
  - `WahaPayloadNormalizer::normalize(array $rawPayload): NormalizedWahaEvent`
  - `NormalizedWahaEvent` readonly properties: `eventType` (`string`), `sessionName` (`string`), `dedupKey` (`string`, 64-char sha256), `providerMessageId` (`?string`), `externalChatId` (`?string`), `externalLid` (`?string`), `phoneE164` (`?string`), `fromMe` (`bool`), `body` (`?string`), `hasMedia` (`bool`), `mediaUrl` (`?string`), `mediaMimeType` (`?string`), `ackLevel` (`?int`), `sessionStatus` (`?string`), `providerTimestampUtc` (`CarbonImmutable`), `isIgnored` (`bool`), `ignoreReason` (`?string`)

- [ ] **Step 1: Write the failing test `tests/Unit/Domains/Waha/WahaPayloadNormalizerTest.php`**

Test assertions to write:
1. `test_normalizes_inbound_personal_text_message_and_generates_stable_dedup_key`: normalizes standard WAHA `message` event from `6281234567890@c.us`; asserts `fromMe === false`, `isIgnored === false`, `phoneE164 === '+6281234567890'`, `body === 'MENU'`, `providerTimestampUtc` parsed from epoch seconds in UTC, and repeated normalization yields identical 64-char `dedupKey`.
2. `test_normalizes_lid_chat_id_without_fake_phone_e164`: payload with `from: '10492837465@lid'` yields `externalChatId === '10492837465@lid'`, `externalLid === '10492837465@lid'`, `phoneE164 === null`, `isIgnored === false`.
3. `test_ignores_group_status_channel_and_malformed_payloads_safely` — **pins Review Focus #4**:
   - `@g.us` -> `isIgnored === true`, `ignoreReason === 'group_chat'`
   - `status@broadcast` -> `isIgnored === true`, `ignoreReason === 'status_broadcast'`
   - `@newsletter` -> `isIgnored === true`, `ignoreReason === 'newsletter_channel'`
   - missing `payload.from` / empty payload -> `isIgnored === true`, `ignoreReason === 'malformed_payload'` (no exception thrown!)
4. `test_normalizes_from_me_outbound_message_any_using_to_as_chat_id`: `event: 'message.any'` with `fromMe: true`, `from: '628999@c.us'`, `to: '628111@c.us'` extracts `externalChatId === '628111@c.us'`, `fromMe === true`, `isIgnored === false`.
5. `test_normalizes_message_ack_with_distinct_dedup_key_per_ack_level`: `event: 'message.ack'` with `ack: 2` vs `ack: 3` for the same `id` produces DIFFERENT `dedupKey` values so delivered and read ACKs are both processed.
6. `test_normalizes_session_status_event_and_handles_media_caption`: `event: 'session.status'` maps `WORKING` -> `working`, `SCAN_QR_CODE` -> `scan_qr`, `STOPPED` -> `disconnected`, `FAILED` -> `failed`; image message with `hasMedia: true`, `body: 'STOP'`, `media.url`, `media.mimetype` preserves caption as `body` and media metadata.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Unit/Domains/Waha/WahaPayloadNormalizerTest.php`
Expected: FAIL (classes not found).

- [ ] **Step 3: Implement `NormalizedWahaEvent` and `WahaPayloadNormalizer`**

- Handle WAHA `id` format variation across `GOWS`/`NOWEB`/`WEBJS` (`payload.id` string OR `payload.id._serialized` object).
- Deterministic `dedupKey`:
  - `message` / `message.any`: `hash('sha256', "{$session}|{$event}|{$providerMessageId}")` (note: unify `message` and `message.any` for same inbound `providerMessageId`? Use `"msg|{$session}|{$providerMessageId}"` so if both `message` and `message.any` are enabled in WAHA, the same message is STILL deduplicated to 1 event!).
  - `message.ack`: `hash('sha256', "ack|{$session}|{$providerMessageId}|{$ackLevel}")`.
  - `session.status`: `hash('sha256', "status|{$session}|{$status}|{$timestampBucket}")` (1-second bucket or provider event `id` if present).
- Extract `phoneE164`: only when chat ID ends with `@c.us` or `@s.whatsapp.net` and local part is numeric digits (`+{$digits}`). Never fabricate `phoneE164` from `@lid`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php artisan test tests/Unit/Domains/Waha/WahaPayloadNormalizerTest.php`
Expected: PASS (6 tests passing).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Waha/Data/NormalizedWahaEvent.php app/Domains/Waha/Services/WahaPayloadNormalizer.php tests/Unit/Domains/Waha/WahaPayloadNormalizerTest.php
git commit -m "feat(waha): add cross-engine payload normalizer and non-service event filter"
```

---

### Task 5: Internal Webhook Controller (HMAC Verification, Idempotency, Identity Mismatch Guard & Log Redactor)

**Files:**
- Create: `app/Domains/Waha/Logging/WahaLogRedactor.php`
- Create: `app/Domains/Waha/Http/Middleware/VerifyWahaHmacMiddleware.php`
- Create: `app/Domains/Waha/Http/Controllers/WahaWebhookController.php`
- Create: `app/Domains/Waha/Jobs/ProcessWahaEventJob.php`
- Modify: `routes/web.php` (or `routes/internal.php` registered in `bootstrap/app.php` without CSRF middleware)
- Modify: `config/logging.php` (attach `WahaLogRedactor` tap to default channels)
- Test: `tests/Unit/Domains/Waha/WahaLogRedactorTest.php`
- Test: `tests/Feature/Domains/Waha/WahaWebhookIngestTest.php`

**Interfaces:**
- Consumes:
  - `WahaPayloadNormalizer::normalize(array $rawPayload): NormalizedWahaEvent` (Task 4)
  - `WhatsappAccount`, `WebhookEvent` models (Task 1)
- Produces:
  - Route: `POST /internal/webhooks/waha` (middleware: `VerifyWahaHmacMiddleware`, no session/CSRF)
  - Job: `ProcessWahaEventJob(int $webhookEventId, NormalizedWahaEvent $event)` dispatched to queue `'inbound'`
  - Log Redactor: `WahaLogRedactor::__invoke(\Illuminate\Log\Logger $logger): void` redacting keys matching `/api[-_]?key|hmac|secret|authorization|qr|body|caption|message_text/i` and any inline occurrences of configured WAHA secrets

- [ ] **Step 1: Write the failing tests `tests/Unit/Domains/Waha/WahaLogRedactorTest.php` and `tests/Feature/Domains/Waha/WahaWebhookIngestTest.php`**

In `WahaLogRedactorTest.php` (**pins Review Focus #5**):
1. `test_redacts_secrets_qr_and_chat_body_from_log_context_and_message`: verifies `api_key`, `X-Api-Key`, `hmac_secret`, `qr`, `body`, `caption`, and raw env secret substring inside log message/context are all replaced with `[REDACTED]`.

In `WahaWebhookIngestTest.php`:
1. `test_rejects_missing_invalid_or_disallowed_algorithm_hmac_with_401` (**pins Review Focus #1**):
   - No `X-Webhook-Hmac` header -> `401`
   - Wrong signature -> `401`
   - Valid `md5` or `none` algorithm in `X-Webhook-Hmac-Algorithm` -> `401`
   - Signature computed on compacted JSON sent against whitespace-padded raw body -> `401`
   - Asserts `WebhookEvent::count() === 0` and `Queue::assertNothingPushed()`.
2. `test_accepts_valid_hmac_persists_event_and_dispatches_job_once_for_duplicate_webhooks` (**pins Review Focus #2**):
   - Sends identical signed `POST /internal/webhooks/waha` twice.
   - Both return `200`.
   - `WebhookEvent::count() === 1`.
   - `Queue::assertPushedOn('inbound', ProcessWahaEventJob::class, 1)`.
3. `test_quarantines_events_for_identity_mismatch_account_without_dispatching_job`:
   - Account has `connection_status = 'identity_mismatch'`.
   - Valid signed webhook returns `200`, persists `webhook_events.processing_status = 'ignored_identity_mismatch'`, and `Queue::assertNothingPushed()`.
4. `test_persists_ignored_group_event_as_ignored_without_dispatching_job`:
   - Valid signed webhook from `120363@g.us` returns `200`, persists `processing_status = 'ignored'`, and `Queue::assertNothingPushed()`.
5. `test_webhook_event_payload_meta_never_stores_raw_chat_body`:
   - Valid signed text message `'Rahasia pelanggan 12345'` -> asserts stored `webhook_events.payload_meta` JSON does NOT contain `'Rahasia pelanggan 12345'`, while preserving safe metadata (`event_type`, `provider_message_id`, `external_chat_id`, `from_me`, `has_media`, `ack_level`, `session_status`, `provider_timestamp_utc`).

- [ ] **Step 2: Run tests to verify they fail**

Run: `php artisan test tests/Unit/Domains/Waha/WahaLogRedactorTest.php tests/Feature/Domains/Waha/WahaWebhookIngestTest.php`
Expected: FAIL (classes/route not found).

- [ ] **Step 3: Implement `WahaLogRedactor`, `VerifyWahaHmacMiddleware`, `WahaWebhookController`, `ProcessWahaEventJob`, route & logging tap**

- `VerifyWahaHmacMiddleware`:
  - Reads `$secret = config('waha.webhook_hmac_secret')`; if empty -> `500` (fail closed!).
  - Reads `$algorithm = strtolower((string) $request->header('X-Webhook-Hmac-Algorithm', 'sha512'))`; if `!in_array($algorithm, ['sha512', 'sha256'], true)` -> `401`.
  - Computes `$expected = hash_hmac($algorithm, $request->getContent(), $secret)` and compares with `hash_equals($expected, strtolower((string) $request->header('X-Webhook-Hmac', '')))`.
- `WahaWebhookController::__invoke(Request $request)`:
  - Normalizes via `WahaPayloadNormalizer`.
  - Looks up `WhatsappAccount` by `waha_session_name`.
  - Determines initial `processing_status`: `ignored_identity_mismatch` if account status is `identity_mismatch`; `ignored` if `$normalized->isIgnored`; else `received`.
  - Inserts via `WebhookEvent::query()->insertOrIgnore([...])` (returning `0` on duplicate `dedup_key` -> immediately return `200 ['status' => 'duplicate']`).
  - Only when `$inserted === 1 && $status === 'received'`: query `$eventId = (int) WebhookEvent::where('dedup_key', $normalized->dedupKey)->value('id')` and dispatch `ProcessWahaEventJob::dispatch($eventId, $normalized)->onQueue('inbound')` (so raw customer text is never persisted inside `webhook_events.payload_meta`).

- [ ] **Step 4: Run tests to verify they pass**

Run: `php artisan test tests/Unit/Domains/Waha/WahaLogRedactorTest.php tests/Feature/Domains/Waha/WahaWebhookIngestTest.php`
Expected: PASS (all tests passing).

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Waha/Logging/ app/Domains/Waha/Http/ app/Domains/Waha/Jobs/ routes/ bootstrap/app.php config/logging.php tests/Unit/Domains/Waha/WahaLogRedactorTest.php tests/Feature/Domains/Waha/WahaWebhookIngestTest.php
git commit -m "feat(waha): add HMAC webhook ingestion, DB deduplication, mismatch guard, and log redactor"
```

---

### Task 6: Live 2-Session WAHA Engine Benchmark CLI (`waha:spike-verify`)

**Files:**
- Create: `app/Console/Commands/WahaSpikeVerifyCommand.php`
- Test: `tests/Feature/Console/WahaSpikeVerifyCommandTest.php`

**Interfaces:**
- Consumes: `WahaGatewayInterface` (Task 3)
- Produces:
  - Artisan command: `php artisan waha:spike-verify --sessions=uji_1,uji_2 --target=628...@c.us [--engine=GOWS] [--report=docs/superpowers/reports/waha-engine-benchmark.md]`
  - Structured Markdown benchmark report verifying: 2-session `WORKING` isolation, identity check, `sendText`, `sendImage` (with caption), `resolveLid` support, `getRecentChatMessages` support, and pass/fail summary to lock engine + Docker image tag.

- [ ] **Step 1: Write the failing test `tests/Feature/Console/WahaSpikeVerifyCommandTest.php`**

Test assertions to write:
1. `test_spike_verify_command_runs_all_checks_for_two_sessions_and_writes_report`: binds mock `WahaGatewayInterface` returning `WORKING` for `uji_1` and `uji_2`, valid `WahaSendResult` for text & image, valid `WahaChatMessage[]` for history, and `WahaResolvedContact` for LID test; runs `artisan('waha:spike-verify', [...])`; asserts exit code `0`, report file created containing both session names, engine name, and `PASS` table rows.
2. `test_spike_verify_command_returns_non_zero_when_session_is_not_working`: mocks `uji_2` returning `scan_qr`; asserts exit code `1` and report clearly marks `uji_2` as `ACTION_REQUIRED (SCAN_QR)`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Console/WahaSpikeVerifyCommandTest.php`
Expected: FAIL (`waha:spike-verify` command does not exist).

- [ ] **Step 3: Implement `WahaSpikeVerifyCommand`**

- Inject `WahaGatewayInterface`.
- For each session in `--sessions`: check `getSession()`, if `WORKING` and `--target` provided run `sendText`, `sendImage` (tiny embedded 1x1 PNG test asset), and `getRecentChatMessages`; if `--lid` provided also test `resolveLid`.
- Write Markdown table report (never writing API keys or QR bytes) to `--report` path. Return `self::SUCCESS` only when all sessions pass.

- [ ] **Step 4: Run full test suite to verify everything passes**

Run: `php artisan test`
Expected: PASS (all unit and feature tests across Tasks 1–6 passing with 0 failures).

- [ ] **Step 5: Commit**

```bash
git add app/Console/Commands/WahaSpikeVerifyCommand.php tests/Feature/Console/WahaSpikeVerifyCommandTest.php
git commit -m "feat(waha): add waha:spike-verify CLI for 2-session engine benchmark"
```

---

## Next Planned Subsystems (Separate Plans After Tahap 1 Lock)

Setelah Tahap 0 & Tahap 1 selesai (dan hasil uji empiris engine `GOWS` vs `NOWEB` mengunci image tag & perilaku `@lid`/history), rencana implementasi berikutnya akan disusun terpisah dalam `docs/superpowers/plans/`:
1. **Plan 2 — Tahap 2:** Auth, RBAC Policies, Manajemen Nomor/QR (`identity_mismatch` & `requires_manual_verification`) & Inbox Bersama 3 Kolom (balasan **teks + gambar/foto** & smart polling).
2. **Plan 3 — Tahap 3:** Konfigurasi Draf → Snapshot Imutabel, `AccountConfigValidator`, `ScheduleEvaluator` WIB, `MenuNavigator` + Katalog Live, & Mesin Auto-Reply 7-Tahap.
3. **Plan 4 — Tahap 4:** Kontak + Resolusi `@lid`, Persetujuan Promosi (`STOP` + CSV guard), & Mesin Broadcast (`$tries=1`, `FOR UPDATE SKIP LOCKED`, pacing, sweeper, rekonsiliasi `needs_review`).
4. **Plan 5 — Tahap 5:** Hardening Produksi HTTPS, Health Monitor, Backup/Restore + `app:post-restore-lock`, & Uji Regresi R-01..R-12.
