# Desain Arsitektur: Mesin Pacing 5 Lapis Bersama & Fitur Forward Pesan ke Grup WhatsApp (Multi-Jadwal)

**Tanggal:** 2026-12-04  
**Status:** Disetujui & Diimplementasikan  
**Pendekatan Terpilih:** Pendekatan A — Domain Terpisah `GroupForwarding` + Mesin Pacing Bersama (`OutboundPacingService`)

---

## 1. Tujuan & Alasan (Intent & Why)

Dokumen ini menyelesaikan dua kebutuhan operasional yang saling terhubung pada Rajahemat WhatsBOT:

1. **Pengamanan Laju Pengiriman (*Safe Broadcast Pacing*):** Pasca insiden pembatasan sementara 24 jam pada nomor WhatsApp Business akibat laju broadcast lama (`4–12 detik` non-stop tanpa batas kuota dan tanpa rem darurat), sistem membutuhkan mesin pacing terpusat 5 lapis (jeda acak natural antar-pesan, istirahat batch otomatis beberapa menit, kuota keras per jam & per hari per nomor WA, jam kirim wajar WIB, serta *circuit breaker* otomatis).
2. **Fitur Forward Pesan ke Grup WhatsApp (`GroupForwarding`) dengan Multi-Jadwal:** Pemilik bisnis membutuhkan kemampuan mem-forward **pesan dari orang lain** (baik dari Inbox maupun langsung dari 20 pesan terakhir di Chat/Grup mana saja di WAHA) ke grup publik / grup yang sudah di-join oleh nomor WA terhubung, dengan pilihan **Kirim Sekarang**, **Multi Tanggal & Jam Spesifik**, maupun **Jadwal Berulang** (wajib memiliki batas tanggal selesai).

Karena **Broadcast Kontak** dan **Forward Grup** dapat berjalan pada nomor WhatsApp yang sama, keduanya **wajib berbagi satu mesin pacing (`OutboundPacingService`), satu kunci sesi per akun (`lock:broadcast_session:{account_id}`), dan satu perhitungan kuota gabungan per jam/per hari**, agar dua fitur tidak pernah mengirim secara paralel atau melampaui batas aman pada nomor yang sama.

> **Catatan Kepatuhan Platform:** WAHA (`GOWS`) adalah klien multi-device tidak resmi. Pacing 5 lapis menekan lonjakan pengiriman dan risiko laporan spam secara signifikan, namun tidak dapat menjamin 0% bebas restriction. Sangat disarankan memakai nomor WA operasional terpisah dari nomor CS utama untuk aktivitas promosi grup maupun broadcast volume menengah.

---

## 2. Ruang Lingkup (Goals, Non-Goals, Anti-Goals)

### Goals
1. **Tahap 1 — Mesin Pacing 5 Lapis Bersama & Pengamanan Broadcast Kontak:**
   - Pengaturan pacing & kuota per nomor WA di Dashboard dengan 3 preset: **Pemulihan / Super Aman**, **Normal**, dan **Kustom** (dengan batas bawah aman yang tidak bisa dilewati).
   - Jeda antar-pesan acak natural (*triangular jitter*), istirahat otomatis antar-batch (`next_dispatch_at`), kuota gabungan per jam & per hari per nomor WA, jam kirim WIB (`08:00–20:30` default), serta *circuit breaker* otomatis saat error beruntun (`>= 3`) atau tingkat gagal tinggi.
   - Memperbaiki `CampaignOrchestratorService` agar menghormati `next_dispatch_at` (tidak keliru me-rekick kampanye yang sedang istirahat batch 10–15 menit).
   - Peningkatan kualitas audiens Broadcast Kontak: personalisasi `{nama}` (fallback `Kak`), opsi footer pengingat `STOP`, filter kontak aktif (`warm_days` berdasarkan `last_inbound_at`), dan *frequency cap* per kontak (default 7 hari).
2. **Tahap 2 — Domain `GroupForwarding` (Multi-Jadwal & Preset Grup):**
   - Sinkronisasi daftar grup yang diikuti akun WA via WAHA `GET /api/{session}/groups?exclude=participants`, tersimpan di `whatsapp_groups` dengan dukungan **tag/preset grup** dan deteksi otomatis grup *read-only* (`is_announce = true`).
   - Pemilih sumber pesan 2 mode: **Dari Inbox** (DB `messages`) atau **Dari Chat/Grup WAHA** (browse 20 pesan terakhir langsung via WAHA tanpa mengotori Inbox CS).
   - Eksekusi forward asli melalui WAHA **`POST /api/forwardMessage`** (mempertahankan format asli teks/gambar/video/dokumen).
   - 3 mode jadwal dalam 1 tugas forward: **Kirim Sekarang**, **Multi Tanggal & Jam Spesifik**, dan **Jadwal Berulang** (pilih hari + 1 atau lebih jam WIB + wajib tanggal berakhir).
   - Kontrol penuh (Pause, Resume, Cancel per jadwal maupun seluruh tugas) + status real-time (*Istirahat Batch*, *Menunggu Kuota Jam*, *Auto-Pause Circuit Breaker*).
   - Integrasi keamanan Disaster Recovery: `app:post-restore-lock` turut menjeda `group_forward_runs` aktif saat restore.

### Non-Goals
- Mengirim pesan grup masuk ke dalam Inbox CS (`WahaPayloadNormalizer` tetap mengabaikan pesan grup masuk untuk Inbox agar Inbox CS tetap 1-on-1).
- Auto-join link undangan grup WhatsApp secara massal (hanya menargetkan grup yang **sudah di-join** akun WA).
- Teknik *spoofing* penipuan anti-deteksi (seperti simulasi *typing* palsu atau rotasi banyak akun untuk menghindari larangan WhatsApp).
- Akses untuk role `admin` — seluruh fitur Pacing & Forward Grup tetap **Owner-only**.
- Integrasi Official WhatsApp Cloud API Meta (berada di luar cakupan desain ini; dapat menjadi proyek terpisah).

### Anti-Goals (Kegagalan Mutlak)
- **TIDAK PERNAH** menjalankan Broadcast Kontak dan Forward Grup secara bersamaan pada satu nomor WhatsApp yang sama.
- **TIDAK PERNAH** mengeksekusi forward/broadcast pada akun yang `connection_status !== 'working'` atau `requires_manual_verification === true`.
- **TIDAK PERNAH** melakukan auto-retry untuk `WahaAmbiguousTimeoutException` (`$tries = 1`; wajib masuk `needs_review`).
- **TIDAK PERNAH** mengizinkan jadwal berulang tanpa batas tanggal berakhir (`end_date` wajib, maks 90 hari / 180 run per tugas).
- **TIDAK PERNAH** membiarkan `campaigns:tick` atau `forwarding:tick` memotong jeda istirahat batch sebelum `next_dispatch_at` tercapai.
- **TIDAK PERNAH** merusak kepatuhan `Opt-In`/`STOP` (R-05, R-08) pada domain `Campaigns` & `Contacts`.

---

## 3. Batasan Teknis (Constraints)

- **VPS 3,8 GB RAM (berbagi dengan Bot Telegram):** Tidak menambah container baru; antrean `worker-broadcast` (`--queue=broadcast --tries=1`) dipakai bersama untuk `ProcessCampaignNextRecipientJob` dan `ProcessGroupForwardNextDeliveryJob`.
- **PostgreSQL 16:** Tidak menggunakan `FOR UPDATE` bersama fungsi agregat; klaim antrean memakai `FOR UPDATE SKIP LOCKED` pada PostgreSQL.
- **WAHA Core Engine `GOWS` (`devlikeapro/waha:gows`):**
  - `GET /api/{session}/groups?exclude=participants&limit=200&offset=0`
  - `POST /api/forwardMessage` dengan payload `{ session, chatId, messageId }`
  - `GET /api/{session}/chats/{chatId}/messages?limit=20&downloadMedia=false`
  - Catatan WAHA: `source_provider_message_id` harus berasal dari sesi WAHA yang **sama** dengan nomor pengirim (`whatsapp_account_id`).
- **ISP Gateway:** Endpoint grup & forward WAHA ditempatkan pada interface terpisah (`WahaGroupGatewayInterface`) yang diimplementasikan `WahaHttpClient` agar 12+ fake `WahaGatewayInterface` pada test eksisting tidak pecah.

---

## 4. Pendekatan yang Dipertimbangkan & Dipilih (Approaches)

| Pendekatan | Ringkasan | Trade-off | Status |
| --- | --- | --- | --- |
| **A. Domain Terpisah `GroupForwarding` + Mesin Pacing Bersama** | Modul terpisah (`whatsapp_groups`, `group_forward_jobs`, `group_forward_runs`, `group_forward_deliveries`) + 1 `OutboundPacingService` bersama untuk Broadcast Kontak & Forward Grup. | Isolasi bersih dari kepatuhan `Opt-In`/`STOP` kontak pribadi, mendukung preset/label grup, kuota & lock gabungan 100% akurat per nomor WA. Menambah 4 tabel ringan. | **Dipilih oleh Pemilik** |
| **B. Menggabungkan Forward Grup ke Tabel `campaigns`** | Memperluas `campaigns` & `campaign_recipients` agar `contact_id` nullable dan menampung `@g.us`. | Lebih sedikit tabel, namun berisiko tinggi mencampur aturan consent/opt-out kontak pribadi dengan grup dan merusak banyak query/test eksisting. | Ditolak |
| **C. Domain Terpisah Tanpa Cache/Preset Grup di DB** | Selalu tarik daftar grup live dari WAHA tanpa tabel `whatsapp_groups`. | Migrasi sedikit lebih ringkas, namun tidak nyaman dipakai rutin (harus centang ulang puluhan grup tiap kali menjadwalkan). | Ditolak |

---

## 5. Rancangan Teknis Detail

### 5.1 Tahap 1 — Mesin Pacing 5 Lapis Bersama (`app/Domains/Outbound/`)

#### A. Perubahan Skema Database (Tahap 1)

1. **Tabel `whatsapp_accounts` (kolom baru + update default):**
   - `broadcast_delay_min_sec` (existing, default baru: `30`, validasi min `15`, max `300`)
   - `broadcast_delay_max_sec` (existing, default baru: `60`, validasi `>= min`, max `600`)
   - `broadcast_batch_size` (`unsignedSmallInteger`, default `15`, validasi `5..50`)
   - `broadcast_batch_cooldown_min_sec` (`unsignedSmallInteger`, default `600` [10 menit], validasi `180..3600`)
   - `broadcast_batch_cooldown_max_sec` (`unsignedSmallInteger`, default `900` [15 menit], validasi `>= min`, max `7200`)
   - `broadcast_hourly_limit` (`unsignedSmallInteger`, default `30`, validasi `5..120`)
   - `broadcast_daily_limit` (`unsignedSmallInteger`, default `100`, validasi `10..500`, `>= hourly_limit`)
   - `broadcast_window_start` (`string(8)`, default `'08:00:00'`)
   - `broadcast_window_end` (`string(8)`, default `'20:30:00'`)
   - `broadcast_circuit_breaker_threshold` (`unsignedTinyInteger`, default `3`, validasi `2..10`)

   *(Preset UI cepat saat mengedit pengaturan akun: **Pemulihan / Super Aman** = `45-90s`, batch `10`, istirahat `15-20m`, `20/jam`, `50/hari`, `08:00-20:00`; **Normal** = `30-60s`, batch `15`, istirahat `10-15m`, `30/jam`, `100/hari`, `08:00-20:30`.)*

2. **Tabel `campaigns` (kolom baru):**
   - `next_dispatch_at` (`timestampTz`, nullable, indexed) — waktu paling awal worker boleh mengirim penerima berikutnya (untuk jeda batch, kuota jam, kuota harian, dan quiet hours).
   - `pacing_status_note` (`string(255)`, nullable) — penjelasan human-readable untuk UI (mis. *"Istirahat batch hingga 14:22 WIB"*, *"Kuota harian tercapai — lanjut otomatis besok 08:00 WIB"*).
   - `batch_sent_count` (`unsignedSmallInteger`, default `0`)
   - `consecutive_failures` (`unsignedTinyInteger`, default `0`)
   - `circuit_breaker_reset_at` (`timestampTz`, nullable) — di-set saat Owner klik **Resume** agar evaluasi rasio gagal `> 15%` hanya menghitung pengiriman setelah resume (mencegah loop auto-pause tak berujung).
   - `append_opt_out_footer` (`boolean`, default `true`)

#### B. Layanan Bersama `OutboundPacingService` (`app/Domains/Outbound/Services/OutboundPacingService.php`)

Digunakan oleh **kedua** worker (`ProcessCampaignNextRecipientJob` dan `ProcessGroupForwardNextDeliveryJob`):

1. **`evaluateBeforeSend(WhatsappAccount $account, int $consecutiveFailures, int $totalProcessedSinceReset, int $totalFailedSinceReset, CarbonImmutable $nowUtc): PacingPreCheckDecision`**
   Urutan evaluasi:
   - **Cek Circuit Breaker (Manual `PAUSE` — butuh pengecekan Owner):**
     - Yang dihitung sebagai kegagalan breaker: `failed` (error kirim WAHA) dan `needs_review` (ambiguous timeout). Item `skipped` (`opted_out_before_send`, `group_admin_only` HTTP 403) **tidak** dihitung ke `$consecutiveFailures`, `$totalProcessedSinceReset`, maupun `$totalFailedSinceReset` sehingga grup *read-only* tidak menghentikan run.
     - Jika `$consecutiveFailures >= $account->broadcast_circuit_breaker_threshold` → kembalikan `PAUSE('circuit_breaker_consecutive_errors', 'Otomatis dijeda: terjadi error pengiriman beruntun.')`.
     - Jika `$totalProcessedSinceReset >= 20` dan `($totalFailedSinceReset / $totalProcessedSinceReset) > 0.15` → kembalikan `PAUSE('circuit_breaker_high_failure_rate', 'Otomatis dijeda: tingkat kegagalan melebihi 15%.')`.
     - Saat Owner menekan **Resume**, sistem mereset `consecutive_failures = 0` dan menyetel `circuit_breaker_reset_at = now('UTC')`.
   - **Cek Jam Kirim Wajar WIB (`broadcast_window_start` s/d `broadcast_window_end`):**
     - Konversi `$nowUtc` ke `$account->timezone` (`Asia/Jakarta`).
     - Jika di luar rentang → kembalikan `DEFER($nextWindowOpenUtc, 'Menunggu jam kirim WIB berikutnya.')`.
   - **Cek Kuota Harian Gabungan (`broadcast_daily_limit`):**
     - Hitung total item terkirim sejak pukul `00:00:00` hari ini (WIB) untuk `$account->id` dari **gabungan** `campaign_recipients` (`submitted_at >= startOfDayWibUtc`) **+** `group_forward_deliveries` (`submitted_at >= startOfDayWibUtc`, bila tabel sudah ada).
     - Jika `>= $account->broadcast_daily_limit` → kembalikan `DEFER($tomorrowWindowStartUtc, 'Kuota harian tercapai — lanjut otomatis besok pukul ' . $windowStartWib . ' WIB.')` *(keputusan default arsitek: auto-lanjut besok pagi WIB selama belum melewati `expires_at`, agar kampanye multi-hari tidak perlu di-resume manual tiap pagi)*.
   - **Cek Kuota Per Jam Gabungan (`broadcast_hourly_limit`):**
     - Hitung total item terkirim dalam 60 menit terakhir (`submitted_at >= $nowUtc->subHour()`) dari gabungan kedua tabel untuk `$account->id`, serta ambil timestamp `submitted_at` paling awal di jendela 60 menit tersebut.
     - Jika `>= $account->broadcast_hourly_limit` → jadwalkan `$unlockAt = $oldestInWindow->addHour()->addSeconds(10)` dan kembalikan `DEFER($unlockAt, 'Kuota per jam tercapai; menunggu slot jam berikutnya.')`.
   - Jika seluruh guard lolos → kembalikan `ALLOW`.

2. **`computePostSendDelay(WhatsappAccount $account, int $newBatchSentCount, bool $isMedia, CarbonImmutable $nowUtc): PostSendPacingPlan`**
   - Jika `$newBatchSentCount >= $account->broadcast_batch_size`:
     - Reset `nextBatchSentCount = 0`.
     - Hitung jeda istirahat acak `random_int($account->broadcast_batch_cooldown_min_sec, $account->broadcast_batch_cooldown_max_sec)`.
     - Kembalikan `nextDispatchAt = $nowUtc->addSeconds($cooldownSec)`, `isBatchCooldown = true`, dan `statusNote = "Istirahat batch — lanjut pukul {$wibTime} WIB"`.
   - Jika belum mencapai ukuran batch:
     - Hitung **triangular jitter**: `intdiv(random_int($min, $max) + random_int($min, $max), 2)` + (`$isMedia ? random_int(5, 10) : 0`).
     - Kembalikan `nextDispatchAt = $nowUtc->addSeconds($delaySec)`, `nextBatchSentCount = $newBatchSentCount`, `isBatchCooldown = false`, `statusNote = null`.

3. **Dispatch & Orchestrator Harmonization (`OutboundSlotArbiter`):**
   - Worker hanya men-dispatch job lanjutan langsung via `delay($delaySec)` bila `$delaySec <= 90` detik (micro-delay normal).
   - Untuk jeda panjang (`> 90` detik, seperti istirahat batch 10–15 menit, tunggu kuota jam, atau tunggu pagi WIB), worker **cukup menyimpan `next_dispatch_at` di PostgreSQL lalu berhenti** — kemudian tick per-menit akan membangunkan job tepat saat `next_dispatch_at <= now`! *(Tahan restart Redis/worker dan menghilangkan job delay jangka panjang di Redis.)*
   - `rekickStalledRunningCampaigns()` (dan pasangannya pada `GroupForwardOrchestratorService`) hanya membangunkan run bila `(next_dispatch_at IS NULL OR next_dispatch_at <= now)` DAN tidak ada aktivitas klaim dalam 120 detik terakhir setelah `next_dispatch_at`.
   - **Eksklusivitas & Arbitrasi Per Akun:** Satu `OutboundSlotArbiter` (di dalam lock baris `whatsapp_accounts`) memastikan hanya tepat **1** pekerjaan `running` (`Campaign` ATAU `GroupForwardRun`) per `whatsapp_account_id` pada satu waktu, dan kedua worker memakai kunci Redis yang sama (`lock:broadcast_session:{account_id}`). Ketika slot terbuka dan keduanya punya antrean `queued`, promosi memakai **FIFO berdasarkan waktu jatuh tempo paling awal** (`scheduled_at ?? confirmed_at`), dengan `GroupForwardRun` diprioritaskan jika waktunya seri (karena `expires_at` 24 jam lebih singkat).

#### C. Peningkatan Kualitas Audiens & Konten Broadcast Kontak (Tahap 1)
- **Filter Audiens tambahan di `CampaignLifecycleService::resolveEligibleAudience`:**
  - `warm_days` (opsional, integer `1..365`): hanya sertakan kontak dengan `last_inbound_at >= now - warm_days`.
  - `frequency_cap_days` (opsional, default `7`, `0` untuk matikan): lewati kontak yang sudah memiliki `campaign_recipients` dengan status `submitted`/`confirmed` dari akun yang sama dalam `X` hari terakhir.
- **Personalisasi & Footer Opt-Out saat Kirim:**
  - Mengganti `{nama}` (case-insensitive) pada `body_snapshot` dengan nama depan / `display_name` kontak (atau `'Kak'` jika kosong).
  - Jika `append_opt_out_footer === true` dan teks belum memuat kata `STOP`, tambahkan secara halus di baris akhir: `\n\n_Balas STOP jika tidak ingin menerima info promo lagi._`.
- **Perpanjangan Default `expires_at`:** Default `expires_at` pada `confirm()` menjadi `72 jam` (3 hari) agar kampanye dengan kuota harian/istirahat batch tidak hangus di tengah jalan (tetap dapat diubah saat konfirmasi).

---

### 5.2 Tahap 2 — Domain `GroupForwarding` (`app/Domains/GroupForwarding/`)

#### A. Ekstensi WAHA Gateway (`app/Domains/Waha/`)

- **Interface baru:** `WahaGroupGatewayInterface` (bound ke `WahaHttpClient` di `AppServiceProvider`):
  - `listGroups(string $sessionName, int $limit = 200, int $offset = 0): array` → `GET /api/{session}/groups?exclude=participants&limit={limit}&offset={offset}` mengembalikan `list<WahaGroupEntry(string $groupJid, string $subject, bool $isAnnounce, ?int $participantCount)>`.
  - `forwardMessage(string $sessionName, string $chatId, string $messageId): WahaSendResult` → `POST /api/forwardMessage` (`{ session, chatId, messageId }`), menerapkan aturan **ambiguous timeout** (`ambiguousOnServerError: true`, persis seperti `sendText`/`sendImage`).
- **Peningkatan `WahaChatMessage`:** Menambahkan properti opsional `hasMedia: bool = false`, `mediaType: ?string = null`, `senderName: ?string = null` dengan nilai default agar backward-compatible 100% dengan seluruh kode & test eksisting.

#### B. Skema Database Baru (4 Tabel di Tahap 2)

1. **`whatsapp_groups`**
   - `id`, `whatsapp_account_id` (FK cascade), `group_jid` (`varchar(120)`, mis. `120363...@g.us`), `subject` (`varchar(255)`), `is_announce` (`boolean`, default `false` — menandakan grup hanya admin yang bisa kirim), `is_member` (`boolean`, default `true`), `tags` (`jsonb`, default `'[]'` — label preset seperti `["promo-utama", "reseller"]`), `last_synced_at` (`timestampTz`, nullable), `timestampsTz`.
   - `unique(whatsapp_account_id, group_jid)`.

2. **`group_forward_jobs`** (Definisi Tugas Forward & Konfigurasi Jadwal)
   - `id`, `whatsapp_account_id` (FK cascade), `name` (`varchar(160)`), `status` (`active` | `paused` | `completed` | `cancelled`),
   - `source_type` (`inbox` | `waha_chat`), `source_chat_id` (`varchar(120)`), `source_provider_message_id` (`varchar(255)`), `source_preview` (`text`, nullable), `source_has_media` (`boolean`, default `false`), `source_sender_label` (`varchar(160)`, nullable),
   - `target_group_jids` (`jsonb` — snapshot daftar `group_jid` tujuan yang valid saat dibuat),
   - `schedule_mode` (`now` | `multi_once` | `recurring`),
   - `recurrence_config` (`jsonb`, nullable — untuk `recurring`: `{ days_of_week: [1,3,5], times_wib: ["09:00", "19:00"], start_date: "2026-12-05", end_date: "2026-12-31" }`),
   - `created_by_user_id` (FK `users`, nullOnDelete), `timestampsTz`.

3. **`group_forward_runs`** (Setiap Slot Jadwal Eksekusi Konkret)
   - `id`, `group_forward_job_id` (FK cascade), `whatsapp_account_id` (FK cascade),
   - `scheduled_at` (`timestampTz`, nullable — null/sekarang untuk `now`), `expires_at` (`timestampTz`),
   - `status` (`scheduled` | `queued` | `running` | `paused` | `completed` | `completed_with_errors` | `cancelled` | `expired`),
   - `next_dispatch_at` (`timestampTz`, nullable, indexed), `pacing_status_note` (`varchar(255)`, nullable),
   - `batch_sent_count` (`unsignedSmallInteger`, default `0`), `consecutive_failures` (`unsignedTinyInteger`, default `0`), `circuit_breaker_reset_at` (`timestampTz`, nullable),
   - `paused_reason` (`varchar(100)`, nullable), `total_groups` (`unsignedInteger`, default `0`),
   - `started_at`, `finished_at` (`timestampTz`, nullable), `timestampsTz`.
   - Index: `(whatsapp_account_id, status, scheduled_at)`.

4. **`group_forward_deliveries`** (Log Per Grup dalam 1 Run)
   - `id`, `group_forward_run_id` (FK cascade), `whatsapp_account_id` (FK cascade),
   - `group_jid` (`varchar(120)`), `group_subject_snapshot` (`varchar(255)`),
   - `status` (`pending` | `processing` | `submitted` | `confirmed` | `failed` | `needs_review` | `paused` | `skipped`),
   - `provider_message_id` (`varchar(255)`, nullable, indexed), `ack_level` (`smallInteger`, nullable), `attempt_count` (`unsignedTinyInteger`, default `0`),
   - `claimed_at`, `submitted_at`, `confirmed_at` (`timestampTz`, nullable),
   - `skip_or_fail_reason` (`varchar(100)`, nullable), `last_error` (`text`, nullable), `timestampsTz`.
   - `unique(group_forward_run_id, group_jid)` dan index `(whatsapp_account_id, submitted_at)` (untuk perhitungan cepat kuota gabungan di `OutboundPacingService`!).

#### C. Aturan Multi-Jadwal, Materialisasi Lazy, & Pemulihan Run (`GroupForwardScheduleService`)

- **Mode 1 (`now`):** Membuat 1 `GroupForwardRun` berstatus `queued` dengan `expires_at = now + 24 jam`, langsung mematerialisasi `group_forward_deliveries` dan memicu promosi antrean bila sesi kosong.
- **Mode 2 (`multi_once`):** Menerima array `scheduled_slots_wib` (1 s/d 50 slot format `YYYY-MM-DD HH:mm` WIB, seluruhnya wajib di masa depan dan deduplikasi otomatis). Membuat 1 `GroupForwardRun` (`status = scheduled`) untuk setiap slot, dengan `expires_at = scheduled_at + 24 jam`.
- **Mode 3 (`recurring`):** Menerima `days_of_week` (`0..6`, min 1), `times_wib` (1 s/d 4 jam per hari format `HH:mm`), `start_date`, dan **`end_date` wajib** (maks rentang **90 hari** dan maks **180 total run** per tugas). Seluruh slot konkret langsung di-materialize menjadi baris `group_forward_runs` berstatus `scheduled` sehingga Owner dapat melihat seluruh kalender jadwal dan membatalkan/menjeda tanggal tertentu tanpa menghentikan jadwal lain!
- **Materialisasi Lazy `group_forward_deliveries`:** Baris `group_forward_deliveries` baru dibuat saat sebuah `GroupForwardRun` berpindah `scheduled` → `queued` (bukan 180 × N baris di awal). Saat materialisasi, sistem mengecek ulang tabel `whatsapp_groups` sehingga grup yang belakangan berubah menjadi `is_announce = true` atau `is_member = false` otomatis ditandai `skipped` (`group_admin_only` / `left_group`).
- **Jadwal Terlewat Saat Pause / Restore:** Jika Owner menjeda seluruh `GroupForwardJob` (atau terkena `app:post-restore-lock`) lalu menekan **Resume** beberapa jam kemudian, setiap `run` yang `scheduled_at`-nya sudah lewat `> 15 menit` otomatis ditandai `cancelled` (`missed_while_paused`) — **tidak** ditembak beruntun sekaligus (mencegah *catch-up burst*), sementara run masa depan kembali aktif `scheduled`.
- **ACK Webhook & Pemulihan Delivery:**
  - `InboundEventHandler::handleMessageAck()` turut memperbarui `group_forward_deliveries` (via index `provider_message_id`) dari `submitted` → `confirmed` (saat ACK `>= 2`) atau `failed` (saat ACK `< 0`).
  - Menyediakan tombol **Ulangi yang Gagal (`retry-failed`)** pada run berstatus `completed_with_errors` (hanya mengulang status `failed`, tidak pernah `needs_review`) serta aksi resolusi manual (`mark_sent` / `mark_failed` + catatan audit) untuk item `needs_review`.
- **Validasi Grup Read-Only:** Grup dengan `is_announce = true` dinonaktifkan pada UI seleksi; bila saat eksekusi WAHA tetap mengembalikan HTTP 403/forbidden karena status grup berubah di WhatsApp, delivery ditandai `skipped` (`group_admin_only`) dan **tidak** memicu *circuit breaker*.

#### D. Alur Eksekusi Worker & Orchestrator
- `ProcessGroupForwardNextDeliveryJob` (`$tries = 1`, queue `broadcast`):
  1. Akuisisi `Cache::lock("lock:broadcast_session:{$account->id}", 90)`.
  2. Cek `next_dispatch_at` (jika masih di masa depan → keluar diam-diam).
  3. Panggil `OutboundPacingService::evaluateBeforeSend(...)` → bila `PAUSE` langsung jeda run + deliveries `pending` → `paused`; bila `DEFER` simpan `next_dispatch_at` + `pacing_status_note` lalu keluar.
  4. Klaim 1 `group_forward_deliveries` berstatus `pending` (`FOR UPDATE SKIP LOCKED`), cek ulang akun `canSendOutbound()`.
  5. Panggil `WahaGroupGatewayInterface::forwardMessage($sessionName, $delivery->group_jid, $job->source_provider_message_id)`.
     - Sukses → status `submitted`, simpan `provider_message_id`, `submitted_at = now`, reset `consecutive_failures = 0`, naikkan `batch_sent_count`.
     - `WahaClientException` → status `failed`, naikkan `consecutive_failures`.
     - `WahaAmbiguousTimeoutException` → status `needs_review` (tidak pernah auto-retry), naikkan `consecutive_failures`.
  6. Panggil `OutboundPacingService::computePostSendDelay(...)`: simpan `next_dispatch_at`, `batch_sent_count`, `pacing_status_note`; bila delay `<= 90s` dispatch lanjut, bila `> 90s` biarkan `forwarding:tick` membangunkan saat waktunya tiba.
- `GroupForwardOrchestratorService` (`forwarding:tick` setiap menit di `routes/console.php`):
  - Sweep `processing > 90s` → `needs_review`, sweep `expires_at <= now` → `expired`, promosikan `scheduled` jatuh tempo → `queued`, promosikan `queued` → `running` (dengan syarat tidak ada `Campaign` maupun `GroupForwardRun` lain yang `running` pada akun yang sama!), dan bangunkan `running` yang `next_dispatch_at <= now`.
- `PostRestoreLockCommand`: ditambahkan blok untuk otomatis mengubah `group_forward_runs` berstatus `running`/`queued`/`scheduled` menjadi `paused` (`paused_reason = 'post_restore_safety_lock'`).

#### E. Routing & Antarmuka Pengguna (Owner-Only)
- **Pengaturan Pacing (Tahap 1):**
  - `PATCH /accounts/{account}/pacing` di `WhatsappAccountController` + modal/panel **Pengaturan Pacing & Kuota** di halaman **Nomor WA & QR** (`/accounts`) dengan 3 preset 1-klik.
  - Halaman **Detail Kampanye** (`/campaigns/{campaign}`) menampilkan banner live `pacing_status_note` & `next_dispatch_at` WIB + alasan `paused_reason` yang ramah bahasa Indonesia.
- **Forward Grup (Tahap 2 — menu baru `Forward Grup` di `AppLayout` khusus Owner):**
  - `GET /group-forwards` — daftar tugas forward + ringkasan jadwal aktif + panel manajemen & sinkronisasi **Daftar Grup WhatsApp** (dengan tombol *Sinkronkan Grup dari WAHA* & edit tag preset grup).
  - `POST /group-forwards/sync-groups` — sinkronisasi grup WAHA ke `whatsapp_groups`.
  - `PATCH /group-forwards/groups/{group}/tags` — simpan tag preset grup.
  - `GET /group-forwards/source-chats` — daftar chat/grup sumber terbaru dari WAHA + Inbox.
  - `GET /group-forwards/source-messages` — ambil 20 pesan terakhir (dari Inbox DB atau live WAHA) untuk dipilih sebagai sumber forward.
  - `GET /group-forwards/create` & `POST /group-forwards` — wizard 4 langkah (Sumber Pesan → Grup Tujuan → Jadwal [Sekarang / Multi-Slot / Berulang] → Pratinjau & Konfirmasi).
  - `GET /group-forwards/{job}` — halaman detail seluruh `Runs` & log pengiriman per grup, lengkap dengan tombol *Jeda*, *Lanjutkan*, *Batalkan* per run maupun seluruh tugas, *Ulangi yang Gagal* (`retry-failed`), serta resolusi manual untuk item `needs_review`.

---

## 6. Yang Diserahkan ke Implementor (Left to the Builder)

- Penamaan kelas DTO internal dan detail komponen UI React (`resources/js/pages/GroupForwards/*.tsx`, `resources/js/components/PacingSettingsModal.tsx`).
- Pemetaan pesan error ramah pengguna Bahasa Indonesia untuk setiap kode `paused_reason` dan `skip_or_fail_reason`.
- Urutan batch query optimal pada `OutboundPacingService` dan penyusunan unit/feature test komprehensif pada kedua tahap.

---

## 7. Strategi Pengiriman Bertahap & Verifikasi

Proyek ini dieksekusi dalam **2 tahap berurutan** (masing-masing di branch fitur terpisah, diverifikasi penuh, lalu di-merge ke `main`):
1. **Tahap 1 (`feat/safe-broadcast-pacing`):** Migrasi pacing & `OutboundPacingService` + upgrade `ProcessCampaignNextRecipientJob`, `CampaignOrchestratorService`, `CampaignLifecycleService`, serta UI Pengaturan Pacing & Filter Warm Audience.
   - Verifikasi: unit test `OutboundPacingService` (triangular jitter, batch cooldown, hourly/daily cap, quiet hours WIB, circuit breaker), feature test `next_dispatch_at` anti-premature-rekick, personalisasi `{nama}`, frequency cap, plus seluruh 169+ test eksisting hijau.
2. **Tahap 2 (`feat/group-forwarding`):** `WahaGroupGatewayInterface` + 4 tabel `GroupForwarding` + `GroupForwardScheduleService` + `ProcessGroupForwardNextDeliveryJob` + `GroupForwardOrchestratorService` + `PostRestoreLockCommand` update + UI **Forward Grup**.
   - Verifikasi: unit test parser `listGroups` & `forwardMessage`, feature test multi-schedule (`now`, `multi_once`, `recurring` + batas 90 hari/180 run), eksklusivitas lock & kuota gabungan antara Broadcast Kontak dan Forward Grup, proteksi grup `is_announce`, RBAC Owner-only, dan `app:post-restore-lock`.
