# Tahap 5 — Hardening Produksi, Kesehatan Sistem, Backup/Restore & Matriks Regresi R-01..R-12 Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Menyelesaikan kesiapan operasional produksi dan pilot terbatas: kunci pasca-restore (`app:post-restore-lock`), pruner retensi data aman kepatuhan (`app:prune-retention`), detak jantung Scheduler & sinkronisasi kesehatan WAHA 5-menitan (`waha:sync-health`), halaman Kesehatan Sistem & Audit Log khusus Pemilik, konfigurasi reverse proxy HTTPS produksi + skrip backup/restore terenkripsi + runbook DR, serta suite uji regresi terpusat penuh **R-01..R-12**.

**Architecture:** Domain baru `App\Domains\System` merangkum operasi pemeliharaan, kesehatan sistem (`SystemHealthService`), dan penelusuran `audit_logs` tanpa melanggar isolasi domain lain. Seluruh perintah pemeliharaan terdaftar di `routes/console.php` dengan `withoutOverlapping()` dan heartbeat Cache/Redis tiap menit. Lapisan produksi menambahkan override `docker-compose.prod.yml` + `docker/caddy/Caddyfile` (TLS otomatis & blokir `/internal/*`) serta skrip shell `scripts/backup.sh` & `scripts/restore.sh` yang mewajibkan `app:post-restore-lock` sebelum worker dinyalakan kembali.

**Tech Stack:** Laravel 13 (PHP 8.5), Inertia.js v3 + React 19 + TypeScript + Tailwind v4, PostgreSQL 16 (`pg_dump`/`pg_restore`), Redis 7 (Cache heartbeat + queue), Caddy 2 (HTTPS edge reverse proxy), OpenSSL AES-256-CBC (PBKDF2) untuk enkripsi backup.

**Spec:** [2026-12-02-rajahemat-waha-bot-final-design.md](file:///e:/Project/WhatsBOT/docs/superpowers/specs/2026-12-02-rajahemat-waha-bot-final-design.md) (Bagian 3.2, 5.1, 6 Modul 1 & 8, 7.1–7.3, 8, 8.1 Matriks Regresi R-01..R-12).

## Global Constraints

- Seluruh endpoint Kesehatan Sistem (`/health`, `POST /health/sync-sessions`) dan Audit Log (`/audit-logs`) **khusus Pemilik (`owner`)** — Admin menerima `403 Forbidden`.
- `waha:sync-health` (setiap 5 menit) memperbarui `last_seen_at`, `connection_status`, dan `connected_phone_e164`, namun **dilarang keras** menghapus `requires_manual_verification = true` secara otomatis.
- `app:post-restore-lock` mengunci seluruh nomor (`requires_manual_verification = true`) dan menjeda seluruh kampanye `running`/`queued` (`paused_reason = 'post_restore_lock'`) agar tidak ada pesan keluar otomatis pasca-restore.
- Retensi default (`config/retention.php`): `webhook_events` 30 hari, `media_assets` 90 hari (kecuali masih dipakai kampanye aktif), `messages` 365 hari; **`consent_histories` & `audit_logs` bersifat PERMANEN** (tidak pernah dihapus oleh pruner).
- Tidak ada rahasia (`WAHA_API_KEY`, `WAHA_WEBHOOK_HMAC_SECRET`, `BACKUP_ENCRYPTION_KEY`, isi chat, atau QR base64) yang tercetak di stdout skrip, log aplikasi, maupun `audit_logs`.
- Reverse proxy produksi wajib memblokir `/internal/*` dan `/index.php/*` (`404`) dari trafik publik dan memaksa HTTPS (`80 -> 443`).
- Pada Windows PowerShell lokal, jalankan `npm.cmd`/`npx.cmd`, gunakan `php vendor/bin/phpunit <path>` untuk test terarah, dan pasang `NotificationTimeoutSeconds` pada setiap perintah test/build.

## Review Focus

1. **`app:post-restore-lock` diikuti `waha:sync-health` saat sesi WAHA masih `WORKING`:** Semua akun tetap terkunci (`requires_manual_verification = true`), semua kampanye `running`/`queued` berpindah ke `paused` (`paused_reason = 'post_restore_lock'`) beserta penerima `pending` → `paused`, dan `waha:sync-health` tidak membuka kunci verifikasi otomatis (diuji pada Task 1 & Task 2).
2. **`app:prune-retention` menghadapi media kedaluwarsa milik kampanye aktif & tabel permanen (`consent_histories`, `audit_logs`):** Media yang masih dirujuk kampanye `draft`/`scheduled`/`queued`/`running`/`paused` wajib dilewati, media kedaluwarsa yang tidak aktif dihapus dari disk `private_media` + DB, dan 0 baris dihapus dari `consent_histories` maupun `audit_logs` (diuji pada Task 1).
3. **Satu sesi WAHA error/unreachable saat `waha:sync-health` berjalan pada 2+ nomor:** Error satu sesi harus diisolasi per akun sehingga sinkronisasi akun sehat lainnya tetap sukses (diuji pada Task 2).
4. **Akses Admin ke `/health`, `POST /health/sync-sessions`, dan `/audit-logs`, serta ketiadaan/keterlambatan Redis heartbeat:** Admin wajib ditolak `403`; dashboard kesehatan menampilkan peringatan merah saat heartbeat hilang atau > 120 detik tanpa error 500 (diuji pada Task 3 & Task 4).
5. **Kepatuhan skrip operasional & reverse proxy (`Caddyfile`, `backup.sh`, `restore.sh`):** `Caddyfile` memblokir `/internal/*` & `/index.php/*`, `backup.sh` memakai `set -euo pipefail` + enkripsi wajib (`BACKUP_ENCRYPTION_KEY`) + retensi 14 hari + checksum SHA-256, dan `restore.sh` menghentikan worker/scheduler terlebih dahulu lalu menjalankan `php artisan app:post-restore-lock` sebelum menyalakan worker kembali (diuji via static/content assertions pada Task 5).

---

## File Map

### Ops Commands & Retention Config (Tasks 1–2)
- Create: `config/retention.php`
- Create: `app/Console/Commands/PostRestoreLockCommand.php`
- Create: `app/Console/Commands/PruneRetentionCommand.php`
- Create: `app/Console/Commands/SchedulerHeartbeatCommand.php`
- Create: `app/Console/Commands/WahaSyncHealthCommand.php`
- Modify: `routes/console.php` (jadwal 1-menitan heartbeat + `campaigns:tick`, 5-menitan `waha:sync-health`, harian `app:prune-retention`)

### System Health & Audit Log Backend (Task 3)
- Create: `app/Domains/System/Services/SystemHealthService.php`
- Create: `app/Domains/System/Http/Controllers/SystemHealthController.php`
- Create: `app/Domains/System/Http/Controllers/AuditLogController.php`
- Modify: `routes/web.php`

### System Health & Audit Log UI (Task 4)
- Create: `resources/js/pages/Health/Index.tsx`
- Create: `resources/js/pages/AuditLogs/Index.tsx`
- Modify: `resources/js/layouts/AppLayout.tsx`
- Modify: `tests/Feature/Ui/InertiaPagesRenderTest.php`

### Production Proxy, Backup/Restore Scripts & DR Runbook (Task 5)
- Create: `docker/caddy/Caddyfile`
- Create: `docker-compose.prod.yml`
- Create: `scripts/backup.sh`
- Create: `scripts/restore.sh`
- Create: `docs/ops/PRODUCTION-DEPLOYMENT-AND-DR-RUNBOOK.md`
- Modify: `.env.docker.example` (tambah variabel `APP_DOMAIN`, `BACKUP_ENCRYPTION_KEY`, `RETENTION_*_DAYS`)

### Full Critical Regression Matrix R-01..R-12 (Task 6)
- Create: `tests/Feature/Regression/CriticalRegressionMatrixTest.php`

---

### Task 1: Post-Restore Lock (`app:post-restore-lock`) & Retention Pruner (`config/retention.php`, `app:prune-retention`)

**Files:**
- Create: `config/retention.php`
- Create: `app/Console/Commands/PostRestoreLockCommand.php`
- Create: `app/Console/Commands/PruneRetentionCommand.php`
- Test: `tests/Feature/Domains/System/PostRestoreAndRetentionCommandsTest.php`

**Interfaces:**
- Consumes: `WhatsappAccount`, `Campaign`, `CampaignRecipient`, `WebhookEvent`, `MediaAsset`, `Message`, `ConsentHistory`, `AuditLog`, `Storage::disk('private_media')`
- Produces:
  - `config/retention.php`: keys `webhook_events_days` (default `30`), `media_assets_days` (default `90`), `messages_days` (default `365`)
  - `php artisan app:post-restore-lock [--dry-run]`
  - `php artisan app:prune-retention [--dry-run]`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/System/PostRestoreAndRetentionCommandsTest.php` asserting:
1. `app:post-restore-lock`: locks all `whatsapp_accounts` (`requires_manual_verification = true`), pauses all `running`/`queued` campaigns (`paused_reason = 'post_restore_lock'`), moves their `pending` recipients → `paused`, leaves `draft`/`completed` campaigns untouched, writes `AuditLog` (`system.post_restore_lock`), and `--dry-run` mutates nothing.
2. `app:prune-retention`: deletes `webhook_events` > 30d, `messages` > 365d, and expired `media_assets` (> 90d / `expires_at < now`) from both `private_media` disk & DB; **preserves** expired `media_assets` still referenced by an active (`draft`/`scheduled`/`queued`/`running`/`paused`) campaign; **NEVER** deletes any rows from `consent_histories` or `audit_logs` even if > 5 years old; writes `AuditLog` (`system.retention_pruned`).

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/PostRestoreAndRetentionCommandsTest.php`
Expected: FAIL with command not found.

- [ ] **Step 3: Create `config/retention.php`, `PostRestoreLockCommand`, and `PruneRetentionCommand`**

Wrap `post-restore-lock` mutations in `DB::transaction()`. In `PruneRetentionCommand`, resolve protected `media_asset_id`s from active campaigns first, delete storage files via `Storage::disk($asset->disk)->delete($asset->storage_path)`, then delete DB rows in chunks; never query or delete `consent_histories` or `audit_logs`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/PostRestoreAndRetentionCommandsTest.php`
Expected: PASS (2/2 tests).

- [ ] **Step 5: Commit**

```powershell
git add config/retention.php app/Console/Commands/PostRestoreLockCommand.php app/Console/Commands/PruneRetentionCommand.php tests/Feature/Domains/System/PostRestoreAndRetentionCommandsTest.php
git commit -m "feat(ops): add app:post-restore-lock and compliance-safe app:prune-retention commands"
```

---

### Task 2: Scheduler Heartbeat & 5-Minute WAHA Health Sync (`system:heartbeat`, `waha:sync-health`)

**Files:**
- Create: `app/Console/Commands/SchedulerHeartbeatCommand.php`
- Create: `app/Console/Commands/WahaSyncHealthCommand.php`
- Modify: `routes/console.php`
- Test: `tests/Feature/Domains/System/HeartbeatAndHealthSyncTest.php`

**Interfaces:**
- Consumes: `WhatsappAccountSessionService::syncSessionStatus()`, `WhatsappAccount`, `Cache`
- Produces:
  - `SchedulerHeartbeatCommand::CACHE_KEY = 'system:scheduler:heartbeat'`
  - `php artisan system:heartbeat` (writes UTC ISO timestamp to Cache for 24h)
  - `php artisan waha:sync-health` (iterates all `WhatsappAccount`, isolates errors per account, never clears `requires_manual_verification`)
  - Schedules in `routes/console.php`: `system:heartbeat` (`everyMinute`), `campaigns:tick` (`everyMinute()->withoutOverlapping()`), `waha:sync-health` (`everyFiveMinutes()->withoutOverlapping()`), `app:prune-retention` (`dailyAt('02:30')->timezone('Asia/Jakarta')->withoutOverlapping()`)

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/System/HeartbeatAndHealthSyncTest.php` asserting:
1. `artisan('system:heartbeat')` exits `0` and writes a valid UTC ISO-8601 timestamp to `Cache::get(SchedulerHeartbeatCommand::CACHE_KEY)`.
2. `artisan('waha:sync-health')` syncs Account #1 (updates `last_seen_at`, `connection_status`, `connected_phone_e164`) while **keeping `requires_manual_verification = true`** (even after `app:post-restore-lock`!), AND isolates an exception thrown for Account #2 (marks Account #2 `disconnected` without aborting Account #1 and without clearing Account #2's verification lock).
3. `routes/console.php` registers all 4 scheduled commands (`system:heartbeat`, `campaigns:tick`, `waha:sync-health`, `app:prune-retention`).

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/HeartbeatAndHealthSyncTest.php`
Expected: FAIL with command not found.

- [ ] **Step 3: Implement `SchedulerHeartbeatCommand`, `WahaSyncHealthCommand`, and update `routes/console.php`**

In `WahaSyncHealthCommand`, wrap each `$sessionService->syncSessionStatus($account)` in `try { ... } catch (Throwable) { $account->update(['connection_status' => WhatsappAccount::STATUS_DISCONNECTED]); }` so an offline/errored session never halts syncing healthy sessions and never clears `requires_manual_verification`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/HeartbeatAndHealthSyncTest.php`
Expected: PASS (3/3 tests).

- [ ] **Step 5: Commit**

```powershell
git add app/Console/Commands/SchedulerHeartbeatCommand.php app/Console/Commands/WahaSyncHealthCommand.php routes/console.php tests/Feature/Domains/System/HeartbeatAndHealthSyncTest.php
git commit -m "feat(ops): add scheduler heartbeat, 5-minute WAHA health sync, and production schedule"
```

---

### Task 3: `SystemHealthService`, `SystemHealthController` & `AuditLogController` (Owner-Only)

**Files:**
- Create: `app/Domains/System/Services/SystemHealthService.php`
- Create: `app/Domains/System/Http/Controllers/SystemHealthController.php`
- Create: `app/Domains/System/Http/Controllers/AuditLogController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Domains/System/SystemHealthAndAuditLogHttpTest.php`

**Interfaces:**
- Consumes: `SchedulerHeartbeatCommand::CACHE_KEY`, `WhatsappAccountSessionService`, `WhatsappAccount`, `WebhookEvent`, `Campaign`, `CampaignRecipient`, `AuditLog`, `failed_jobs` table, `config/retention.php`
- Produces:
  - `SystemHealthService::snapshot(): array` (`scheduler`, `queues`, `accounts`, `campaigns`, `retention`)
  - Routes (Owner-only `403` for Admin):
    - `GET /health` (`health.index`)
    - `POST /health/sync-sessions` (`health.sync-sessions`)
    - `GET /audit-logs` (`audit-logs.index`)

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/System/SystemHealthAndAuditLogHttpTest.php` asserting:
1. Admin gets `403 Forbidden` on `GET /health`, `POST /health/sync-sessions`, and `GET /audit-logs`.
2. `SystemHealthService::snapshot()` reports:
   - `scheduler.status === 'missing'` when Cache key absent; `'healthy'` when age ≤ 120s; `'stale'` when age > 120s.
   - Accurate counts of `failed_jobs`, `webhook_failed_24h`, `webhook_deferred_ack`, `paused_campaigns`, `error_campaigns`, `needs_review_recipients`, and per-account statuses.
3. Owner `POST /health/sync-sessions` invokes `waha:sync-health` and redirects with success flash.
4. Owner `GET /audit-logs` supports filtering by `action`, `account_id`, and `search`, ordered newest-first.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/SystemHealthAndAuditLogHttpTest.php`
Expected: FAIL with 404 / class not found.

- [ ] **Step 3: Implement `SystemHealthService`, `SystemHealthController`, `AuditLogController`, and register routes in `routes/web.php`**

Guard both controllers via `abort_unless($request->user()?->isOwner() === true, 403)` (or `Gate::authorize('viewAny', User::class)` — let's use explicit Owner check `$request->user()->isOwner()` consistently). Keep `AuditLogController` query PostgreSQL/SQLite-safe (`LOWER(...) LIKE ?`).

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/SystemHealthAndAuditLogHttpTest.php`
Expected: PASS (4/4 tests).

- [ ] **Step 5: Commit**

```powershell
git add app/Domains/System/ routes/web.php tests/Feature/Domains/System/SystemHealthAndAuditLogHttpTest.php
git commit -m "feat(system): add owner-only System Health dashboard and Audit Log backend endpoints"
```

---

### Task 4: Antarmuka React/Inertia — Kesehatan Sistem (`Health/Index.tsx`) & Audit Log (`AuditLogs/Index.tsx`)

**Files:**
- Create: `resources/js/pages/Health/Index.tsx`
- Create: `resources/js/pages/AuditLogs/Index.tsx`
- Modify: `resources/js/layouts/AppLayout.tsx`
- Modify: `tests/Feature/Ui/InertiaPagesRenderTest.php`

**Interfaces:**
- Consumes: Inertia props from `SystemHealthController::index()` and `AuditLogController::index()`
- Produces:
  - `AppLayout.tsx`: Owner nav links `Kesehatan` (`/health`) and `Audit Log` (`/audit-logs`)
  - `Health/Index.tsx`: Banner status Scheduler Heartbeat (hijau/merah > 2 menit), ringkasan antrean/failed jobs/webhook error 24 jam, kartu status tiap nomor WAHA (Working/Scan QR/Terputus/Identity Mismatch/Perlu Verifikasi + tautan cepat ke `/accounts`), ringkasan kampanye tertahan & penerima `needs_review` (+ tautan ke `/campaigns`), ringkasan retensi data, tombol **Sinkronkan Semua Sesi WAHA**, dan auto-refresh 15 detik saat tab aktif
  - `AuditLogs/Index.tsx`: Filter aksi, nomor WA, pencarian, tabel log audit dengan waktu WIB, aktor, aksi, subjek, IP, dan metadata non-sensitif yang diformat rapi

- [ ] **Step 1: Write the failing test**

Extend `tests/Feature/Ui/InertiaPagesRenderTest.php` asserting Owner renders `Health/Index` on `GET /health` and `AuditLogs/Index` on `GET /audit-logs`, while Admin receives `403` on both.

- [ ] **Step 2: Implement `Health/Index.tsx`, `AuditLogs/Index.tsx`, and update `AppLayout.tsx`**

Follow existing Tailwind v4 + TypeScript design tokens (`emerald`/`amber`/`rose`/`slate`), WIB formatting via `formatWibTime()`, and loading/disabled state on the sync button.

- [ ] **Step 3: Run verification (`tsc`, `vite build`, `InertiaPagesRenderTest`)**

Run:
```powershell
npx.cmd tsc --noEmit; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }; npm.cmd run build; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }; php vendor/bin/phpunit tests/Feature/Ui/InertiaPagesRenderTest.php
```
Expected: `tsc` 0 errors, `vite build` exit 0, `InertiaPagesRenderTest` PASS.

- [ ] **Step 4: Commit**

```powershell
git add resources/js/ tests/Feature/Ui/InertiaPagesRenderTest.php
git commit -m "feat(ui): add System Health dashboard and Audit Log explorer Inertia pages"
```

---

### Task 5: Production HTTPS Reverse Proxy, Encrypted Backup/Restore Scripts & DR/Pilot Runbook

**Files:**
- Create: `docker/caddy/Caddyfile`
- Create: `docker-compose.prod.yml`
- Create: `scripts/backup.sh`
- Create: `scripts/restore.sh`
- Create: `docs/ops/PRODUCTION-DEPLOYMENT-AND-DR-RUNBOOK.md`
- Modify: `.env.docker.example`
- Test: `tests/Feature/Domains/System/ProductionOpsArtifactsTest.php`

**Interfaces:**
- Consumes: `docker-compose.yml`, `docker/nginx/default.conf`, `app:post-restore-lock`, `config/retention.php`
- Produces:
  - `docker/caddy/Caddyfile`: automatic HTTPS for `{$APP_DOMAIN}`, blocks `/internal/*` and `/index.php/*` (`404`), sets security headers (`Strict-Transport-Security`, `X-Content-Type-Options`, `X-Frame-Options`, `Referrer-Policy`), forwards to `nginx:80`
  - `docker-compose.prod.yml`: adds `caddy` edge service (ports 80/443, `caddy_data`/`caddy_config` volumes), overrides `nginx` to have no direct host port binding (`ports: !reset []`), enforces `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`
  - `scripts/backup.sh`: `set -euo pipefail`, requires `BACKUP_ENCRYPTION_KEY`, dumps PostgreSQL via `pg_dump -Fc` encrypted with `openssl enc -aes-256-cbc -pbkdf2 -salt`, archives `private_media` volume encrypted, generates `.sha256` checksums, prunes backups older than 14 days, logs only sanitized status
  - `scripts/restore.sh`: `set -euo pipefail`, stops `worker-high`, `worker-broadcast`, and `scheduler` FIRST, verifies `.sha256`, decrypts & restores PostgreSQL + `private_media`, runs `php artisan app:post-restore-lock` BEFORE restarting workers/scheduler, prints post-restore verification checklist
  - `docs/ops/PRODUCTION-DEPLOYMENT-AND-DR-RUNBOOK.md`: full Indonesian VPS deployment, 2-session WAHA spike verification, cron backup setup, <15-minute DR restore drill, and emergency campaign halt runbook

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/System/ProductionOpsArtifactsTest.php` asserting:
1. `docker/caddy/Caddyfile` exists, blocks `/internal/*` and `/index.php/*`, sets HSTS/security headers, and proxies to `nginx:80`.
2. `docker-compose.prod.yml` defines `caddy` on `80:80`/`443:443`, resets `nginx` host ports, and sets `APP_DEBUG` false + `SESSION_SECURE_COOKIE` true.
3. `scripts/backup.sh` uses `set -euo pipefail`, requires `BACKUP_ENCRYPTION_KEY`, uses `openssl enc -aes-256-cbc -pbkdf2`, `pg_dump`, `sha256sum`, and 14-day retention pruning (`-mtime +14`).
4. `scripts/restore.sh` uses `set -euo pipefail`, stops `worker-high worker-broadcast scheduler` BEFORE `pg_restore`, verifies `sha256sum -c`, runs `php artisan app:post-restore-lock` BEFORE starting workers back up.
5. `docs/ops/PRODUCTION-DEPLOYMENT-AND-DR-RUNBOOK.md` exists and covers backup, restore + `app:post-restore-lock`, WAHA 2-session verification, and <15-minute DR checklist.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/ProductionOpsArtifactsTest.php`
Expected: FAIL because files do not exist yet.

- [ ] **Step 3: Create `Caddyfile`, `docker-compose.prod.yml`, `scripts/backup.sh`, `scripts/restore.sh`, `.env.docker.example` additions, and `PRODUCTION-DEPLOYMENT-AND-DR-RUNBOOK.md`**

Ensure all shell scripts use Unix LF line endings (`\n`) so they run directly on Linux VPS hosts without `^M` errors!

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/System/ProductionOpsArtifactsTest.php`
Expected: PASS (5/5 tests).

- [ ] **Step 5: Commit**

```powershell
git add docker/caddy/Caddyfile docker-compose.prod.yml scripts/ .env.docker.example docs/ops/PRODUCTION-DEPLOYMENT-AND-DR-RUNBOOK.md tests/Feature/Domains/System/ProductionOpsArtifactsTest.php
git commit -m "feat(ops): add production Caddy HTTPS proxy, encrypted backup/restore scripts, and DR runbook"
```

---

### Task 6: Suite Uji Regresi Penuh Matriks R-01..R-12 (`CriticalRegressionMatrixTest`)

**Files:**
- Create: `tests/Feature/Regression/CriticalRegressionMatrixTest.php`

**Interfaces:**
- Consumes: Full application stack across Tahap 1–5 (`WahaWebhookController`, `InboundEventHandler`, `AutoReplyEngine`, `SendBotReplyJob`, `InboxService`, `WhatsappAccountSessionService`, `AccountConfigPublisher`, `ConsentService`, `CampaignLifecycleService`, `ProcessCampaignNextRecipientJob`, `CampaignOrchestratorService`, `CampaignReconciliationService`, `app:post-restore-lock`, `waha:sync-health`)
- Produces: 12 explicitly named test methods (`test_r01_...` through `test_r12_...`) plus `test_post_restore_lock_blocks_outbound_even_after_waha_health_sync` verifying every critical regression scenario from Spec Section 8.1 in one auditable suite.

- [ ] **Step 1: Write `tests/Feature/Regression/CriticalRegressionMatrixTest.php`**

Cover every row in Spec Section 8.1:
- `test_r01_duplicate_webhook_saves_message_once_and_replies_once`
- `test_r02_worker_timeout_and_stuck_crash_move_recipient_to_needs_review_with_zero_auto_retry`
- `test_r03_scheduler_restart_releases_due_scheduled_campaign_once_without_duplicate_recipients`
- `test_r04_session_disconnect_mid_campaign_pauses_recipient_and_campaign_without_auto_resume`
- `test_r05_stop_command_from_lid_links_contact_opts_out_and_cancels_scheduled_recipients`
- `test_r06_admin_takeover_cancels_queued_bot_reply_before_waha_send`
- `test_r07_concurrent_broadcast_workers_prevent_double_send_via_session_lock`
- `test_r08_wrong_phone_qr_scan_triggers_identity_mismatch_stops_waha_and_blocks_ingest`
- `test_r09_stale_inbound_message_skips_auto_reply_but_still_processes_stop`
- `test_r10_unauthorized_admin_blocked_403_across_accounts_inbox_media_and_campaigns`
- `test_r11_early_from_me_and_early_ack_merge_cleanly_without_unique_error_or_lost_ack`
- `test_r12_draft_config_edits_never_affect_live_published_snapshot_until_published`
- `test_post_restore_lock_blocks_outbound_even_after_waha_health_sync`

- [ ] **Step 2: Run full regression suite + full project verification**

Run:
```powershell
php vendor/bin/phpunit tests/Feature/Regression/CriticalRegressionMatrixTest.php
```
Expected: PASS (13/13 tests).

Then run full project fresh verification:
```powershell
npx.cmd tsc --noEmit; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }; npm.cmd run build; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }; php artisan test --do-not-cache-result
```
Expected: `tsc` 0 errors, `vite build` exit 0, 100% PHPUnit tests passed.

- [ ] **Step 3: Commit**

```powershell
git add tests/Feature/Regression/CriticalRegressionMatrixTest.php
git commit -m "test(regression): add complete R-01..R-12 critical regression matrix test suite"
```
