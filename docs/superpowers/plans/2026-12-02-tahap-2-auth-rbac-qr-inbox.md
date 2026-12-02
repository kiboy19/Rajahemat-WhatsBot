# Tahap 2: Autentikasi, RBAC, Manajemen Nomor/QR & Inbox Bersama (Teks + Gambar/Foto) Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun autentikasi & otorisasi berbasis peran (`owner`/`admin` per nomor), manajemen akun WhatsApp + QR + guard identitas/verifikasi manual, persistensi event webhook WAHA (kontak `@lid`, percakapan, pesan, ACK, media masuk), serta Inbox Bersama 3 kolom dengan fitur ambil alih, kembalikan ke bot, smart polling, dan balasan **teks maupun gambar/foto (+ caption)**.

**Architecture:** Seluruh otorisasi ditegakkan di server melalui Laravel Policies (`WhatsappAccountPolicy`, `ConversationPolicy`, `MediaAssetPolicy`, `UserPolicy`). Event masuk dari WAHA diproses di `ProcessWahaEventJob` (queue `inbound`) dengan resolusi `@lid`, penguncian percakapan (`Cache::lock`), dan proteksi race condition `fromMe`/`message.ack`. Balasan admin (teks atau gambar privat ≤ 5 MB) selalu terikat ke `conversations.whatsapp_account_id` dan dikirim melalui `SendAdminReplyJob` (queue `admin`, `$tries = 1`). Antarmuka dibangun dengan React 19 + TypeScript + Inertia.js + Tailwind CSS v4.

**Tech Stack:** PHP 8.5+, Laravel 13, Inertia.js v3 + React 19 + TypeScript + Tailwind CSS v4, PostgreSQL 16 (produksi) & SQLite in-memory (test lokal), Redis 7 (`Cache::lock` / Queue), `WahaGatewayInterface` (Tahap 1), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-02-rajahemat-waha-bot-final-design.md`

## Global Constraints

- Seluruh timestamp database disimpan dalam UTC; tampilan antarmuka menggunakan `Asia/Jakarta` (WIB).
- Peran `owner` berwenang atas seluruh nomor, QR, verifikasi sesi, dan manajemen pengguna; peran `admin` **hanya** dapat mengakses inbox, membalas, dan melihat media pada nomor yang terdaftar di `whatsapp_account_user` (pelanggaran wajib `403 Forbidden`).
- Nomor pengirim balasan admin selalu berasal dari `conversations.whatsapp_account_id` di server (tidak pernah menerima override dari input klien).
- Admin wajib bisa mengirim **gambar/foto (+ caption opsional)** dari Inbox: validasi MIME aktual `image/jpeg`, `image/png`, `image/webp`, ukuran maksimal `5 MB` (`5242880` byte), disimpan di disk `private_media` dengan nama acak UUID.
- Media masuk pelanggan (gambar/PDF ≤ `5 MB`) diunduh **hanya** dari origin `config('waha.base_url')` (anti-SSRF); media lain (video/audio/stiker atau > `5 MB`) disimpan sebagai `media_placeholder` tanpa menggagalkan webhook.
- Sesi dengan `connection_status = 'identity_mismatch'` atau `requires_manual_verification = true` dilarang mengirim pesan keluar; sinkronisasi status periodik **tidak boleh** menghapus `requires_manual_verification` secara otomatis.
- `SendAdminReplyJob` wajib `$tries = 1`: `WahaAmbiguousTimeoutException` menandai pesan `needs_review` (dilarang auto-retry).
- Log aplikasi & `audit_logs` tidak boleh menyimpan isi chat pelanggan, QR base64, maupun rahasia WAHA.

## Review Focus

- **Cross-number media IDOR (`GET /media/{mediaAsset}`):** Admin yang hanya ditugaskan ke Nomor A mencoba mengakses `MediaAsset` milik percakapan di Nomor B wajib ditolak `403 Forbidden` (dipin di Task 3).
- **SSRF via `media.url` webhook yang dimanipulasi:** Webhook membawa `media.url` ke host di luar `config('waha.base_url')` (mis. `http://169.254.169.254/...` atau `http://postgres:5432`) wajib ditolak tanpa melakukan request HTTP keluar dan jatuh aman ke `media_placeholder` (dipin di Task 3).
- **Bypass kunci verifikasi pasca-restore / onboarding:** Memanggil `syncSessionStatus()` atau menerima webhook `session.status = WORKING` saat `requires_manual_verification = true` tidak boleh mengubah flag tersebut menjadi `false` secara otomatis (dipin di Task 4).
- **Race condition webhook `fromMe` datang sebelum respons HTTP `SendAdminReplyJob` (R-11):** Jika webhook `message.any` (`fromMe = true`) menyisipkan baris `system_external` dengan `provider_message_id = X` sebelum `SendAdminReplyJob` menyimpan `X`, job wajib menggabungkannya secara transaksional menjadi 1 baris `admin` tanpa error UNIQUE constraint (dipin di Task 6).
- **Akun user nonaktif (`is_active = false`) & balasan pada akun belum terverifikasi:** User nonaktif wajib ditolak saat login maupun saat mengakses rute terautentikasi; balasan admin pada akun dengan `requires_manual_verification = true` atau status bukan `working` wajib ditolak `422` (dipin di Task 2 & Task 6).

---

## File Structure

- **Database & Models:**
  - `database/migrations/2026_12_02_100001_add_role_and_is_active_to_users_table.php`
  - `database/migrations/2026_12_02_100002_create_whatsapp_account_user_table.php`
  - `database/migrations/2026_12_02_100003_create_media_assets_table.php`
  - `database/migrations/2026_12_02_100004_create_contacts_table.php`
  - `database/migrations/2026_12_02_100005_create_conversations_table.php`
  - `database/migrations/2026_12_02_100006_create_messages_table.php`
  - `app/Models/User.php` (modify: `role`, `is_active`, `isOwner()`, `isAdmin()`, `assignedWhatsappAccounts()`, `canAccessWhatsappAccount()`)
  - `app/Models/WhatsappAccount.php` (modify: `assignedAdmins()`, `contacts()`, `conversations()`)
  - `app/Models/MediaAsset.php`, `app/Models/Contact.php`, `app/Models/Conversation.php`, `app/Models/Message.php`
  - `database/seeders/DatabaseSeeder.php` (modify: default owner seed untuk dev lokal)
- **Auth, RBAC & Policies:**
  - `app/Http/Middleware/EnsureUserIsActiveMiddleware.php`
  - `app/Http/Controllers/AuthController.php`
  - `app/Http/Controllers/UserManagementController.php` (owner-only CRUD user & penugasan nomor)
  - `app/Policies/WhatsappAccountPolicy.php`, `app/Policies/ConversationPolicy.php`, `app/Policies/MediaAssetPolicy.php`, `app/Policies/UserPolicy.php`
- **Private Media (`app/Domains/Media/`):**
  - `app/Domains/Media/Services/PrivateMediaService.php`
  - `app/Domains/Media/Http/Controllers/MediaController.php`
- **WhatsApp Account & QR Management (`app/Domains/Waha/`):**
  - `app/Domains/Waha/Services/WhatsappAccountSessionService.php`
  - `app/Domains/Waha/Http/Controllers/WhatsappAccountController.php`
- **Inbound Persistence & Inbox Domain (`app/Domains/Inbox/`):**
  - `app/Domains/Inbox/Services/ContactResolverService.php` (`@lid` resolution + linking ke `phone_e164`)
  - `app/Domains/Inbox/Services/InboundEventHandler.php` (dipanggil `ProcessWahaEventJob` untuk `message`, `message.any`, `message.ack`, `session.status`)
  - `app/Domains/Inbox/Services/InboxService.php` (`takeover`, `releaseToBot`, `queueAdminReply`, `markRead`)
  - `app/Domains/Inbox/Jobs/SendAdminReplyJob.php` (queue `admin`, `$tries = 1`, teks & gambar, R-11 reconciliation)
  - `app/Domains/Inbox/Http/Controllers/InboxController.php`
  - Modify: `app/Domains/Waha/Jobs/ProcessWahaEventJob.php` (delegate ke `InboundEventHandler`)
- **Inertia React Frontend (`resources/`):**
  - `tsconfig.json`, `resources/views/app.blade.php`, `app/Http/Middleware/HandleInertiaRequests.php`
  - `resources/js/app.tsx`, `resources/js/types/index.ts`, `resources/js/hooks/useInboxPolling.ts`
  - `resources/js/layouts/AppLayout.tsx`
  - `resources/js/pages/Auth/Login.tsx`
  - `resources/js/pages/Accounts/Index.tsx` (daftar nomor, modal QR, konfirmasi/aktivasi, penugasan admin)
  - `resources/js/pages/Inbox/Index.tsx` (layout 3 kolom, filter nomor & mode, kirim teks + unggah gambar/foto + preview, tombol Ambil Alih / Kembalikan ke Bot)
  - `resources/js/pages/Users/Index.tsx` (manajemen user & penugasan nomor oleh owner)
- **Tests (`tests/`):**
  - `tests/Feature/Domains/Inbox/Phase2SchemaAndModelsTest.php`
  - `tests/Feature/Auth/AuthAndRbacPolicyTest.php`
  - `tests/Feature/Domains/Media/PrivateMediaAccessAndSsrfTest.php`
  - `tests/Feature/Domains/Waha/WhatsappAccountSessionFlowTest.php`
  - `tests/Feature/Domains/Inbox/InboundWebhookPersistenceTest.php`
  - `tests/Feature/Domains/Inbox/AdminInboxReplyAndTakeoverTest.php`
  - `tests/Feature/Ui/InertiaPagesRenderTest.php`

---

### Task 1: Skema Database & Model Inti Tahap 2

**Files:**
- Create: `database/migrations/2026_12_02_100001_add_role_and_is_active_to_users_table.php`
- Create: `database/migrations/2026_12_02_100002_create_whatsapp_account_user_table.php`
- Create: `database/migrations/2026_12_02_100003_create_media_assets_table.php`
- Create: `database/migrations/2026_12_02_100004_create_contacts_table.php`
- Create: `database/migrations/2026_12_02_100005_create_conversations_table.php`
- Create: `database/migrations/2026_12_02_100006_create_messages_table.php`
- Modify: `app/Models/User.php`, `app/Models/WhatsappAccount.php`, `database/factories/UserFactory.php`
- Create: `app/Models/MediaAsset.php`, `app/Models/Contact.php`, `app/Models/Conversation.php`, `app/Models/Message.php`
- Test: `tests/Feature/Domains/Inbox/Phase2SchemaAndModelsTest.php`

**Interfaces:**
- Consumes: `WhatsappAccount`, `User` (Tahap 0–1)
- Produces:
  - `User::ROLE_OWNER` (`'owner'`), `User::ROLE_ADMIN` (`'admin'`), `User::isOwner(): bool`, `User::isAdmin(): bool`, `User::canAccessWhatsappAccount(WhatsappAccount $account): bool`, `User::assignedWhatsappAccounts(): BelongsToMany`
  - `Contact` (`UNIQUE (whatsapp_account_id, external_chat_id)`, `UNIQUE (whatsapp_account_id, phone_e164)` allowing multiple NULLs)
  - `Conversation` (`MODE_BOT = 'bot'`, `MODE_ADMIN = 'admin'`, `UNIQUE (whatsapp_account_id, contact_id)`)
  - `Message` (`DIRECTION_INBOUND`, `DIRECTION_OUTBOUND`, `SENDER_CUSTOMER|BOT|ADMIN|CAMPAIGN|SYSTEM_EXTERNAL`, `STATUS_PENDING|SUBMITTED|SERVER_ACK|DELIVERED|READ|FAILED|NEEDS_REVIEW|CANCELLED`, `UNIQUE (whatsapp_account_id, provider_message_id)` allowing multiple NULLs)
  - `MediaAsset` (`disk`, `storage_path`, `original_filename`, `mime_type`, `size_bytes`, `sha256_hash`, `uploaded_by_user_id`, `expires_at`)

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Inbox/Phase2SchemaAndModelsTest.php`**

Test assertions to write:
1. `test_owner_can_access_all_accounts_while_admin_is_restricted_to_assigned_pivot`: creates `owner`, `admin`, `accountA`, `accountB`; assigns `admin` only to `accountA`; asserts `owner->canAccessWhatsappAccount` is `true` for both, while `admin->canAccessWhatsappAccount` is `true` for `accountA` and `false` for `accountB`.
2. `test_contacts_allows_multiple_null_phone_e164_but_rejects_duplicate_phone_or_chat_id_per_account`: creates 2 `@lid` contacts with `phone_e164 = null` on same account (succeeds); then inserting duplicate `phone_e164` on same account throws `QueryException`; inserting same `phone_e164` on a *different* account succeeds.
3. `test_messages_allows_multiple_pending_null_provider_ids_but_rejects_duplicate_provider_id_per_account`: creates 2 `pending` messages with `provider_message_id = null` (succeeds); inserting duplicate non-null `provider_message_id` on same account throws `QueryException`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Domains/Inbox/Phase2SchemaAndModelsTest.php`
Expected: FAIL (missing columns/tables/models).

- [ ] **Step 3: Create the 6 migrations, 4 new models, update `User`, `WhatsappAccount`, and `UserFactory` (states `owner()`, `admin()`, `inactive()`)**

- Use `$table->jsonb('tags')->default('[]')` on `contacts` and `timestampTz`/`timestampsTz` consistently.
- `conversations.current_menu_node_id`: nullable `unsignedBigInteger` **without** FK cascade (per Spec §4.2).
- `messages.provider_message_id`: nullable string with composite unique `['whatsapp_account_id', 'provider_message_id']` (SQL standard allows multiple NULLs on both PostgreSQL 16 and SQLite).

- [ ] **Step 4: Run test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS (all existing 35 tests + 3 new schema tests).

- [ ] **Step 5: Commit**

```bash
git add database/ app/Models/ tests/Feature/Domains/Inbox/Phase2SchemaAndModelsTest.php
git commit -m "feat(schema): add RBAC, media_assets, contacts, conversations, and messages tables"
```

---

### Task 2: Autentikasi, Middleware User Aktif, Base Inertia Root View, RBAC Policies & Manajemen Pengguna

**Files:**
- Create: `app/Http/Middleware/EnsureUserIsActiveMiddleware.php`
- Create: `app/Http/Middleware/HandleInertiaRequests.php`
- Create: `resources/views/app.blade.php`
- Create: `app/Policies/WhatsappAccountPolicy.php`
- Create: `app/Policies/ConversationPolicy.php`
- Create: `app/Policies/MediaAssetPolicy.php`
- Create: `app/Policies/UserPolicy.php`
- Create: `app/Http/Controllers/AuthController.php`
- Create: `app/Http/Controllers/UserManagementController.php`
- Modify: `bootstrap/app.php` (register middleware alias `active` & append `HandleInertiaRequests` to `web`), `routes/web.php`
- Test: `tests/Feature/Auth/AuthAndRbacPolicyTest.php`

**Interfaces:**
- Consumes: `User`, `WhatsappAccount`, `Conversation`, `MediaAsset`, `AuditLog` (Task 1)
- Produces:
  - Routes: `GET /login`, `POST /login`, `POST /logout`, `GET /users`, `POST /users`, `PATCH /users/{user}` (owner-only), `PUT /users/{user}/accounts` (sync pivot `whatsapp_account_user`, owner-only)
  - Middleware: `EnsureUserIsActiveMiddleware` (logs out & rejects `is_active === false` users with `403` / redirect `/login`)
  - Policies: `WhatsappAccountPolicy`, `ConversationPolicy`, `MediaAssetPolicy`, `UserPolicy`

- [ ] **Step 1: Write the failing test `tests/Feature/Auth/AuthAndRbacPolicyTest.php`**

Test assertions to write:
1. `test_active_user_can_login_and_inactive_user_is_rejected` (**pins Review Focus #5 part 1**): active user logs in via `POST /login` -> redirects to `/inbox`; inactive user (`is_active = false`) fails login with validation error and remains guest; already-logged-in user turned `is_active = false` is rejected on next authenticated request.
2. `test_owner_can_create_admin_and_assign_whatsapp_accounts_with_audit_log`: owner creates admin user via `POST /users` and assigns `[accountA->id]` via `PUT /users/{admin}/accounts`; asserts pivot row exists and `audit_logs` records `user.created` and `user.accounts_assigned`.
3. `test_admin_receives_403_on_user_management_and_unassigned_account_policies`: admin hits `GET /users`, `POST /users`, `PUT /users/{id}/accounts` -> all `403`; asserts `Gate::forUser($admin)->allows('accessInbox', $accountA) === true` and `allows('accessInbox', $accountB) === false`, and `allows('viewQr', $accountA) === false`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Auth/AuthAndRbacPolicyTest.php`
Expected: FAIL (routes/controllers/policies not found).

- [ ] **Step 3: Implement `EnsureUserIsActiveMiddleware`, the 4 Policies, `AuthController`, `UserManagementController`, and routes**

- `MediaAssetPolicy::view(User $user, MediaAsset $mediaAsset)`: returns `true` for `$user->isOwner()`; for admin, checks whether any `Message` referencing `$mediaAsset->id` belongs to a `whatsapp_account_id` in `$user->assignedWhatsappAccounts()`.
- `AuthController::login`: checks `Auth::attempt(['email' => ..., 'password' => ..., 'is_active' => true])` and regenerates session token.

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Http/Middleware/EnsureUserIsActiveMiddleware.php app/Policies/ app/Http/Controllers/AuthController.php app/Http/Controllers/UserManagementController.php bootstrap/app.php routes/web.php tests/Feature/Auth/AuthAndRbacPolicyTest.php
git commit -m "feat(auth): add session auth, active-user guard, RBAC policies, and owner user management"
```

---

### Task 3: Layanan Media Privat, Proteksi SSRF & Endpoint Terotorisasi (`GET /media/{mediaAsset}`)

**Files:**
- Create: `app/Domains/Media/Services/PrivateMediaService.php`
- Create: `app/Domains/Media/Http/Controllers/MediaController.php`
- Modify: `routes/web.php` (`GET /media/{mediaAsset}`)
- Test: `tests/Feature/Domains/Media/PrivateMediaAccessAndSsrfTest.php`

**Interfaces:**
- Consumes: `Storage::disk('private_media')`, `MediaAsset`, `MediaAssetPolicy` (Task 1–2), `config('waha.base_url')`, `config('waha.api_key')`
- Produces:
  - `PrivateMediaService::storeUploadedImage(UploadedFile $file, User $uploader): MediaAsset` (validates real MIME `image/jpeg|png|webp`, max `5242880` bytes, randomized UUID path, sha256, `expires_at = now()->addDays(90)`)
  - `PrivateMediaService::downloadWahaInboundMedia(string $wahaMediaUrl, ?string $hintMimeType = null): array` (`['asset' => ?MediaAsset, 'placeholder' => ?string]`, strict origin match against `config('waha.base_url')`, max `5242880` bytes, MIME whitelist `image/jpeg|png|webp|application/pdf`)
  - `PrivateMediaService::readAsBase64(MediaAsset $asset): string`
  - Route: `GET /media/{mediaAsset}` (`auth`, `active`, `can:view,mediaAsset`, headers `Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff`)

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Media/PrivateMediaAccessAndSsrfTest.php`**

Test assertions to write:
1. `test_store_uploaded_image_saves_valid_image_on_private_disk_and_rejects_oversized_or_non_image`: valid PNG stored on `private_media` disk with UUID path & sha256; `.php`/text file disguised as `.jpg` throws `ValidationException`; file > 5 MB throws `ValidationException`.
2. `test_admin_can_view_media_from_assigned_account_but_gets_403_for_unassigned_account` (**pins Review Focus #1**): attaches `MediaAsset` to a `Message` on `accountB`; `owner` gets `200` with `X-Content-Type-Options: nosniff`; `admin` assigned only to `accountA` gets `403`; `admin` assigned to `accountB` gets `200`.
3. `test_download_waha_inbound_media_blocks_ssrf_foreign_hosts_without_sending_http_request` (**pins Review Focus #2**): calls `downloadWahaInboundMedia('http://169.254.169.254/latest/meta-data', 'image/jpeg')` and `('http://postgres:5432/secret', 'image/png')`; asserts `Http::assertNothingSent()`, `asset === null`, and `placeholder !== null`.
4. `test_download_waha_inbound_media_downloads_allowed_image_and_placeholders_video`: fakes `http://waha.internal:3000/api/files/pic.png` (valid PNG bytes) -> stores `MediaAsset`; fakes `http://waha.internal:3000/api/files/clip.mp4` (`video/mp4`) -> returns `asset === null` and `placeholder === '[Media: video/mp4 tidak diunduh]'`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Domains/Media/PrivateMediaAccessAndSsrfTest.php`
Expected: FAIL (classes/route not found).

- [ ] **Step 3: Implement `PrivateMediaService`, `MediaController`, and route `GET /media/{mediaAsset}`**

- Validate real MIME type via `finfo` (`FILEINFO_MIME_TYPE`) on file bytes, NOT trusting client extension alone.
- Origin check in `downloadWahaInboundMedia`: parse both `$wahaMediaUrl` and `config('waha.base_url')` with `parse_url()`; require identical `scheme`, `host`, and effective `port` (`80`/`443` defaults), and reject credentials in URL (`user`/`pass`).

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Media/ routes/web.php tests/Feature/Domains/Media/PrivateMediaAccessAndSsrfTest.php
git commit -m "feat(media): add private media storage, SSRF-safe WAHA downloader, and authorized streaming"
```

---

### Task 4: Manajemen Akun WhatsApp, QR, Guard `identity_mismatch` & Kunci Verifikasi Manual

**Files:**
- Create: `app/Domains/Waha/Services/WhatsappAccountSessionService.php`
- Create: `app/Domains/Waha/Http/Controllers/WhatsappAccountController.php`
- Modify: `routes/web.php` (owner-only routes under `/accounts`)
- Test: `tests/Feature/Domains/Waha/WhatsappAccountSessionFlowTest.php`

**Interfaces:**
- Consumes: `WahaGatewayInterface` (Tahap 1), `WhatsappAccount`, `AuditLog`, `WhatsappAccountPolicy` (Task 1–2)
- Produces:
  - `WhatsappAccountSessionService`:
    - `createAccount(User $actor, string $label, string $sessionName, ?string $expectedPhoneE164 = null): WhatsappAccount`
    - `fetchQrCode(User $actor, WhatsappAccount $account): WahaQrCode`
    - `syncSessionStatus(WhatsappAccount $account): WhatsappAccount`
    - `confirmAndActivate(User $actor, WhatsappAccount $account): WhatsappAccount`
    - `logoutAndDisconnect(User $actor, WhatsappAccount $account): WhatsappAccount`
  - Routes (owner-only): `GET /accounts`, `POST /accounts`, `GET /accounts/{account}/qr`, `POST /accounts/{account}/sync`, `POST /accounts/{account}/verify`, `POST /accounts/{account}/logout`, `PUT /accounts/{account}/admins`

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Waha/WhatsappAccountSessionFlowTest.php`**

Test assertions to write:
1. `test_owner_creates_account_fetches_qr_and_confirms_identity_with_audit_logs`: owner creates account (`requires_manual_verification === true`), fetches QR (audit log `session.qr_viewed` contains NO QR base64 bytes!), syncs `WORKING` (`+628110001`), verifies `requires_manual_verification` is STILL `true` after sync (**pins Review Focus #3**), then calls `POST /accounts/{id}/verify` -> `expected_phone_e164 === '+628110001'` and `requires_manual_verification === false`.
2. `test_sync_detects_identity_mismatch_stops_waha_session_and_locks_account`: account has `expected_phone_e164 = '+628110001'`, WAHA `getSession()` reports `WORKING` with `+6289999999`; `syncSessionStatus()` sets `connection_status = 'identity_mismatch'`, `requires_manual_verification = true`, calls `stopSession()` on WAHA, and writes `audit_logs` (`session.identity_mismatch`).
3. `test_admin_receives_403_for_account_creation_qr_and_verification`: admin hits `POST /accounts`, `GET /accounts/{id}/qr`, `POST /accounts/{id}/verify`, `POST /accounts/{id}/logout` -> all `403`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Domains/Waha/WhatsappAccountSessionFlowTest.php`
Expected: FAIL (classes/routes not found).

- [ ] **Step 3: Implement `WhatsappAccountSessionService`, `WhatsappAccountController`, and owner routes**

- Validate `waha_session_name` slug regex `/^[a-z0-9_-]{3,64}$/` and optional `expected_phone_e164` regex `/^\+[1-9]\d{7,14}$/`.
- In `confirmAndActivate`: abort `422` if `connection_status !== 'working'` or `connected_phone_e164 === null` or (`expected_phone_e164 !== null && expected_phone_e164 !== connected_phone_e164`).

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Waha/Services/WhatsappAccountSessionService.php app/Domains/Waha/Http/Controllers/WhatsappAccountController.php routes/web.php tests/Feature/Domains/Waha/WhatsappAccountSessionFlowTest.php
git commit -m "feat(waha): add WhatsApp account session manager, QR audit, and identity mismatch guard"
```

---

### Task 5: Persistensi Webhook Masuk, Resolusi `@lid` & Pembaruan ACK di `ProcessWahaEventJob`

**Files:**
- Create: `app/Domains/Inbox/Services/ContactResolverService.php`
- Create: `app/Domains/Inbox/Services/InboundEventHandler.php`
- Modify: `app/Domains/Waha/Jobs/ProcessWahaEventJob.php`
- Test: `tests/Feature/Domains/Inbox/InboundWebhookPersistenceTest.php`

**Interfaces:**
- Consumes: `NormalizedWahaEvent`, `WahaGatewayInterface`, `WhatsappAccountSessionService` (Task 4), `PrivateMediaService` (Task 3), `Contact`, `Conversation`, `Message`, `WebhookEvent`
- Produces:
  - `ContactResolverService::resolveForEvent(WhatsappAccount $account, NormalizedWahaEvent $event): Contact`
  - `InboundEventHandler::handle(int $webhookEventId, NormalizedWahaEvent $event): string` (returns `'processed' | 'deferred_ack' | 'ignored'`)

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Inbox/InboundWebhookPersistenceTest.php`**

Test assertions to write:
1. `test_inbound_customer_message_creates_contact_conversation_message_and_increments_unread`: dispatches/runs `ProcessWahaEventJob` for inbound text message; asserts `Contact`, `Conversation` (`mode = 'bot'`, `unread_count = 1`, `last_message_preview` populated), `Message` (`direction = 'inbound'`, `sender_type = 'customer'`), and `WebhookEvent` (`processing_status = 'processed'`).
2. `test_lid_inbound_message_links_to_existing_contact_by_resolved_phone_e164`: pre-creates `Contact` with `phone_e164 = '+6281234567890'` (`external_chat_id = '6281234567890@c.us'`); fakes `resolveLid('rajahemat_cs_1', '104928@lid')` returning `+6281234567890`; inbound event from `104928@lid` updates `external_lid = '104928@lid'` on the **same** `Contact` (`Contact::count() === 1`); when `resolveLid` returns `null`, creates contact with `identity_needs_review = true`.
3. `test_from_me_external_message_saves_as_system_external_without_duplicating_known_outbound_id`: unknown `fromMe=true` message creates `sender_type = 'system_external'`; known `provider_message_id` already belonging to `sender_type = 'admin'` does NOT overwrite `sender_type` or duplicate row.
4. `test_message_ack_upgrades_delivery_status_monotonically_and_defers_early_unmatched_ack`: `ack = 2` -> `delivered`, `ack = 3` -> `read`, subsequent stale `ack = 2` does NOT downgrade `read` back to `delivered`; unmatched `provider_message_id` marks `WebhookEvent` as `deferred_ack`.
5. `test_session_status_working_webhook_triggers_identity_check_without_clearing_manual_verification`: account has `requires_manual_verification = true`; `session.status = WORKING` webhook syncs status, catches mismatch if wrong phone, and keeps `requires_manual_verification === true` (**pins Review Focus #3 via webhook path**).

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Domains/Inbox/InboundWebhookPersistenceTest.php`
Expected: FAIL (handler not implemented; skeleton job only marks `processed`).

- [ ] **Step 3: Implement `ContactResolverService`, `InboundEventHandler`, and wire `ProcessWahaEventJob`**

- Acquire `Cache::lock("lock:conv:{$account->id}:{$contact->id}", 30)->block(10, ...)` around conversation/message writes.
- Download inbound media via `PrivateMediaService::downloadWahaInboundMedia()` when `$event->hasMedia && ! $event->fromMe && $event->mediaUrl !== null`.
- On `deferred_ack`: inside `ProcessWahaEventJob::handle()`, if `$this->attempts() < 3`, call `$this->release(3)` after marking `webhook_events.processing_status = 'deferred_ack'`.

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Inbox/Services/ContactResolverService.php app/Domains/Inbox/Services/InboundEventHandler.php app/Domains/Waha/Jobs/ProcessWahaEventJob.php tests/Feature/Domains/Inbox/InboundWebhookPersistenceTest.php
git commit -m "feat(inbox): persist inbound WAHA events with @lid resolution, media download, and ACK sync"
```

---

### Task 6: Layanan Inbox Admin, Takeover/Release & Balasan Teks + Gambar/Foto (`SendAdminReplyJob`)

**Files:**
- Create: `app/Domains/Inbox/Services/InboxService.php`
- Create: `app/Domains/Inbox/Jobs/SendAdminReplyJob.php`
- Create: `app/Domains/Inbox/Http/Controllers/InboxController.php`
- Modify: `routes/web.php` (`/inbox` endpoints)
- Test: `tests/Feature/Domains/Inbox/AdminInboxReplyAndTakeoverTest.php`

**Interfaces:**
- Consumes: `Conversation`, `Message`, `WhatsappAccount`, `ConversationPolicy`, `PrivateMediaService` (Task 3), `WahaGatewayInterface` (Tahap 1)
- Produces:
  - `InboxService`:
    - `takeover(User $actor, Conversation $conversation): Conversation`
    - `releaseToBot(User $actor, Conversation $conversation): Conversation`
    - `queueAdminReply(User $actor, Conversation $conversation, ?string $body, ?UploadedFile $image = null): Message`
  - `SendAdminReplyJob(int $messageId)` (`public int $tries = 1;` on queue `'admin'`)
  - Routes (`auth`, `active`): `GET /inbox`, `GET /inbox/{conversation}`, `POST /inbox/{conversation}/takeover`, `POST /inbox/{conversation}/release`, `POST /inbox/{conversation}/messages`

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Inbox/AdminInboxReplyAndTakeoverTest.php`**

Test assertions to write:
1. `test_admin_can_takeover_and_release_conversation_resetting_menu_state_with_audit_logs`: takeover sets `mode = 'admin'`, `assigned_admin_id = $admin->id`, bumps `mode_version`, logs `conversation.taken_over`; release sets `mode = 'bot'`, `current_menu_node_id = null`, `consecutive_fallback_count = 0`, bumps `mode_version`, logs `conversation.released_to_bot`.
2. `test_admin_can_send_text_and_image_reply_from_conversation_account_via_admin_queue`:
   - Text reply dispatches `SendAdminReplyJob` on `'admin'` and calls `WahaGatewayInterface::sendText` with `$conversation->whatsappAccount->waha_session_name`.
   - Image + caption reply stores `MediaAsset` on `private_media`, dispatches `SendAdminReplyJob` on `'admin'`, calls `WahaGatewayInterface::sendImage` with base64 image + caption, and updates message to `delivery_status = 'submitted'`.
3. `test_admin_reply_is_blocked_for_unassigned_account_403_and_unverified_or_disconnected_account_422` (**pins Review Focus #5 part 2**): unassigned admin gets `403`; assigned admin replying on `requires_manual_verification = true` or `connection_status = 'disconnected'` gets `422` and zero jobs dispatched.
4. `test_send_admin_reply_job_reconciles_early_from_me_webhook_without_unique_violation` (**pins Review Focus #4 / R-11**): pre-inserts a `system_external` `Message` with `provider_message_id = 'early_msg_99'` before `SendAdminReplyJob` runs and gets `'early_msg_99'` back from WAHA; asserts job succeeds, only ONE row exists for `'early_msg_99'`, and its `sender_type === 'admin'` with `sender_user_id === $admin->id`.
5. `test_send_admin_reply_job_marks_needs_review_on_timeout_and_failed_on_4xx`: `WahaAmbiguousTimeoutException` -> `delivery_status = 'needs_review'` (and job `$tries === 1`); `WahaClientException` -> `delivery_status = 'failed'`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Domains/Inbox/AdminInboxReplyAndTakeoverTest.php`
Expected: FAIL (classes/routes not found).

- [ ] **Step 3: Implement `InboxService`, `SendAdminReplyJob`, `InboxController`, and `/inbox` routes**

- In `InboxService::queueAdminReply`: automatically switch `mode` to `'admin'` & `assigned_admin_id = $actor->id` if still `'bot'` (with audit log), store image via `PrivateMediaService::storeUploadedImage()` if provided, insert `pending` message, update `last_message_at` & `last_message_preview`, dispatch `SendAdminReplyJob::dispatch($message->id)->onQueue('admin')`.
- In `SendAdminReplyJob::handle`: hold `Cache::lock("lock:conv:{$account->id}:{$conversation->contact_id}", 30)`, send text or image, then inside `DB::transaction`: check if a `system_external` row already claimed `$result->providerMessageId` on that account; if so, inherit any higher `ack_level`/`delivery_status`, delete the duplicate `system_external` row, and update the authoritative `admin` message row with `provider_message_id` and `submitted` (or inherited status).

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Inbox/Services/InboxService.php app/Domains/Inbox/Jobs/SendAdminReplyJob.php app/Domains/Inbox/Http/Controllers/InboxController.php routes/web.php tests/Feature/Domains/Inbox/AdminInboxReplyAndTakeoverTest.php
git commit -m "feat(inbox): add admin takeover, bot release, and text/image outbound reply worker"
```

---

### Task 7: Antarmuka Dashboard React + Inertia.js (Login, Manajemen Nomor/QR, Users & Inbox 3 Kolom + Kirim Gambar + Smart Polling)

**Files:**
- Create: `tsconfig.json`
- Modify: `vite.config.js` (input `resources/js/app.tsx`), `resources/css/app.css`, `routes/web.php` (root `/` redirect), `database/seeders/DatabaseSeeder.php`, `tests/Feature/ExampleTest.php` (selaraskan dengan redirect `/` -> `/login`)
- Create: `resources/js/app.tsx`, `resources/js/types/index.ts`, `resources/js/hooks/useInboxPolling.ts`
- Create: `resources/js/layouts/AppLayout.tsx`
- Create: `resources/js/pages/Auth/Login.tsx`
- Create: `resources/js/pages/Accounts/Index.tsx`
- Create: `resources/js/pages/Users/Index.tsx`
- Create: `resources/js/pages/Inbox/Index.tsx`
- Test: `tests/Feature/Ui/InertiaPagesRenderTest.php`

**Interfaces:**
- Consumes: Inertia routes & JSON/redirect endpoints from Tasks 2, 4, 6 (`AuthController`, `UserManagementController`, `WhatsappAccountController`, `InboxController`, `MediaController`)
- Produces:
  - Shared Inertia props (`auth.user`: `{ id, name, email, role }`, `flash`: `{ success, error }`)
  - `useInboxPolling(intervalMs = 4000, onlyProps: string[])`: reloads partial Inertia props every 4 seconds ONLY while `document.visibilityState === 'visible'` and pauses automatically when tab is hidden or user is typing/uploading
  - Complete operational UI pages:
    - `Auth/Login` (Indonesian operational copy)
    - `Accounts/Index` (owner-only: daftar nomor, badge status sesi & `Perlu Verifikasi`, modal QR, tombol Sinkronkan / Konfirmasi & Aktifkan / Putuskan, penugasan admin)
    - `Users/Index` (owner-only: daftar user `owner`/`admin`, tambah user, toggle aktif/nonaktif, centang penugasan nomor)
    - `Inbox/Index` (3 kolom: daftar percakapan + filter nomor & mode Bot/Admin + pencarian | ruang chat dengan badge pengirim Bot/Admin/HP, pratinjau gambar `/media/{id}`, centang ACK, composer **teks + pemilih file gambar/foto dengan preview & tombol hapus lampiran sebelum kirim** | panel info kontak + tombol **Ambil Alih / Kembalikan ke Bot**)

- [ ] **Step 1: Write the failing test `tests/Feature/Ui/InertiaPagesRenderTest.php`**

Test assertions to write:
1. `test_guest_is_redirected_to_login_and_login_page_renders_inertia_component`: `GET /inbox` redirects to `/login`; `GET /login` returns `200` Inertia component `Auth/Login`.
2. `test_owner_renders_accounts_users_and_inbox_inertia_pages_with_expected_props`: authenticated `owner` gets `200` on `/accounts` (`Accounts/Index`), `/users` (`Users/Index`), and `/inbox` (`Inbox/Index` with `accounts`, `conversations`, `filters`).
3. `test_admin_renders_inbox_only_with_assigned_accounts_and_is_blocked_from_accounts_and_users`: authenticated `admin` assigned to `accountA` gets `200` on `/inbox` where `accounts` prop contains ONLY `accountA` (never `accountB`), and gets `403` on `/accounts` and `/users`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php artisan test tests/Feature/Ui/InertiaPagesRenderTest.php`
Expected: FAIL (`HandleInertiaRequests` / `app.blade.php` / Inertia pages not wired yet).

- [ ] **Step 3: Implement Inertia setup (`HandleInertiaRequests`, `app.blade.php`, `tsconfig.json`, `app.tsx`) and the 4 React TypeScript pages**

- Update `routes/web.php` root `/` to redirect authenticated users to `/inbox` (guests to `/login`).
- Keep UI crisp, accessible, high-contrast operational design (Tailwind CSS v4, clear number-color badges so admins never confuse which WhatsApp number a chat belongs to, Indonesian UI labels matching Spec §6).
- In `Inbox/Index.tsx`: validate client-side file type (`image/jpeg,image/png,image/webp`) and `<= 5 MB` before submitting multipart Inertia `router.post('/inbox/{id}/messages', formData, { forceFormData: true })`, showing thumbnail preview + caption input.

- [ ] **Step 4: Run TypeScript check, Vite production build, and full PHPUnit suite**

Run: `npx.cmd tsc --noEmit && npm.cmd run build && php artisan test --do-not-cache-result`
Expected: TypeScript 0 errors, Vite build exit 0, and ALL PHPUnit tests pass with 0 failures.

- [ ] **Step 5: Commit**

```bash
git add tsconfig.json vite.config.js resources/ routes/web.php database/seeders/DatabaseSeeder.php tests/Feature/ExampleTest.php tests/Feature/Ui/InertiaPagesRenderTest.php
git commit -m "feat(ui): add Inertia React dashboard for Auth, Accounts/QR, Users, and 3-column Shared Inbox"
```
