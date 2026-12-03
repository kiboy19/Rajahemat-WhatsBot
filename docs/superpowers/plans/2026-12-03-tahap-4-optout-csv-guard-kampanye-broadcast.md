# Tahap 4 — Opt-In/Opt-Out `STOP`, CSV Guard & Mesin Kampanye Broadcast Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun sistem manajemen kontak & ledger persetujuan (`contact_consents`, `consent_histories`), impor CSV aman opt-out, penanganan nyata perintah `STOP` (termasuk dari `@lid`), serta mesin kampanye broadcast self-chaining (`$tries = 1`, `FOR UPDATE SKIP LOCKED`, pacing 4–12 detik, Scheduler sweeper/re-kicker, rekonsiliasi `needs_review`, dan UI Owner).

**Architecture:** Domain baru `App\Domains\Contacts` mengelola ledger consent permanen, resolusi/merge `@lid`, dan impor CSV yang tidak pernah membalikkan `opted_out`. Domain `App\Domains\Campaigns` menerapkan state machine 9-status `campaigns` dan 8-status `campaign_recipients` melalui self-chaining single-recipient job pada queue `broadcast` terisolasi, dijaga Redis session lock + pre-send guard + Scheduler 1-menitan (`campaigns:tick`) + rekonsiliasi WAHA untuk kegagalan timeout ambigu.

**Tech Stack:** Laravel 13 (PHP 8.5), Inertia.js v3 + React 19 + TypeScript + Tailwind v4, PostgreSQL 16 (`jsonb`, `FOR UPDATE SKIP LOCKED`, SQLite fallback untuk test lokal), Redis 7 (`Cache::lock`, queue `broadcast`), WAHA Core via `WahaGatewayInterface`.

**Spec:** [2026-12-02-rajahemat-waha-bot-final-design.md](file:///e:/Project/WhatsBOT/docs/superpowers/specs/2026-12-02-rajahemat-waha-bot-final-design.md) (Bagian 4.2, 5.2, 5.3 Tahap 2, 5.5, 6 modul 6–7, 7.1, 8.1 R-02/R-03/R-04/R-05/R-07/R-11).

## Global Constraints

- Seluruh timestamp DB disimpan dalam UTC (`timestamptz`); tampilan & input jadwal UI memakai WIB (`Asia/Jakarta`).
- Seluruh endpoint Kontak, Persetujuan, dan Kampanye **khusus Pemilik (`owner`)** — Admin menerima `403 Forbidden` (server-side Policy/Gate + `scopeBindings()`).
- Impor CSV **dilarang keras** mengubah kontak berstatus `opted_out` menjadi `opted_in`; re-opt-in hanya manual per kontak oleh Owner dengan catatan audit wajib di `consent_histories`.
- Job pengiriman kampanye (`ProcessCampaignNextRecipientJob`) berjalan pada queue `broadcast` dengan **`$tries = 1`** (nol auto-retry pada timeout/crash); maksimal **1 kampanye `running` per nomor** (antrean FIFO pada `queued`).
- Pengiriman pesan kampanye tercatat di `messages` (`sender_type = 'campaign'`) **tanpa menaikkan** `conversations.last_message_at`, `last_message_preview`, atau `unread_count` agar inbox admin tidak tenggelam.
- Upload gambar kampanye divalidasi via `PrivateMediaService::storeUploadedImage()` (MIME aktual `image/jpeg|png|webp`, maks `5 MB`, disk `private_media`).
- Dilarang mencatat isi chat pelanggan, isi pesan promo sensitif, QR base64, atau kredensial WAHA ke log maupun `audit_logs`.
- Pada Windows PowerShell lokal, jalankan `npm.cmd`/`npx.cmd` dan gunakan `php vendor/bin/phpunit <path>` untuk test terarah serta selalu pasang `NotificationTimeoutSeconds`.

## Review Focus

1. **Impor CSV dengan UTF-8 BOM, variasi format nomor Indonesia (`0812...`, `62812...`, `+62 812-3456`), baris duplikat dalam file, dan kontak yang sudah `opted_out`:** Harus menormalisasi ke `+62812...`, menghindari duplikasi, melewati baris invalid dengan ringkasan jelas, dan **tidak pernah** mengubah `opted_out` menjadi `opted_in` (diuji pada Task 2).
2. **Perintah `STOP` masuk dari chat `@lid` saat kampanye sudah `scheduled`/`queued`/`running` untuk `phone_e164` kontak tersebut (R-05):** Harus menautkan `@lid` ke kontak yang sama, mengubah consent menjadi `opted_out`, membatalkan penerima `pending`/`paused` menjadi `skipped_or_cancelled`, dan menggagalkan kiriman di pre-send guard bila terjadi balapan (diuji pada Task 2 & Task 4).
3. **Konfirmasi atau lanjutkan kampanye saat `expires_at <= now`, `expires_at <= scheduled_at`, atau 0 penerima `opted_in` cocok:** Harus ditolak dengan error validasi bahasa Indonesia yang jelas tanpa membuat kampanye kosong atau macet (diuji pada Task 3).
4. **Pengiriman pesan kampanye ke kontak yang sudah memiliki percakapan Inbox aktif:** Harus mencatat baris `messages` (`sender_type = 'campaign'`) serta menggabungkan early `fromMe` echo (R-11), namun **tidak boleh** mengubah `conversations.last_message_at`, `last_message_preview`, maupun `unread_count` (diuji pada Task 4).
5. **Rekonsiliasi `needs_review` saat WAHA `getRecentChatMessages` gagal/kosong/di luar jendela waktu, atau saat Owner resolusi manual tanpa catatan audit, atau saat Owner menekan "Ulangi Penerima Gagal":** Harus degradasi aman tanpa 500, menolak catatan kosong (`422`), dan bulk `retry-failed` tidak boleh menyentuh penerima `needs_review` (diuji pada Task 3 & Task 6).

---

## File Map

### Migrations & Models (Task 1)
- Create: `database/migrations/2026_12_03_300001_create_contact_consents_table.php`
- Create: `database/migrations/2026_12_03_300002_create_consent_histories_table.php`
- Create: `database/migrations/2026_12_03_300003_create_campaigns_table.php`
- Create: `database/migrations/2026_12_03_300004_create_campaign_recipients_table.php`
- Create: `app/Models/ContactConsent.php`
- Create: `app/Models/ConsentHistory.php`
- Create: `app/Models/Campaign.php`
- Create: `app/Models/CampaignRecipient.php`
- Modify: `app/Models/Contact.php`, `app/Models/WhatsappAccount.php`, `app/Models/Message.php`

### Contacts & Consent Domain (Task 2)
- Create: `app/Domains/Contacts/Services/ConsentService.php`
- Create: `app/Domains/Contacts/Services/ConsentOptOutCommandHandler.php`
- Create: `app/Domains/Contacts/Services/ContactCsvImportService.php`
- Create: `app/Domains/Contacts/Data/CsvImportResult.php`
- Modify: `app/Providers/AppServiceProvider.php` (bind `OptOutCommandHandlerInterface` → `ConsentOptOutCommandHandler`)
- Modify: `app/Domains/Inbox/Http/Controllers/InboxController.php` (expose `consent_status` di panel kontak)

### Campaigns Domain (Tasks 3–6)
- Create: `app/Domains/Campaigns/Services/CampaignLifecycleService.php`
- Create: `app/Domains/Campaigns/Jobs/ProcessCampaignNextRecipientJob.php`
- Create: `app/Domains/Campaigns/Services/CampaignOrchestratorService.php`
- Create: `app/Domains/Campaigns/Services/CampaignReconciliationService.php`
- Create: `app/Console/Commands/CampaignsTickCommand.php`
- Modify: `routes/console.php` (jadwalkan `campaigns:tick` setiap menit)
- Modify: `app/Domains/Inbox/Services/InboundEventHandler.php` (sinkronisasi `message.ack` ke `campaign_recipients` & late error ACK `completed` → `completed_with_errors`)

### HTTP Controllers, Policies & Routes (Task 7)
- Create: `app/Policies/CampaignPolicy.php`
- Create: `app/Policies/ContactPolicy.php`
- Create: `app/Domains/Contacts/Http/Controllers/ContactController.php`
- Create: `app/Domains/Campaigns/Http/Controllers/CampaignController.php`
- Modify: `routes/web.php`

### Frontend React / Inertia Pages (Task 8)
- Modify: `resources/js/layouts/AppLayout.tsx` (navigasi Owner: Kontak & Izin, Kampanye)
- Modify: `resources/js/pages/Inbox/Index.tsx` (badge status consent pada panel kontak)
- Create: `resources/js/pages/Contacts/Index.tsx`
- Create: `resources/js/pages/Campaigns/Index.tsx`
- Create: `resources/js/pages/Campaigns/Create.tsx`
- Create: `resources/js/pages/Campaigns/Show.tsx`

---

### Task 1: Skema Database & Model Tahap 4 (`contact_consents`, `consent_histories`, `campaigns`, `campaign_recipients`)

**Files:**
- Create: `database/migrations/2026_12_03_300001_create_contact_consents_table.php`
- Create: `database/migrations/2026_12_03_300002_create_consent_histories_table.php`
- Create: `database/migrations/2026_12_03_300003_create_campaigns_table.php`
- Create: `database/migrations/2026_12_03_300004_create_campaign_recipients_table.php`
- Create: `app/Models/ContactConsent.php`
- Create: `app/Models/ConsentHistory.php`
- Create: `app/Models/Campaign.php`
- Create: `app/Models/CampaignRecipient.php`
- Modify: `app/Models/Contact.php`
- Modify: `app/Models/WhatsappAccount.php`
- Modify: `app/Models/Message.php`
- Test: `tests/Feature/Domains/Campaigns/Phase4SchemaTest.php`

**Interfaces:**
- Consumes: `WhatsappAccount`, `Contact`, `User`, `MediaAsset`, `Message`
- Produces:
  - `ContactConsent`: constants `STATUS_OPTED_IN = 'opted_in'`, `STATUS_OPTED_OUT = 'opted_out'`, `STATUS_UNKNOWN = 'unknown'`; `SOURCE_MANUAL_DASHBOARD`, `SOURCE_CSV_IMPORT`, `SOURCE_INBOUND_OPT_OUT`, `SOURCE_CUSTOMER_REQUEST`; relations `contact()`, `whatsappAccount()`, `histories()`, `updatedBy()`
  - `ConsentHistory`: `$timestamps = false`, relations `contactConsent()`, `triggerMessage()`, `actor()`
  - `Campaign`: constants `STATUS_DRAFT`, `STATUS_SCHEDULED`, `STATUS_QUEUED`, `STATUS_RUNNING`, `STATUS_PAUSED`, `STATUS_COMPLETED`, `STATUS_COMPLETED_WITH_ERRORS`, `STATUS_CANCELLED`, `STATUS_EXPIRED`; `CONTENT_TEXT = 'text'`, `CONTENT_IMAGE = 'image'`; relations `whatsappAccount()`, `mediaAsset()`, `recipients()`, `createdBy()`, `confirmedBy()`
  - `CampaignRecipient`: constants `STATUS_PENDING`, `STATUS_PAUSED`, `STATUS_PROCESSING`, `STATUS_SUBMITTED`, `STATUS_CONFIRMED`, `STATUS_FAILED`, `STATUS_NEEDS_REVIEW`, `STATUS_SKIPPED_OR_CANCELLED`; relations `campaign()`, `contact()`
  - `Contact::consent(): HasOne`, `WhatsappAccount::campaigns(): HasMany`, `WhatsappAccount::contacts(): HasMany`, `Message::campaignRecipient(): BelongsTo`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/Campaigns/Phase4SchemaTest.php` testing:
1. Creation of `ContactConsent`, `ConsentHistory`, `Campaign`, `CampaignRecipient`, and traversal via `Contact::consent`, `ContactConsent::histories`, `Campaign::recipients`, `WhatsappAccount::campaigns`, `Message::campaignRecipient`.
2. `QueryException` on duplicate `ContactConsent` for same `(whatsapp_account_id, contact_id)`.
3. `QueryException` on duplicate `CampaignRecipient` for same `(campaign_id, contact_id)`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/Phase4SchemaTest.php`
Expected: FAIL with class/table not found.

- [ ] **Step 3: Create the 4 migrations, 4 models, and update existing model relations**

Follow Section 4.2 verbatim:
- Use `jsonb` on `pgsql` and `json` on other drivers (same pattern as Tahap 1–3 migrations) for `campaigns.audience_filter_snapshot`.
- `contact_consents`: unique `(whatsapp_account_id, contact_id)`, index `(whatsapp_account_id, status)`.
- `consent_histories`: `created_at` only (append-only, cascade delete only if parent consent deleted — never delete in app).
- `campaigns`: index `(whatsapp_account_id, status)`, index `(status, scheduled_at)`, index `(status, expires_at)`.
- `campaign_recipients`: unique `(campaign_id, contact_id)`, index `(campaign_id, status)`, index `(status, claimed_at)`, index `(provider_message_id)`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/Phase4SchemaTest.php`
Expected: PASS (3/3 tests).

- [ ] **Step 5: Commit**

```powershell
git add database/migrations/2026_12_03_3000* app/Models/ tests/Feature/Domains/Campaigns/Phase4SchemaTest.php
git commit -m "feat(campaigns,contacts): add consent ledger, campaign, and recipient schema and models"
```

---

### Task 2: `ConsentService`, Implementasi Nyata `STOP` Opt-Out (`ConsentOptOutCommandHandler`) & Impor CSV Aman Opt-Out

**Files:**
- Create: `app/Domains/Contacts/Data/CsvImportResult.php`
- Create: `app/Domains/Contacts/Services/ConsentService.php`
- Create: `app/Domains/Contacts/Services/ConsentOptOutCommandHandler.php`
- Create: `app/Domains/Contacts/Services/ContactCsvImportService.php`
- Modify: `app/Providers/AppServiceProvider.php`
- Modify: `app/Domains/Inbox/Http/Controllers/InboxController.php`
- Test: `tests/Feature/Domains/Contacts/ConsentAndCsvImportTest.php`

**Interfaces:**
- Consumes: `OptOutCommandHandlerInterface`, `Contact`, `ContactConsent`, `ConsentHistory`, `CampaignRecipient`, `AuditLog`, `InboundEventHandler`
- Produces:
  - `ConsentService::recordOptOut(WhatsappAccount $account, Contact $contact, ?Message $triggerMessage = null, ?User $actor = null, ?string $note = null): bool`
  - `ConsentService::setManualConsent(User $actor, WhatsappAccount $account, Contact $contact, string $newStatus, ?string $note = null, ?string $ipAddress = null): ContactConsent`
  - `ConsentService::mergeLidContact(User $actor, WhatsappAccount $account, Contact $lidContact, Contact $targetContact, ?string $ipAddress = null): Contact`
  - `ContactCsvImportService::importFromString(User $actor, WhatsappAccount $account, string $csvContent, bool $markOptedIn = true, ?string $ipAddress = null): CsvImportResult`
  - `CsvImportResult`: `int $created`, `int $updated`, `int $optedInApplied`, `int $skippedOptedOut`, `int $invalidRows`, `array $rowErrors`
  - `ContactCsvImportService::normalizeIndonesianPhone(string $raw): ?string`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/Contacts/ConsentAndCsvImportTest.php` asserting:
1. **R-05 end-to-end (`STOP` via `@lid`):** Existing `opted_in` contact (`+6281234567890`) has `pending` and `paused` `CampaignRecipient` rows. Inbound webhook `STOP!` arrives from `999888777@lid`, WAHA `resolveLid` returns `+6281234567890` → `@lid` linked to same contact, `contact_consents.status` becomes `opted_out`, `consent_histories` gains 1 record with `trigger_message_id`, both `pending`/`paused` recipients become `skipped_or_cancelled` (`opted_out`), and bot queues **1** confirmation reply. A second `STOP` from the same contact does NOT queue a duplicate confirmation or duplicate history row.
2. **CSV import opt-out guard & normalization (Review Focus #1):** CSV with UTF-8 BOM (`\xEF\xBB\xBF`), mixed formats (`0812-3456-7890`, `6281234567890`, `+62 813 1111 2222`, invalid `abc123`), duplicate rows in same file, and an already `opted_out` contact (`+6281234567890`):
   - Normalizes valid Indonesian numbers to E.164 (`+62...`) with `external_chat_id = 62...@c.us`.
   - Deduplicates in-file rows without error.
   - **Leaves the `opted_out` contact as `opted_out`** (`skippedOptedOut === 1`) and appends zero `opted_in` history for it.
   - Records `invalidRows === 1` with reason.
3. **Manual re-opt-in audit note guard:** `setManualConsent` from `opted_out` → `opted_in` with blank note throws `ValidationException`; with valid note succeeds, appends `ConsentHistory`, and writes `AuditLog`.
4. **Unresolved `@lid` merge (`mergeLidContact`):** Merges `lidContact` (`identity_needs_review = true`, `opted_out`) into `targetContact` (`phone_e164`, `opted_in`): transfers `external_lid`, conversations/messages if safe, preserves `opted_out` precedence on merged contact, clears `identity_needs_review`, deletes duplicate contact, logs `AuditLog`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Contacts/ConsentAndCsvImportTest.php`
Expected: FAIL with class not found.

- [ ] **Step 3: Implement `ConsentService`, `ConsentOptOutCommandHandler`, `ContactCsvImportService`, and bind in `AppServiceProvider` + expose `consent_status` in `InboxController`**

Key details:
- `ConsentService::recordOptOut()` runs in `DB::transaction`, uses `firstOrCreate` + `lockForUpdate()`, returns `false` if already `opted_out`, otherwise sets `status = opted_out`, `revoked_at = now('UTC')`, inserts `ConsentHistory`, bulk updates `CampaignRecipient` for `($account->id, $contact->id)` where `status IN (pending, paused)` → `skipped_or_cancelled`, `skip_or_fail_reason = 'opted_out'`, and returns `true`.
- `ConsentOptOutCommandHandler::handleOptOut()` calls `ConsentService::recordOptOut()` and returns `'Baik, nomor Anda telah berhenti menerima pesan promosi dari kami. Terima kasih.'` only when it returned `true` (returns `null` when already `opted_out`).
- `ContactCsvImportService::normalizeIndonesianPhone()` strips spaces/dashes/parens/dots; converts `08...` → `+628...`, `628...` → `+628...`, `+628...` → `+628...`; validates `^\+[1-9]\d{7,14}$`. Strips UTF-8 BOM before parsing header. Supports comma or semicolon delimiter.
- `InboxController::index()` eager-loads `contact.consent` and includes `'consent_status' => $c->contact?->consent?->status ?? 'unknown'` in `selectedConversation.contact`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Contacts/ConsentAndCsvImportTest.php`
Expected: PASS (4/4 tests). Also run `php vendor/bin/phpunit tests/Feature/Domains/Automation/AutoReplyEngineAndBotJobTest.php` to verify no regression on existing Stage 2 `STOP` tests.

- [ ] **Step 5: Commit**

```powershell
git add app/Domains/Contacts/ app/Providers/AppServiceProvider.php app/Domains/Inbox/Http/Controllers/InboxController.php tests/Feature/Domains/Contacts/ConsentAndCsvImportTest.php
git commit -m "feat(contacts): add consent ledger, real STOP opt-out handler, LID merge, and opt-out-safe CSV import"
```

---

### Task 3: `CampaignLifecycleService` — Draft, Snapshot Imutabel, Validasi Jadwal/`expires_at`, Jeda/Lanjut/Batal/Ulangi

**Files:**
- Create: `app/Domains/Campaigns/Services/CampaignLifecycleService.php`
- Test: `tests/Feature/Domains/Campaigns/CampaignLifecycleTest.php`

**Interfaces:**
- Consumes: `Campaign`, `CampaignRecipient`, `Contact`, `ContactConsent`, `MediaAsset`, `PrivateMediaService`, `AuditLog`
- Produces:
  - `CampaignLifecycleService::computeContentFingerprint(string $contentType, ?string $body, ?MediaAsset $mediaAsset): string`
  - `CampaignLifecycleService::resolveEligibleAudience(WhatsappAccount $account, array $filter): \Illuminate\Support\Collection`
  - `CampaignLifecycleService::createDraft(User $actor, WhatsappAccount $account, array $input, ?UploadedFile $image = null): Campaign`
  - `CampaignLifecycleService::confirm(User $actor, Campaign $campaign, ?CarbonImmutable $scheduledAtUtc, ?CarbonImmutable $expiresAtUtc = null, ?string $ipAddress = null): Campaign`
  - `CampaignLifecycleService::pause(User $actor, Campaign $campaign, string $reason = 'manual_pause', ?string $ipAddress = null): Campaign`
  - `CampaignLifecycleService::resume(User $actor, Campaign $campaign, ?string $ipAddress = null): Campaign`
  - `CampaignLifecycleService::cancel(User $actor, Campaign $campaign, ?string $ipAddress = null): Campaign`
  - `CampaignLifecycleService::retryFailed(User $actor, Campaign $campaign, ?CarbonImmutable $newExpiresAtUtc = null, ?string $ipAddress = null): Campaign`
  - `CampaignLifecycleService::recalculateStatus(Campaign $campaign): Campaign`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/Campaigns/CampaignLifecycleTest.php` asserting:
1. `createDraft()` stores text or image (`PrivateMediaService`) campaign with deterministic `content_fingerprint` (SHA-256).
2. `confirm()` creates deduplicated immutable `campaign_recipients` snapshot ONLY for `opted_in` contacts matching tag/ID filter (excludes `opted_out` and `unknown`), sets default `expires_at = (+24h)` when omitted, transitions `draft` → `scheduled` (future `scheduled_at`) or `queued` (send now), and logs `AuditLog`.
3. **Review Focus #3 guards:**
   - `confirm()` with 0 eligible `opted_in` recipients throws `ValidationException`.
   - `confirm()` with `expires_at <= now` or `expires_at <= scheduled_at` throws `ValidationException`.
   - `resume()` when `now >= expires_at` marks campaign `expired` + skips `paused` recipients and throws `ValidationException`.
4. `pause()` moves `running`/`queued` → `paused` and `pending` recipients → `paused`; `resume()` moves `paused` → `queued` and `paused` recipients → `pending`; `cancel()` moves `pending`/`paused` → `skipped_or_cancelled` (`campaign_cancelled`).
5. **Review Focus #5 partial guard:** `retryFailed()` from `completed_with_errors` resets ONLY `failed` recipients → `pending` and NEVER touches `needs_review`, `submitted`, or `confirmed` recipients.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignLifecycleTest.php`
Expected: FAIL with class not found.

- [ ] **Step 3: Implement `CampaignLifecycleService`**

Key details:
- `resolveEligibleAudience($account, $filter)`: filters `contacts` owned by `$account` having `contact_consents.status = 'opted_in'`; supports `$filter['tags']` (matches any selected tag in JSON array, portable across Postgres `jsonb` and SQLite) and `$filter['contact_ids']`; returns unique contacts ordered by `id`.
- `confirm()` runs inside `DB::transaction`, locks `Campaign` row, enforces `status === STATUS_DRAFT`, rejects if `expires_at <= max(now, scheduled_at)`, inserts unique `campaign_recipients`, updates `total_recipients`, `confirmed_at`, `confirmed_by_user_id`, `status` (`scheduled` vs `queued`).
- `recalculateStatus()` locks `Campaign` row; if status is `running` and counts of `pending`, `paused`, `processing` are all 0 → sets `finished_at = now('UTC')` and `completed_with_errors` if any `failed`/`needs_review`, else `completed`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignLifecycleTest.php`
Expected: PASS (5/5 tests).

- [ ] **Step 5: Commit**

```powershell
git add app/Domains/Campaigns/Services/CampaignLifecycleService.php tests/Feature/Domains/Campaigns/CampaignLifecycleTest.php
git commit -m "feat(campaigns): add CampaignLifecycleService with immutable audience snapshot and state transitions"
```

---

### Task 4: `ProcessCampaignNextRecipientJob` (`$tries = 1`, `SKIP LOCKED`, Pacing) & Sinkronisasi ACK Webhook

**Files:**
- Create: `app/Domains/Campaigns/Jobs/ProcessCampaignNextRecipientJob.php`
- Modify: `app/Domains/Inbox/Services/InboundEventHandler.php`
- Test: `tests/Feature/Domains/Campaigns/CampaignExecutionAndAckTest.php`

**Interfaces:**
- Consumes: `WahaGatewayInterface`, `PrivateMediaService`, `CampaignLifecycleService`, `Campaign`, `CampaignRecipient`, `ContactConsent`, `Message`, `Conversation`
- Produces:
  - `ProcessCampaignNextRecipientJob(int $campaignId)` (`public int $tries = 1`, queue `broadcast`, `handle()`, `failed()`)
  - `InboundEventHandler::handleMessageAck()` extended to sync `campaign_recipients` (`ack >= 2` → `confirmed`; `ack < 0` → `failed` + late transition `completed` → `completed_with_errors`)

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/Campaigns/CampaignExecutionAndAckTest.php` asserting:
1. **Happy path + Review Focus #4 (Inbox isolation + R-11 early echo):** Sending text AND image+caption campaign marks recipient `submitted`, stores `provider_message_id`, inserts `messages` (`sender_type = 'campaign'`, `campaign_recipient_id`), merges any early `fromMe` `system_external` echo without UNIQUE error, **preserves existing `conversations.last_message_at`, `last_message_preview`, and `unread_count` untouched**, and self-chains next `ProcessCampaignNextRecipientJob` on queue `broadcast` with delay in `[broadcast_delay_min_sec, broadcast_delay_max_sec]`.
2. **R-05 pre-send opt-out guard:** Recipient whose consent flipped to `opted_out` after confirm is marked `skipped_or_cancelled` (`opted_out_before_send`), WAHA is NOT called, and next job chains immediately (`delay 0`).
3. **R-04 session disconnected mid-campaign:** When `account->canSendOutbound()` becomes `false`, claimed recipient returns to `paused`, campaign switches to `paused` (`paused_reason = 'session_disconnected'`), remaining `pending` recipients switch to `paused`, WAHA is NOT called, and no next job is dispatched.
4. **R-02 error differentiation & `$tries = 1`:** `WahaClientException` (4xx) → `failed`; `WahaAmbiguousTimeoutException` → `needs_review` (`$job->tries === 1`, zero retry); `failed()` hook converts still-`processing` recipient to `needs_review`.
5. **R-07 lock contention:** When `lock:broadcast_session:{account_id}` is already held, second concurrent `ProcessCampaignNextRecipientJob` exits quietly with zero WAHA calls and zero status corruption.
6. **Webhook ACK sync & late error ACK:** `message.ack` (`ack = 2`) transitions `campaign_recipients` `submitted` → `confirmed`; late `message.ack` (`ack = -1`) on a `completed` campaign transitions recipient `submitted` → `failed` AND transitions campaign `completed` → `completed_with_errors`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignExecutionAndAckTest.php`
Expected: FAIL with class not found.

- [ ] **Step 3: Implement `ProcessCampaignNextRecipientJob` and update `InboundEventHandler::handleMessageAck()`**

Key details:
- Non-blocking session lock: `$lock = Cache::lock("lock:broadcast_session:{$campaign->whatsapp_account_id}", 90); if (! $lock->get()) { return; }` with `try { ... } finally { $lock->release(); }` — dispatch the chained next job **AFTER** `$lock->release()` so sync-queue tests never deadlock!
- Atomic claim query: on `DB::getDriverName() === 'pgsql'`, use `->lock('for update skip locked')`; on SQLite fallback use `->lockForUpdate()`.
- Store `$this->claimedRecipientId` on the job instance so `failed(Throwable $e)` can safely transition that exact still-`processing` recipient to `needs_review` (`worker_exception_unknown_outcome`).
- Ensure `Conversation::firstOrCreate` creates a conversation record if the contact never chatted before, with `last_message_at = null`, `unread_count = 0` — and NEVER updates `last_message_at`, `last_message_preview`, or `unread_count` for campaign sends.
- In `InboundEventHandler::handleMessageAck()`: update both `messages` (if present) and `campaign_recipients` (if present) inside the same transaction; return `STATUS_DEFERRED_ACK` only if NEITHER matched.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignExecutionAndAckTest.php`
Expected: PASS (6/6 tests).

- [ ] **Step 5: Commit**

```powershell
git add app/Domains/Campaigns/Jobs/ProcessCampaignNextRecipientJob.php app/Domains/Inbox/Services/InboundEventHandler.php tests/Feature/Domains/Campaigns/CampaignExecutionAndAckTest.php
git commit -m "feat(campaigns): add self-chaining ProcessCampaignNextRecipientJob and campaign ACK synchronization"
```

---

### Task 5: Scheduler Sweeper, Promotor FIFO & Re-Kicker (`campaigns:tick`)

**Files:**
- Create: `app/Domains/Campaigns/Services/CampaignOrchestratorService.php`
- Create: `app/Console/Commands/CampaignsTickCommand.php`
- Modify: `routes/console.php`
- Test: `tests/Feature/Domains/Campaigns/CampaignOrchestratorTickTest.php`

**Interfaces:**
- Consumes: `Campaign`, `CampaignRecipient`, `WhatsappAccount`, `ProcessCampaignNextRecipientJob`, `CampaignLifecycleService`
- Produces:
  - `CampaignOrchestratorService::tick(?CarbonImmutable $nowUtc = null): array` returning counts `['stuck_moved_to_review', 'expired_campaigns', 'promoted_scheduled', 'promoted_running', 'rekicked_running']`
  - `CampaignOrchestratorService::promoteNextQueuedForAccount(WhatsappAccount $account): ?Campaign`
  - Artisan command `php artisan campaigns:tick` scheduled `everyMinute()->withoutOverlapping()` in `routes/console.php`

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/Campaigns/CampaignOrchestratorTickTest.php` asserting:
1. **R-02 Stuck `processing` sweeper:** Recipient stuck in `processing` with `claimed_at = now - 95s` moves to `needs_review` (`worker_crash_unknown_outcome`), never back to `pending`; fresh `processing` (`claimed_at = now - 30s`) stays untouched.
2. **Expiry sweeper:** Campaign (`scheduled`, `queued`, `running`, or `paused`) with `expires_at <= now` moves to `expired`, sets `finished_at`, and updates its `pending`/`paused` recipients to `skipped_or_cancelled` (`campaign_expired`).
3. **R-03 Scheduled promotor & FIFO 1-active-per-account:** Two campaigns on Account A (`scheduled_at <= now < expires_at`) promote to `queued`, and ONLY the oldest (`confirmed_at ASC, id ASC`) promotes to `running` + dispatches 1 `ProcessCampaignNextRecipientJob` on `broadcast` (second stays `queued`). Account B independently promotes its own campaign in parallel. Accounts with `!canSendOutbound()` stay `queued` (not promoted to `running`).
4. **Self-healing re-kicker:** A `running` campaign with `pending` recipients, no held `lock:broadcast_session:{account_id}`, and no recipient claimed in the last 120s gets re-kicked with a new `ProcessCampaignNextRecipientJob`. A `running` campaign whose session lock IS held is NOT re-kicked.
5. `artisan('campaigns:tick')` exits `0`.

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignOrchestratorTickTest.php`
Expected: FAIL with class/command not found.

- [ ] **Step 3: Implement `CampaignOrchestratorService`, `CampaignsTickCommand`, and schedule in `routes/console.php`**

Also hook `CampaignLifecycleService::confirm()`, `resume()`, and `retryFailed()` (optional lightweight call or orchestrator call) so immediate `queued` campaigns start promptly when an account is idle without waiting 60 seconds for cron, while strictly respecting the 1-`running`-per-account FIFO rule!

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignOrchestratorTickTest.php`
Expected: PASS (5/5 tests).

- [ ] **Step 5: Commit**

```powershell
git add app/Domains/Campaigns/Services/CampaignOrchestratorService.php app/Console/Commands/CampaignsTickCommand.php routes/console.php app/Domains/Campaigns/Services/CampaignLifecycleService.php tests/Feature/Domains/Campaigns/CampaignOrchestratorTickTest.php
git commit -m "feat(campaigns): add minute scheduler sweeper, FIFO account promotor, and self-healing re-kicker"
```

---

### Task 6: Rekonsiliasi `needs_review` (`CampaignReconciliationService`)

**Files:**
- Create: `app/Domains/Campaigns/Services/CampaignReconciliationService.php`
- Test: `tests/Feature/Domains/Campaigns/CampaignReconciliationTest.php`

**Interfaces:**
- Consumes: `WahaGatewayInterface`, `CampaignLifecycleService`, `CampaignOrchestratorService`, `Campaign`, `CampaignRecipient`, `Message`, `AuditLog`
- Produces:
  - `CampaignReconciliationService::checkWahaStatus(User $actor, CampaignRecipient $recipient, ?string $ipAddress = null): array` (`['resolved' => bool, 'status' => string, 'source' => ?string, 'message' => string]`)
  - `CampaignReconciliationService::resolveManually(User $actor, CampaignRecipient $recipient, string $decision, string $auditNote, ?string $ipAddress = null): CampaignRecipient` (`$decision` in `'mark_sent' | 'retry'`)

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/Campaigns/CampaignReconciliationTest.php` asserting:
1. `checkWahaStatus()` resolves `needs_review` via local `messages` match within `[claimed_at - 10s, claimed_at + 120s]` + matching `body_snapshot` → populates `provider_message_id`, updates recipient to `submitted`/`confirmed`, recalculates campaign status, logs `AuditLog`.
2. `checkWahaStatus()` resolves `needs_review` via `WahaGatewayInterface::getRecentChatMessages()` (`fromMe = true`, timestamp within window, body matches `body_snapshot`) → populates `provider_message_id`, updates recipient to `submitted`, logs `AuditLog`.
3. **Review Focus #5:** When `getRecentChatMessages()` returns empty, returns out-of-window message, or throws `RuntimeException`, `checkWahaStatus()` returns `['resolved' => false, ...]` cleanly (no crash) and leaves recipient in `needs_review`.
4. `resolveManually()` rejects blank `$auditNote` (`ValidationException`), rejects non-`needs_review` recipient (`ValidationException`), marks `confirmed` on `'mark_sent'` (+ `AuditLog` with note), and resets to `pending` + re-queues eligible campaign on `'retry'` (+ `AuditLog` with note).

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignReconciliationTest.php`
Expected: FAIL with class not found.

- [ ] **Step 3: Implement `CampaignReconciliationService`**

Compare normalized trimmed `body_snapshot` (for image campaigns without caption, match within window only when uniquely identifiable or fall back to manual resolution so we never falsely match unrelated messages). Record `AuditLog` without leaking chat body.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/CampaignReconciliationTest.php`
Expected: PASS (4/4 tests).

- [ ] **Step 5: Commit**

```powershell
git add app/Domains/Campaigns/Services/CampaignReconciliationService.php tests/Feature/Domains/Campaigns/CampaignReconciliationTest.php
git commit -m "feat(campaigns): add CampaignReconciliationService for needs_review WAHA check and audited manual resolution"
```

---

### Task 7: HTTP Controllers, Policies & Routes (Kontak/Persetujuan & Kampanye — Owner-Only)

**Files:**
- Create: `app/Policies/ContactPolicy.php`
- Create: `app/Policies/CampaignPolicy.php`
- Create: `app/Domains/Contacts/Http/Controllers/ContactController.php`
- Create: `app/Domains/Campaigns/Http/Controllers/CampaignController.php`
- Modify: `routes/web.php`
- Test: `tests/Feature/Domains/Campaigns/ContactsAndCampaignsHttpTest.php`

**Interfaces:**
- Consumes: `ConsentService`, `ContactCsvImportService`, `CampaignLifecycleService`, `CampaignReconciliationService`, `CampaignOrchestratorService`
- Produces HTTP Routes (inside `auth`, `active` middleware, Owner-only `403` for Admin):
  - `GET /contacts` (`contacts.index`)
  - `POST /contacts/import` (`contacts.import`)
  - `PATCH /contacts/{contact}/tags` (`contacts.tags.update`)
  - `POST /contacts/{contact}/consent` (`contacts.consent.update`)
  - `POST /contacts/{contact}/merge` (`contacts.merge`)
  - `GET /contacts/{contact}/consent-history` (`contacts.consent.history` — JSON for drawer)
  - `GET /campaigns` (`campaigns.index`)
  - `GET /campaigns/create` (`campaigns.create`)
  - `GET /campaigns/audience-preview` (`campaigns.audience-preview` — JSON count of unique `opted_in` contacts)
  - `POST /campaigns` (`campaigns.store` — creates draft, optionally confirms immediately if `confirm_now` flag set)
  - `GET /campaigns/{campaign}` (`campaigns.show`)
  - `POST /campaigns/{campaign}/confirm` (`campaigns.confirm`)
  - `POST /campaigns/{campaign}/pause` (`campaigns.pause`)
  - `POST /campaigns/{campaign}/resume` (`campaigns.resume`)
  - `POST /campaigns/{campaign}/cancel` (`campaigns.cancel`)
  - `POST /campaigns/{campaign}/retry-failed` (`campaigns.retry-failed`)
  - Scoped (`scopeBindings()`):
    - `POST /campaigns/{campaign}/recipients/{recipient}/check-waha` (`campaigns.recipients.check-waha`)
    - `POST /campaigns/{campaign}/recipients/{recipient}/resolve` (`campaigns.recipients.resolve`)

- [ ] **Step 1: Write the failing test**

Create `tests/Feature/Domains/Campaigns/ContactsAndCampaignsHttpTest.php` asserting:
1. Admin user gets `403 Forbidden` on `/contacts`, `/contacts/import`, `/campaigns`, `/campaigns/create`, `POST /campaigns`, `POST /campaigns/{id}/confirm`, `POST /campaigns/{id}/pause`, and recipient reconcile endpoints.
2. Owner can import CSV (with opt-out guard summary in flash/session), update contact tags, update consent (rejected `422` without note when re-opting-in from `opted_out`; succeeds with note), fetch consent history JSON, and merge unresolved `@lid` contact.
3. Owner can preview audience count, create text & image campaign draft, confirm with WIB `scheduled_at`/`expires_at` (converted to UTC accurately), pause, resume, cancel, retry failed, and reconcile `needs_review` (with `404` on cross-campaign recipient IDOR via `scopeBindings()`).

- [ ] **Step 2: Run test to verify it fails**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/ContactsAndCampaignsHttpTest.php`
Expected: FAIL with 404 / controller not found.

- [ ] **Step 3: Implement Policies, `ContactController`, `CampaignController`, and register routes in `routes/web.php`**

Convert WIB datetime-local inputs (`YYYY-MM-DDTHH:mm` in `Asia/Jakarta`) cleanly to UTC `CarbonImmutable`. Validate image upload via `PrivateMediaService`. Ensure `MediaAssetPolicy::view()` already allows Owner (`$user->isOwner()`) to preview campaign images via `/media/{mediaAsset}`.

- [ ] **Step 4: Run test to verify it passes**

Run: `php vendor/bin/phpunit tests/Feature/Domains/Campaigns/ContactsAndCampaignsHttpTest.php`
Expected: PASS (3/3 tests).

- [ ] **Step 5: Commit**

```powershell
git add app/Policies/ContactPolicy.php app/Policies/CampaignPolicy.php app/Domains/Contacts/Http/Controllers/ContactController.php app/Domains/Campaigns/Http/Controllers/CampaignController.php routes/web.php tests/Feature/Domains/Campaigns/ContactsAndCampaignsHttpTest.php
git commit -m "feat(http): add owner-only Contacts, Consent, and Campaigns controllers, policies, and routes"
```

---

### Task 8: Antarmuka React/Inertia — Kontak & Persetujuan, Wizard 4-Langkah & Detail Kampanye

**Files:**
- Modify: `resources/js/layouts/AppLayout.tsx`
- Modify: `resources/js/pages/Inbox/Index.tsx`
- Create: `resources/js/pages/Contacts/Index.tsx`
- Create: `resources/js/pages/Campaigns/Index.tsx`
- Create: `resources/js/pages/Campaigns/Create.tsx`
- Create: `resources/js/pages/Campaigns/Show.tsx`
- Modify: `tests/Feature/Ui/InertiaPagesRenderTest.php`

**Interfaces:**
- Consumes: Inertia props from `ContactController::index()`, `CampaignController::index()`, `CampaignController::create()`, `CampaignController::show()`, and `InboxController::index()`
- Produces:
  - `AppLayout.tsx`: Owner nav links for `Kontak & Izin` (`/contacts`) and `Kampanye` (`/campaigns`)
  - `Inbox/Index.tsx`: Badge status izin (`Opted-In` / `Opted-Out` / `Belum Ada Izin`) di panel kontak kanan
  - `Contacts/Index.tsx`: filter nomor/izin/perlu pencocokan `@lid`/pencarian, form impor CSV + ringkasan hasil, edit tag, modal ubah izin (catatan audit wajib saat re-opt-in), aksi gabung `@lid`, dan drawer riwayat `consent_histories`
  - `Campaigns/Index.tsx`: daftar kampanye, status pill, jadwal WIB, total penerima, tombol Buat Kampanye
  - `Campaigns/Create.tsx`: Wizard 4 langkah (1. Nomor & Nama → 2. Teks atau 1 Gambar + Caption + Live Preview Bubble WA → 3. Filter Tag/Manual + Hitung Otomatis `opted_in` Unik → 4. Jadwal WIB / Kirim Sekarang + `expires_at` + Konfirmasi Snapshot)
  - `Campaigns/Show.tsx`: Kartu 8 status penerima real-time (auto-polling 5 detik saat `running`/`queued`), tombol Jeda/Lanjutkan/Batalkan/Ulangi Gagal, tabel penerima dengan filter status, dan panel rekonsiliasi `needs_review` (`Cek Status di WAHA`, `Tandai Sudah Terkirim`, `Tandai Belum Terkirim & Ulangi` dengan catatan wajib)

- [ ] **Step 1: Write the failing test**

Extend `tests/Feature/Ui/InertiaPagesRenderTest.php` asserting Owner gets HTTP 200 and exact Inertia component names:
- `GET /contacts` → `Contacts/Index`
- `GET /campaigns` → `Campaigns/Index`
- `GET /campaigns/create` → `Campaigns/Create`
- `GET /campaigns/{campaign}` → `Campaigns/Show`

- [ ] **Step 2: Run test to verify it fails / verify components missing**

Run: `php vendor/bin/phpunit tests/Feature/Ui/InertiaPagesRenderTest.php`
Expected: Verify routes work and build fails until TSX files exist (or test asserts component & props).

- [ ] **Step 3: Implement `Contacts/Index.tsx`, `Campaigns/Index.tsx`, `Campaigns/Create.tsx`, `Campaigns/Show.tsx`, and update `AppLayout.tsx` + `Inbox/Index.tsx`**

Follow existing Tailwind + TypeScript design language (`emerald`/`slate`/`amber`/`rose` tokens, Indonesian copy, WIB timestamps via `formatWibTime`, clean error display, key/reset state cleanly).

- [ ] **Step 4: Run full verification (TypeScript, Vite build, full PHPUnit suite)**

Run:
```powershell
npx.cmd tsc --noEmit; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }; npm.cmd run build; if ($LASTEXITCODE -ne 0) { exit $LASTEXITCODE }; php artisan test --do-not-cache-result
```
Expected: `tsc` 0 errors, `vite build` exit 0, 100% PHPUnit tests passed.

- [ ] **Step 5: Commit**

```powershell
git add resources/js/ tests/Feature/Ui/InertiaPagesRenderTest.php
git commit -m "feat(ui): add Contacts & Consent manager and 4-step Broadcast Campaign Wizard & detail pages"
```
