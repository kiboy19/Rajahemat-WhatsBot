# Tahap 3: Mesin Auto-Reply 7-Tahap, Jadwal WIB, Hari Libur, Draf→Snapshot, Menu Bertingkat & Katalog Live Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Membangun mesin otomasi layanan pelanggan 7-tahap per nomor WhatsApp berbasis snapshot konfigurasi imutabel (`account_config_snapshots`), evaluasi jam kerja & hari libur WIB (`Asia/Jakarta`), navigasi menu teks bertingkat + katalog produk live, pengiriman balasan bot bebas race condition (`SendBotReplyJob`), serta antarmuka dashboard Konfigurasi Bot (Draf→Validasi→Terbitkan) & Katalog Produk.

**Architecture:** Tabel `business_hours`, `holidays`, `menu_nodes`, dan `keyword_rules` berperan sebagai editor draf per nomor. Saat pemilik menekan **Validasi & Terbitkan**, `AccountConfigValidator` memeriksa seluruh konflik dan `AccountConfigPublisher` membuat baris JSONB imutabel di `account_config_snapshots` lalu mengarahkan `whatsapp_accounts.active_config_snapshot_id`. Runtime `AutoReplyEngine` membaca eksklusif dari snapshot aktif (di-cache per `snapshot_id`) dan membaca `catalog_items` secara live. Balasan bot dijadwalkan melalui `SendBotReplyJob` (queue `inbound`, `$tries = 1`) yang memeriksa ulang `conversations.mode === 'bot'` dan `canSendOutbound()` tepat sebelum memanggil WAHA.

**Tech Stack:** PHP 8.5+, Laravel 13, React 19 + TypeScript + Inertia.js v3 + Tailwind CSS v4, PostgreSQL 16 (produksi) & SQLite in-memory (test lokal), Redis 7 (`Cache::lock`), `WahaGatewayInterface` & `InboundEventHandler` (Tahap 1–2), PHPUnit.

**Spec:** `docs/superpowers/specs/2026-12-02-rajahemat-waha-bot-final-design.md`

## Global Constraints

- Evaluasi jam operasional dan hari libur menggunakan zona waktu `Asia/Jakarta` (WIB); timestamp disimpan dalam UTC.
- Hari libur aktif selalu mengalahkan jadwal mingguan; batas jam buka memakai `start_time <= now < end_time` (mulai inklusif, tutup eksklusif).
- Balasan di luar jam kerja/libur dikirim **maksimal 1 kali** per percakapan sepanjang periode tutup kontinu yang sama (`window_key` lookback maksimal 7 hari ke akhir shift buka terakhir).
- Pengeditan draf jadwal/libur/menu/keyword tidak boleh memengaruhi percakapan live sebelum lolos `AccountConfigValidator` dan diterbitkan ke `account_config_snapshots` (R-12).
- `catalog_items` bersifat live: menonaktifkan produk langsung menyembunyikannya dari jawaban bot tanpa perlu publish ulang seluruh bot (FR-10).
- `show_catalog_category` merender **1 pesan teks rapi** daftar seluruh item aktif kategori tersebut (tanpa submenu angka otomatis) dan mempertahankan `conversations.current_menu_node_id` di menu induk (Keputusan Pemilik #2).
- Pesan `fromMe = true` tidak pernah memicu auto-reply; pesan masuk lebih tua dari `stale_message_minutes` (default 15 menit) masuk inbox tanpa auto-reply (R-09, kecuali perintah `STOP`).
- `SendBotReplyJob` wajib `$tries = 1` dan memeriksa ulang `conversations.mode === 'bot'` tepat sebelum memanggil WAHA; bila admin sudah mengambil alih, balasan dibatalkan (`delivery_status = 'cancelled'`, R-06).
- Seluruh endpoint konfigurasi bot & katalog hanya dapat diakses peran `owner` (`403 Forbidden` untuk `admin`).

## Review Focus

- **Boundary jam kerja & deduplikasi penutupan lintas akhir pekan:** `08:59:59` tutup, `09:00:00` buka, `17:00:00` tutup; pesan Jumat 18:00 WIB dan Minggu 10:00 WIB wajib menghasilkan `window_key` identik (`closed:YYYY-MM-DDT17:00+07:00`) sehingga bot hanya mengirim 1 pesan tutup sepanjang akhir pekan (dipin di Task 3).
- **Isolasi draf vs snapshot terbit (R-12) & pemulihan node menu terhapus:** Mengubah/menghapus draf `menu_nodes` tanpa klik Publish tidak memengaruhi balasan pelanggan live; setelah snapshot baru diterbitkan tanpa `current_menu_node_id` pelanggan, pesan berikutnya wajib reset aman ke menu utama tanpa error (dipin di Task 2 & Task 4).
- **Race condition Admin mengambil alih saat balasan bot masih antre (R-06):** `SendBotReplyJob` memeriksa ulang `conversations.mode` di dalam lock percakapan sebelum memanggil WAHA; bila mode sudah `admin`, status pesan berubah ke `cancelled` dan `WahaGatewayInterface::sendText` tidak dipanggil (dipin di Task 5).
- **Validasi siklus pohon menu, shift overlap, nol shift aktif & tabrakan keyword sistem:** `AccountConfigValidator` menolak publikasi jika terdapat siklus `parent_id` (`A -> B -> A`), shift bertumpuk, 0 shift aktif, `option_key` ganda, atau keyword identik dengan perintah wajib (`stop`, `berhenti`, `menu`, `kembali`, `admin`, `0`) (dipin di Task 2).
- **Pesan terlambat pasca-downtime (R-09) & batas anti-spam fallback:** Pesan dengan umur > `stale_message_minutes` tidak memicu auto-reply (kecuali `STOP`), dan fallback berturut-turut berhenti setelah `fallback_repeat_limit` (2) dalam 30 menit hingga input valid diterima (dipin di Task 5).

---

## File Structure

- **Database & Models:**
  - `database/migrations/2026_12_02_200001_create_account_config_snapshots_table.php`
  - `database/migrations/2026_12_02_200002_create_business_hours_table.php`
  - `database/migrations/2026_12_02_200003_create_holidays_table.php`
  - `database/migrations/2026_12_02_200004_create_catalog_items_table.php`
  - `database/migrations/2026_12_02_200005_create_menu_nodes_table.php`
  - `database/migrations/2026_12_02_200006_create_keyword_rules_table.php`
  - `app/Models/AccountConfigSnapshot.php`, `BusinessHour.php`, `Holiday.php`, `CatalogItem.php`, `MenuNode.php`, `KeywordRule.php`
  - Modify: `app/Models/WhatsappAccount.php` (relasi `activeConfigSnapshot`, `configSnapshots`, `businessHours`, `holidays`, `menuNodes`, `keywordRules`, `catalogItems`)
- **Domain Automation (`app/Domains/Automation/`):**
  - `app/Domains/Automation/Contracts/OptOutCommandHandlerInterface.php` (hook Tahap 2 untuk `STOP`, diimplementasikan default ringan di Tahap 3 & penuh dengan `contact_consents` di Tahap 4)
  - `app/Domains/Automation/Data/ScheduleDecision.php`, `AutoReplyDecision.php`
  - `app/Domains/Automation/Services/AccountConfigValidator.php`
  - `app/Domains/Automation/Services/AccountConfigPublisher.php`
  - `app/Domains/Automation/Services/ScheduleEvaluator.php`
  - `app/Domains/Automation/Services/CatalogRenderer.php`
  - `app/Domains/Automation/Services/MenuNavigator.php`
  - `app/Domains/Automation/Services/KeywordMatcher.php`
  - `app/Domains/Automation/Services/AutoReplyEngine.php` (mesin 7-tahap)
  - `app/Domains/Automation/Jobs/SendBotReplyJob.php` (queue `inbound`, `$tries = 1`, pre-send guard R-06 & R-11)
  - `app/Domains/Automation/Http/Controllers/BotConfigController.php`
  - `app/Domains/Catalog/Http/Controllers/CatalogController.php`
  - Modify: `app/Domains/Inbox/Services/InboundEventHandler.php` (memicu `AutoReplyEngine` untuk pesan masuk baru pelanggan)
  - Modify: `app/Providers/AppServiceProvider.php` (bind default `OptOutCommandHandlerInterface`)
- **Inertia React Frontend (`resources/js/`):**
  - `resources/js/pages/BotConfig/Edit.tsx` (4 tab: Jam Kerja & Template, Hari Libur, Builder Menu + Live Preview WA, Keyword + tombol Validasi & Terbitkan)
  - `resources/js/pages/Catalog/Index.tsx` (CRUD Katalog Produk Live per nomor + toggle aktif)
  - Modify: `resources/js/pages/Accounts/Index.tsx` (tautan "Atur Bot & Menu" dan "Katalog Produk" per kartu nomor)
- **Tests (`tests/`):**
  - `tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php`
  - `tests/Unit/Domains/Automation/ScheduleEvaluatorTest.php`
  - `tests/Feature/Domains/Automation/MenuKeywordAndCatalogTest.php`
  - `tests/Feature/Domains/Automation/AutoReplyEngineAndBotJobTest.php`
  - `tests/Feature/Domains/Automation/BotConfigAndCatalogHttpTest.php`

---

### Task 1: Skema Database & Model Draf Konfigurasi, Snapshot Imutabel & Katalog Live

**Files:**
- Create: `database/migrations/2026_12_02_200001_create_account_config_snapshots_table.php` .. `2026_12_02_200006_create_keyword_rules_table.php`
- Create: `app/Models/AccountConfigSnapshot.php`, `BusinessHour.php`, `Holiday.php`, `CatalogItem.php`, `MenuNode.php`, `KeywordRule.php`
- Modify: `app/Models/WhatsappAccount.php`
- Test: `tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php` (bagian skema)

**Interfaces:**
- Consumes: `WhatsappAccount`, `User` (Tahap 1–2)
- Produces:
  - `AccountConfigSnapshot` (`version`, `payload_json` cast array, `published_by_user_id`, `published_at`, `UNIQUE (whatsapp_account_id, version)`)
  - `BusinessHour` (`day_of_week` 0..6, `start_time` string `HH:MM:SS`, `end_time` string `HH:MM:SS`, `is_active`)
  - `Holiday` (`holiday_date` date, `name`, `custom_message`, `reopen_date`, `reopen_note`, `is_active`, `UNIQUE (whatsapp_account_id, holiday_date)`)
  - `CatalogItem` (`category`, `name`, `short_description`, `product_url`, `sort_order`, `is_active`)
  - `MenuNode` (`parent_id`, `option_key`, `title`, `body_template`, `action_type` (`submenu|show_catalog_category|show_catalog_item|static_reply|handoff_admin`), `target_catalog_item_id`, `target_category`, `sort_order`, `is_root`, `is_active`)
  - `KeywordRule` (`normalized_keyword`, `match_type` (`exact|contains`), `priority`, `action_type` (`static_reply|open_menu_node|show_catalog_item|show_catalog_category|handoff_admin`), `response_text`, `target_menu_node_id`, `target_catalog_item_id`, `target_category`, `is_active`)

- [ ] **Step 1: Write the failing schema test in `tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php`**

Asserts:
- Creating `AccountConfigSnapshot` enforces `UNIQUE (whatsapp_account_id, version)`.
- Creating `Holiday` enforces `UNIQUE (whatsapp_account_id, holiday_date)`.
- `WhatsappAccount` relationships (`businessHours`, `holidays`, `menuNodes`, `keywordRules`, `catalogItems`, `activeConfigSnapshot`) resolve cleanly.

- [ ] **Step 2: Run test to verify RED failure**

Run: `php artisan test tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php`
Expected: FAIL (missing models & migrations).

- [ ] **Step 3: Create all 6 migrations, 6 models, and update `WhatsappAccount`**

- Use `$table->jsonb('payload_json')` on `account_config_snapshots`.
- Keep `start_time`/`end_time` as string/char(8) (`HH:MM:SS`, mendukung `24:00:00` untuk batas akhir hari lintas tengah malam pada SQLite & PostgreSQL tanpa penolakan `TIME` strict pada `24:00:00`).

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add database/migrations/2026_12_02_2000* app/Models/ tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php
git commit -m "feat(automation): add draft config, immutable snapshot, and live catalog schema"
```

---

### Task 2: `AccountConfigValidator` & `AccountConfigPublisher` (Draf → Snapshot Imutabel)

**Files:**
- Create: `app/Domains/Automation/Services/AccountConfigValidator.php`
- Create: `app/Domains/Automation/Services/AccountConfigPublisher.php`
- Modify: `tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php`

**Interfaces:**
- Consumes: Task 1 models, `AuditLog`, `Cache`
- Produces:
  - `AccountConfigValidator::validate(WhatsappAccount $account): array` (`list<string>` pesan konflik bahasa Indonesia; kosong = valid)
  - `AccountConfigPublisher::publish(User $actor, WhatsappAccount $account, ?string $ipAddress = null): AccountConfigSnapshot` (melempar `ValidationException` bila validator mengembalikan error; menaikkan `version`, menyimpan snapshot imutabel, memperbarui `active_config_snapshot_id`, menulis `audit_logs` `config.published`)
  - `AccountConfigPublisher::getActiveSnapshotPayload(WhatsappAccount $account): ?array` (membaca snapshot aktif dari cache/DB)
  - `AccountConfigPublisher::hasUnpublishedChanges(WhatsappAccount $account): bool`

- [ ] **Step 1: Add failing validator & publisher tests to `Phase3SchemaAndPublisherTest.php`**

Test assertions to write:
1. `test_validator_rejects_zero_shifts_overlapping_shifts_menu_cycles_and_reserved_keywords` (**pins Review Focus #4**):
   - 0 active shifts -> error.
   - Two overlapping shifts (`09:00:00–13:00:00` & `12:00:00–17:00:00`) -> error.
   - Missing active root menu or 2 active root menus -> error.
   - Circular menu parent (`nodeA.parent_id = nodeB.id`, `nodeB.parent_id = nodeA.id`) -> error.
   - Duplicate active `option_key` under same parent -> error.
   - Active keyword matching reserved command (`stop`, `berhenti`, `menu`, `kembali`, `admin`, `0`) -> error.
   - Menu node referencing inactive `catalog_item` -> error.
2. `test_publisher_creates_immutable_snapshot_and_draft_edits_do_not_affect_published_snapshot` (**pins Review Focus #2 part 1 / R-12**):
   - Publishes valid config -> `version === 1`, `active_config_snapshot_id` points to snapshot #1, `hasUnpublishedChanges === false`, `audit_logs` has `config.published`.
   - Mutates draft `menu_nodes.title` afterwards without publishing -> `hasUnpublishedChanges === true` while `getActiveSnapshotPayload()` still returns original published title!

- [ ] **Step 2: Run test to verify RED failure**

Run: `php artisan test tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php`
Expected: FAIL (`AccountConfigValidator` / `AccountConfigPublisher` not found).

- [ ] **Step 3: Implement `AccountConfigValidator` and `AccountConfigPublisher`**

- Deterministic payload serialization (`buildDraftPayload(WhatsappAccount $account): array`) sorted by ID/order so `hasUnpublishedChanges()` compares `sha256(json_encode($draft)) !== sha256(json_encode($published))` cleanly!
- Cycle detection in `AccountConfigValidator` via visited-set DFS over active `menu_nodes`.
- Reserved commands constant: `['stop', 'berhenti', 'unsub', 'unsubscribe', 'menu', 'utama', 'kembali', 'admin', 'cs', 'bantuan admin', '0']`.

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Automation/Services/AccountConfigValidator.php app/Domains/Automation/Services/AccountConfigPublisher.php tests/Feature/Domains/Automation/Phase3SchemaAndPublisherTest.php
git commit -m "feat(automation): add atomic config validator and immutable snapshot publisher"
```

---

### Task 3: `ScheduleEvaluator` (WIB, Batas Inklusif/Eksklusif, Hari Libur & Lookback 7 Hari)

**Files:**
- Create: `app/Domains/Automation/Data/ScheduleDecision.php`
- Create: `app/Domains/Automation/Services/ScheduleEvaluator.php`
- Test: `tests/Unit/Domains/Automation/ScheduleEvaluatorTest.php`

**Interfaces:**
- Consumes: snapshot payload array (`business_hours`, `holidays`, `templates.closed_message`) from Task 2
- Produces:
  - `ScheduleDecision` readonly DTO (`bool $isOpen`, `string $reason` (`'open'|'holiday'|'closed'`), `?string $windowKey`, `?string $replyText`)
  - `ScheduleEvaluator::evaluate(array $snapshotPayload, CarbonImmutable $nowUtc, string $timezone = 'Asia/Jakarta'): ScheduleDecision`

- [ ] **Step 1: Write the failing test `tests/Unit/Domains/Automation/ScheduleEvaluatorTest.php`**

Test assertions to write (**pins Review Focus #1**):
1. `test_enforces_inclusive_start_and_exclusive_end_boundaries_in_wib`:
   - Shift Senin `09:00:00–17:00:00` WIB.
   - `08:59:59` WIB -> `isOpen === false`, `reason === 'closed'`.
   - `09:00:00` WIB -> `isOpen === true`, `reason === 'open'`.
   - `16:59:59` WIB -> `isOpen === true`.
   - `17:00:00` WIB -> `isOpen === false`, `reason === 'closed'`.
2. `test_holiday_overrides_weekly_business_hours_and_includes_reopen_info`:
   - Active holiday on `2026-12-25` during normal open shift (`10:00:00` WIB) -> `isOpen === false`, `reason === 'holiday'`, `windowKey === 'holiday:2026-12-25'`, `replyText` contains `custom_message` & reopen date.
3. `test_multi_day_weekend_closure_produces_identical_window_key_anchored_to_last_open_shift_end`:
   - Open Mon–Fri `09:00:00–17:00:00` WIB; closed Sat–Sun.
   - Friday `18:00:00` WIB, Saturday `10:00:00` WIB, Sunday `23:30:00` WIB, and Monday `08:30:00` WIB ALL produce the exact same `windowKey === 'closed:2026-12-04T17:00+07:00'`.
4. `test_supports_multi_range_shifts_and_midnight_split_shifts`:
   - Shift `22:00:00–24:00:00` on day N and `00:00:00–06:00:00` on day N+1: `23:30:00` day N -> open, `00:00:00` day N+1 -> open, `06:00:00` day N+1 -> closed.

- [ ] **Step 2: Run test to verify RED failure**

Run: `php artisan test tests/Unit/Domains/Automation/ScheduleEvaluatorTest.php`
Expected: FAIL (classes not found).

- [ ] **Step 3: Implement `ScheduleDecision` and `ScheduleEvaluator`**

- Convert `$nowUtc->setTimezone($timezone)`.
- Compare times using seconds-since-midnight (`0..86400`, where `24:00:00` = `86400`).
- Lookback algorithm when closed: iterate `$offsetDays = 0..7` backward from current WIB date, checking active shifts on that day whose end timestamp is `<= $nowLocal`; anchor `windowKey` to the latest shift end timestamp found (`closed:YYYY-MM-DDTHH:MM+07:00`).

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Automation/Data/ScheduleDecision.php app/Domains/Automation/Services/ScheduleEvaluator.php tests/Unit/Domains/Automation/ScheduleEvaluatorTest.php
git commit -m "feat(automation): add WIB ScheduleEvaluator with holiday override and 7-day closed window key"
```

---

### Task 4: `CatalogRenderer`, `MenuNavigator` & `KeywordMatcher`

**Files:**
- Create: `app/Domains/Automation/Services/CatalogRenderer.php`
- Create: `app/Domains/Automation/Services/MenuNavigator.php`
- Create: `app/Domains/Automation/Services/KeywordMatcher.php`
- Test: `tests/Feature/Domains/Automation/MenuKeywordAndCatalogTest.php`

**Interfaces:**
- Consumes: `WhatsappAccount`, `CatalogItem`, snapshot payload (`menu_nodes`, `keyword_rules`)
- Produces:
  - `CatalogRenderer`:
    - `renderCategory(WhatsappAccount $account, string $category): string` (1 pesan teks rapi seluruh item aktif + footer navigasi; pesan sopan bila 0 item aktif)
    - `renderItem(WhatsappAccount $account, int $catalogItemId): string` (detail produk aktif + tautan opsional + footer; pesan sopan bila nonaktif/terhapus)
  - `MenuNavigator::handle(WhatsappAccount $account, array $snapshotPayload, ?int $currentMenuNodeId, string $normalizedInput): ?array` (`['reply_text' => string, 'next_menu_node_id' => ?int, 'handoff_admin' => bool, 'matched' => bool, 'invalid_numeric_option' => bool]`)
  - `KeywordMatcher::match(WhatsappAccount $account, array $snapshotPayload, string $normalizedInput): ?array` (`['reply_text' => string, 'next_menu_node_id' => ?int, 'handoff_admin' => bool]`)

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Automation/MenuKeywordAndCatalogTest.php`**

Test assertions to write:
1. `test_menu_navigation_traverses_submenu_returns_to_parent_and_keeps_leaf_state_on_category_list`:
   - `MENU` -> shows root options (`next_menu_node_id = root.id`).
   - `1` (submenu Produk) -> moves `next_menu_node_id = produk.id`.
   - `1` (`show_catalog_category` = `'Paket Hemat'`) -> renders **1 formatted text message** with active items only (inactive item hidden immediately live!), and **`next_menu_node_id` STAYS on `produk.id`**!
   - `0` or `KEMBALI` -> moves back to `root.id`.
   - `ADMIN` -> sets `handoff_admin = true`, `next_menu_node_id = null`.
2. `test_deleted_active_menu_node_in_new_snapshot_gracefully_resets_to_root` (**pins Review Focus #2 part 2**):
   - Passes `currentMenuNodeId = 9999` (absent in snapshot) with input `'1'` -> resets safely to root menu text and `next_menu_node_id = root.id`.
3. `test_deactivated_catalog_item_or_empty_category_returns_polite_unavailable_message`:
   - Deactivating `CatalogItem` immediately causes `renderItem()` and `renderCategory()` to exclude it and return polite unavailable copy when empty.
4. `test_keyword_matcher_normalizes_whitespace_case_and_prioritizes_exact_by_priority_asc`:
   - Input `"  HARGA   PROMO "` matches normalized `'harga promo'` exact before contains; lower `priority` integer wins.

- [ ] **Step 2: Run test to verify RED failure**

Run: `php artisan test tests/Feature/Domains/Automation/MenuKeywordAndCatalogTest.php`
Expected: FAIL (classes not found).

- [ ] **Step 3: Implement `CatalogRenderer`, `MenuNavigator`, and `KeywordMatcher`**

- Navigation footer copy consistent across menu & catalog outputs: `Ketik 0 / KEMBALI untuk menu sebelumnya · MENU untuk awal · ADMIN untuk bantuan`.
- `MenuNavigator` recognizes wrong numeric choice (e.g. `'9'` when active node only has `'1'` and `'2'`) by returning `invalid_numeric_option = true` + re-rendered active menu options for Stage 7!

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Automation/Services/CatalogRenderer.php app/Domains/Automation/Services/MenuNavigator.php app/Domains/Automation/Services/KeywordMatcher.php tests/Feature/Domains/Automation/MenuKeywordAndCatalogTest.php
git commit -m "feat(automation): add live CatalogRenderer, MenuNavigator, and KeywordMatcher"
```

---

### Task 5: `AutoReplyEngine` (7-Tahap), `SendBotReplyJob` (Guard R-06) & Integrasi `InboundEventHandler`

**Files:**
- Create: `app/Domains/Automation/Contracts/OptOutCommandHandlerInterface.php`
- Create: `app/Domains/Automation/Services/DefaultOptOutCommandHandler.php`
- Create: `app/Domains/Automation/Data/AutoReplyDecision.php`
- Create: `app/Domains/Automation/Services/AutoReplyEngine.php`
- Create: `app/Domains/Automation/Jobs/SendBotReplyJob.php`
- Modify: `app/Domains/Inbox/Services/InboundEventHandler.php` (panggil `AutoReplyEngine` setelah pesan masuk pelanggan tersimpan!)
- Modify: `app/Providers/AppServiceProvider.php` (bind `OptOutCommandHandlerInterface` -> `DefaultOptOutCommandHandler`)
- Test: `tests/Feature/Domains/Automation/AutoReplyEngineAndBotJobTest.php`

**Interfaces:**
- Consumes: `AccountConfigPublisher` (Task 2), `ScheduleEvaluator` (Task 3), `MenuNavigator` & `KeywordMatcher` (Task 4), `WahaGatewayInterface` (Tahap 1), `Conversation`, `Message`
- Produces:
  - `OptOutCommandHandlerInterface::handleOptOut(WhatsappAccount $account, Contact $contact, Message $inboundMessage): ?string` (returns 1-time confirmation copy or `null` if already opted out; Tahap 4 swaps binding to persistent `ContactConsentService`)
  - `AutoReplyEngine::evaluateAndQueue(WhatsappAccount $account, Contact $contact, Conversation $conversation, Message $inboundMessage): AutoReplyDecision`
  - `SendBotReplyJob(int $messageId, int $expectedModeVersion, bool $allowInAdminMode = false)` (`public int $tries = 1;` on queue `'inbound'`, checks `conversations.mode === 'bot'` when `!$allowInAdminMode`, `mode_version`, and `$account->canSendOutbound()` before WAHA send)

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Automation/AutoReplyEngineAndBotJobTest.php`**

Test assertions to write:
1. `test_stale_inbound_message_skips_auto_reply_but_still_processes_stop_command` (**pins Review Focus #5 part 1 / R-09**):
   - Inbound `'MENU'` timestamped 20 minutes ago -> saved in inbox, zero `SendBotReplyJob` dispatched.
   - Inbound `'STOP'` timestamped 20 minutes ago -> Stage 2 still invokes `OptOutCommandHandlerInterface`!
2. `test_closed_or_holiday_notice_sent_once_per_continuous_closed_window_and_admin_mode_silences_bot`:
   - Two consecutive messages during the same weekend closure -> only 1 `SendBotReplyJob` dispatched (`last_closed_notice_key` deduplicates the 2nd).
   - Conversation in `mode = 'admin'` -> zero bot replies dispatched.
3. `test_fallback_stops_repeating_after_limit_within_30_minutes_and_resets_on_valid_command` (**pins Review Focus #5 part 2**):
   - 3 consecutive unrecognized messages with `fallback_repeat_limit = 2` -> 1st & 2nd dispatch fallback, 3rd stays silent!
   - 4th message `'MENU'` -> resets `consecutive_fallback_count = 0` and sends root menu.
   - Captionless inbound image (`body = null`, `hasMedia = true`) -> triggers controlled fallback subject to the same limit.
4. `test_send_bot_reply_job_cancels_send_if_admin_took_over_while_job_was_queued` (**pins Review Focus #3 / R-06**):
   - Queues `SendBotReplyJob($msg->id, expectedModeVersion: 1)`, then admin runs `takeover()` (`mode = 'admin'`, `mode_version = 2`); running `SendBotReplyJob` marks `$msg` as `delivery_status = 'cancelled'` and calls `WahaGatewayInterface::sendText` **0 times**!
5. `test_from_me_outbound_echo_never_triggers_auto_reply_end_to_end`:
   - `InboundEventHandler` receiving `fromMe = true` message -> saves as `system_external`, dispatches **0** `SendBotReplyJob`.

- [ ] **Step 2: Run test to verify RED failure**

Run: `php artisan test tests/Feature/Domains/Automation/AutoReplyEngineAndBotJobTest.php`
Expected: FAIL (classes not found).

- [ ] **Step 3: Implement `OptOutCommandHandlerInterface`, `DefaultOptOutCommandHandler`, `AutoReplyDecision`, `AutoReplyEngine`, `SendBotReplyJob`, and integrate into `InboundEventHandler`**

- Normalize inbound text: `trim`, collapse whitespace `preg_replace('/\s+/u', ' ', ...)`, lowercase; strip edge punctuation when checking `STOP` (`stop`, `berhenti`, `unsub`, `unsubscribe`).
- Guard in `AutoReplyEngine`: skip if `! $account->canSendOutbound()` or no published snapshot exists (except Stage 2 `STOP` consent recording).
- Guard in `SendBotReplyJob`: inside `Cache::lock("lock:conv:{$account->id}:{$contact->id}", 30)`, re-read fresh `Conversation` & `WhatsappAccount`; if `$conversation->mode !== 'bot'` (unless `$message->sender_type === 'bot'` for the 1-time admin handoff confirmation or 1-time `STOP` confirmation — pass `bool $allowInAdminMode = false` flag on `SendBotReplyJob` so handoff confirmation & `STOP` confirmation still deliver cleanly while regular bot replies abort on takeover!), cancel cleanly. Also handle R-11 early `fromMe` echo merge identically to `SendAdminReplyJob` and add `failed(Throwable)`.

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Automation/ app/Domains/Inbox/Services/InboundEventHandler.php app/Providers/AppServiceProvider.php tests/Feature/Domains/Automation/AutoReplyEngineAndBotJobTest.php
git commit -m "feat(automation): wire 7-stage AutoReplyEngine and takeover-safe SendBotReplyJob"
```

---

### Task 6: Controller Konfigurasi Bot (Draf → Publish) & CRUD Katalog Produk Live (Owner-Only)

**Files:**
- Create: `app/Domains/Automation/Http/Controllers/BotConfigController.php`
- Create: `app/Domains/Catalog/Http/Controllers/CatalogController.php`
- Modify: `routes/web.php` (owner-only routes `/accounts/{account}/bot-config/*` dan `/accounts/{account}/catalog/*`)
- Test: `tests/Feature/Domains/Automation/BotConfigAndCatalogHttpTest.php`

**Interfaces:**
- Consumes: `WhatsappAccountPolicy::manage`, `AccountConfigValidator`, `AccountConfigPublisher`, `BusinessHour`, `Holiday`, `MenuNode`, `KeywordRule`, `CatalogItem`
- Produces:
  - Bot Config routes (owner-only):
    - `GET /accounts/{account}/bot-config` (Inertia `BotConfig/Edit` dengan draft schedules, holidays, menus, keywords, templates, active snapshot info, `has_unpublished_changes`)
    - `PUT /accounts/{account}/bot-config/schedule` (replace weekly shifts & templates)
    - `POST /accounts/{account}/bot-config/holidays`, `DELETE /accounts/{account}/bot-config/holidays/{holiday}`
    - `POST /accounts/{account}/bot-config/menus`, `PATCH /accounts/{account}/bot-config/menus/{menuNode}`, `DELETE /accounts/{account}/bot-config/menus/{menuNode}`
    - `POST /accounts/{account}/bot-config/keywords`, `DELETE /accounts/{account}/bot-config/keywords/{keywordRule}`
    - `POST /accounts/{account}/bot-config/publish`
  - Catalog routes (owner-only):
    - `GET /accounts/{account}/catalog` (Inertia `Catalog/Index`)
    - `POST /accounts/{account}/catalog`, `PATCH /accounts/{account}/catalog/{catalogItem}`, `DELETE /accounts/{account}/catalog/{catalogItem}`

- [ ] **Step 1: Write the failing test `tests/Feature/Domains/Automation/BotConfigAndCatalogHttpTest.php`**

Test assertions to write:
1. `test_owner_can_manage_draft_schedule_holiday_menu_keyword_and_publish_snapshot`: full HTTP flow saving schedule, holiday, root + submenu, keyword, and calling `POST /publish` -> snapshot #1 created; invalid publish returns session errors without replacing active snapshot.
2. `test_owner_can_crud_live_catalog_items_and_toggle_active`: creates item with valid `https://` URL (rejects `javascript:` URL!), toggles `is_active = false`, deletes item.
3. `test_admin_receives_403_on_all_bot_config_and_catalog_routes` + **cross-account IDOR guard** (`DELETE /accounts/{accountA}/catalog/{itemOwnedByAccountB}` -> `404` via scoped route binding `->scopeBindings()`!).

- [ ] **Step 2: Run test to verify RED failure**

Run: `php artisan test tests/Feature/Domains/Automation/BotConfigAndCatalogHttpTest.php`
Expected: FAIL (controllers/routes not found).

- [ ] **Step 3: Implement `BotConfigController`, `CatalogController`, and scoped owner routes**

- Use `->scopeBindings()` on nested resource routes (`{holiday}`, `{menuNode}`, `{keywordRule}`, `{catalogItem}`) so cross-account parameter tampering always returns `404`!
- Validate `product_url` strictly with `['nullable', 'url:http,https', 'max:500']` (never allowing `javascript:` or `data:` URLs).

- [ ] **Step 4: Run full test suite to verify GREEN**

Run: `php artisan test`
Expected: PASS.

- [ ] **Step 5: Commit**

```bash
git add app/Domains/Automation/Http/ app/Domains/Catalog/ routes/web.php tests/Feature/Domains/Automation/BotConfigAndCatalogHttpTest.php
git commit -m "feat(automation): add owner-only Bot Config draft-to-publish and live Catalog controllers"
```

---

### Task 7: Antarmuka Dashboard React + Inertia (`BotConfig/Edit.tsx` & `Catalog/Index.tsx`)

**Files:**
- Create: `resources/js/pages/BotConfig/Edit.tsx` (4 tab + Live WhatsApp Menu Preview + banner status draf + tombol Validasi & Terbitkan + daftar error konflik)
- Create: `resources/js/pages/Catalog/Index.tsx` (CRUD katalog produk live + toggle aktif/nonaktif instan)
- Modify: `resources/js/pages/Accounts/Index.tsx` (tautan "Atur Bot & Menu" & "Katalog Produk" di tiap kartu nomor)
- Modify: `tests/Feature/Ui/InertiaPagesRenderTest.php` (verifikasi render `BotConfig/Edit` & `Catalog/Index` untuk owner dan `403` untuk admin)

**Interfaces:**
- Consumes: routes & Inertia props from Task 6
- Produces:
  - Complete owner UI for per-number weekly schedules, holidays, hierarchical menu builder with live WhatsApp preview, keyword priority rules, atomic Publish button, and live product catalog CRUD.

- [ ] **Step 1: Add failing Inertia render assertions in `tests/Feature/Ui/InertiaPagesRenderTest.php`**

Asserts `owner` renders `BotConfig/Edit` and `Catalog/Index` with expected props; `admin` receives `403`.

- [ ] **Step 2: Run test to verify RED failure**

Run: `php artisan test tests/Feature/Ui/InertiaPagesRenderTest.php`
Expected: FAIL (`Inertia page component file [BotConfig/Edit] does not exist`).

- [ ] **Step 3: Implement `BotConfig/Edit.tsx`, `Catalog/Index.tsx`, and links on `Accounts/Index.tsx`**

- Tabbed layout on `BotConfig/Edit.tsx` with clear dirty banner ("Ada perubahan draf yang belum diterbitkan") vs published version badge ("Aktif: Versi #N · WIB"), and clear error box when `POST /publish` returns validation conflicts.
- Live WhatsApp text bubble preview inside the Menu tab showing exactly how customers will see the selected menu node.

- [ ] **Step 4: Run TypeScript check, Vite build, and full PHPUnit suite**

Run: `npx.cmd tsc --noEmit && npm.cmd run build && php artisan test --do-not-cache-result`
Expected: TypeScript 0 errors, Vite build exit 0, and ALL PHPUnit tests passing.

- [ ] **Step 5: Commit**

```bash
git add resources/js/pages/BotConfig/ resources/js/pages/Catalog/ resources/js/pages/Accounts/Index.tsx tests/Feature/Ui/InertiaPagesRenderTest.php
git commit -m "feat(ui): add Bot Config draft-to-publish builder and live Catalog Inertia pages"
```
