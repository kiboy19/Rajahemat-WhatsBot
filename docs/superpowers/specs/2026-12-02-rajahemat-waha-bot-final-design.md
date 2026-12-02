# Dokumen Perencanaan Final & Spesifikasi Arsitektur: Bot WhatsApp Bisnis Rajahemat (Laravel + WAHA)

**Status dokumen:** Disetujui Pemilik — Acuan Final Implementasi  
**Tanggal:** 2 Desember 2026  
**Dokumen sumber:** `docs/Perencanaan-Bot-WhatsApp-Rajahemat-WAHA.md`  
**Target sistem:** Platform Multi-Nomor WhatsApp Bisnis Internal Rajahemat (v1 Production Pilot)

---

## 1. Ringkasan Eksekutif & Tujuan Bisnis

Rajahemat membutuhkan satu dashboard privat untuk mengelola beberapa nomor WhatsApp bisnis secara terpusat menggunakan konektor self-hosted **WAHA Core** (`devlikeapro/waha` versi `>= 2026.6.1`, di mana fitur multi-sesi, media, dan keamanan API telah menyatu penuh ke image Core). Setiap nomor beroperasi sebagai sesi WhatsApp independen dengan jam kerja, daftar hari libur, aturan keyword, katalog, dan menu bertingkat masing-masing, namun dikelola dari satu aplikasi **Laravel + React (Inertia.js)**.

### 1.1 Tujuan Utama (Goals)
1. **Isolasi Multi-Nomor yang Andal:** Menjalankan minimal 2 nomor bisnis secara paralel; gangguan pada satu sesi tidak memengaruhi sesi lainnya.
2. **Otomasi Layanan Pelanggan yang Deterministik:** Menjawab pesan pelanggan sesuai jadwal operasional WIB (`Asia/Jakarta`), hari libur, navigasi menu teks bertingkat, katalog sederhana, dan keyword tanpa duplikasi balasan atau loop pesan keluar.
3. **Kolaborasi Bot–Admin yang Aman:** Menyediakan inbox bersama berbasis hak akses per nomor dengan mekanisme pengambilalihan (*human takeover*) dan pengembalian ke bot yang bebas kondisi balap (*race condition*).
4. **Broadcast Terkendali & Patuh Opt-Out:** Mengirim promo teks atau satu gambar ber-caption (langsung atau terjadwal WIB) hanya kepada kontak berizin aktif, dengan pemeriksaan ulang izin sebelum kirim, proteksi duplikasi, pembatasan kecepatan (*pacing*), dan pencatatan status akurat per penerima.
5. **Kesiapan Operasional & Pemulihan:** Memiliki proteksi keamanan jaringan internal, verifikasi HMAC webhook, pencadangan basis data/media yang teruji, kunci verifikasi pasca-restore, serta jalur rekonsiliasi yang aman untuk kegagalan ambigu (*timeout*).

### 1.2 Bukan Tujuan Versi Pertama (Non-Goals)
- Multi-tenant untuk beberapa organisasi/perusahaan berbeda dalam satu instalasi (v1 khusus satu organisasi Rajahemat).
- Komponen interaktif WhatsApp (tombol/list native) sebelum stabilitas engine dan klien terbukti.
- Integrasi stok real-time, pembayaran, atau sistem manajemen pesanan (OMS).
- Jadwal broadcast berulang (*recurring*) dan analitik kampanye lintas periode.
- Penanganan chat grup, WhatsApp Channels, atau Status/Stories.
- Catatan internal tim (*internal notes*), template balasan admin (*canned responses*), atau analitik SLA respons.

### 1.3 Anti-Goals (Kondisi Kegagalan Kritis Meski Fitur Berjalan)
- **Bot membalas pesannya sendiri atau balasan admin** (*echo loop*) yang memicu spam dan pemblokiran akun.
- **Pesan promo terkirim ke pelanggan yang sudah `STOP`**, atau terkirim ganda karena dua worker memproses penerima yang sama, atau dikirim ulang membabi-buta saat terjadi timeout/crash worker.
- **Admin yang tidak ditugaskan bisa membaca atau membalas inbox nomor lain**, atau nomor pengirim salah saat membalas.
- **Broadcast melumpuhkan balasan layanan pelanggan** karena antrean tersumbat oleh ribuan pesan promo, atau membanjiri puncak daftar inbox admin sehingga chat pelanggan asli tenggelam.
- **Kebocoran rahasia operasional** (isi chat pelanggan, gambar QR, API key WAHA, secret HMAC) ke log aplikasi atau akses publik.
- **Pencemaran data lintas nomor** akibat pemilik tidak sengaja memindai QR memakai HP pribadi atau sesi hidup otomatis pasca-restore sebelum diverifikasi.

---

## 2. Evaluasi Pendekatan Arsitektur (Approaches & Trade-offs)

Prinsip arsitektur yang diterapkan adalah **pragmatis, tahan gagal pada batas kritis, dan bebas kompleksitas berlebih** (tidak membangun komponen infrastruktur tambahan sebelum kebutuhan terukur).

### 2.1 Struktur Aplikasi: Modular Monolith vs Separated SPA/Microservices
| Opsi | Kelebihan | Kekurangan | Keputusan |
| --- | --- | --- | --- |
| **A. Laravel Modular Monolith + Inertia.js (React)** *(Rekomendasi)* | Satu repositori, satu autentikasi session/CSRF, otorisasi server-side langsung lewat Laravel Policy, deployment sederhana, sangat cepat dibangun dan dirawat. | Frontend dan backend berada dalam satu deploy unit (ideal untuk aplikasi internal). | **Dipilih** (selaras dengan dokumen awal) |
| **B. Laravel API + React SPA Terpisah** | Pemisahan frontend/backend total. | Butuh manajemen token/CORS, duplikasi validasi/routing, pipeline build ganda tanpa manfaat bisnis nyata di v1. | Ditolak |

### 2.2 Pemilihan Engine WAHA: GOWS vs NOWEB vs WEBJS
| Engine | Karakteristik | Trade-off | Keputusan |
| --- | --- | --- | --- |
| **GOWS** *(Kandidat Utama)* | Berbasis Go + WebSocket langsung tanpa Chromium. Image ringan, RAM/CPU paling rendah, performa tinggi untuk multi-sesi. | Implementasi protokol tingkat rendah; perilaku `message.ack`, resolusi `@lid`, dan riwayat chat harus diuji di Tahap 1. | **Kandidat #1 untuk uji Tahap 1** |
| **NOWEB** *(Kandidat Cadangan)* | Berbasis Node.js/TypeScript WebSocket tanpa browser. Lebih hemat RAM dibanding WEBJS dan matang di ekosistem WAHA. | Sedikit lebih boros memori dibanding GOWS; beberapa perbedaan payload dibanding WEBJS. | **Kandidat #2 untuk uji Tahap 1** |
| **WEBJS** *(Fallback Kompatibilitas)* | Menjalankan Chromium/Puppeteer per sesi (menyerupai WhatsApp Web asli). | Konsumsi RAM/CPU tinggi saat multi-sesi; rentan OOM pada VPS kecil. | **Fallback hanya jika GOWS/NOWEB gagal uji Tahap 1** |

**Keputusan Arsitektur (Design Call):** Seluruh komunikasi ke WAHA dibungkus di balik `WahaGatewayInterface` dan `WahaPayloadNormalizer` agar perbedaan payload antar-engine tidak bocor ke domain Laravel. Tag image Docker (`devlikeapro/waha:<exact-tag>`) dan pilihan engine **dikunci permanen** setelah lulus benchmark 2 sesi pada Tahap 1.

### 2.3 Sinkronisasi Inbox Real-Time: Smart Polling vs WebSocket (Laravel Reverb)
| Opsi | Kelebihan | Kekurangan | Keputusan |
| --- | --- | --- | --- |
| **A. Inertia Smart Polling (3–5 detik saat tab aktif)** *(Rekomendasi v1)* | Nol daemon tambahan, nol konfigurasi WebSocket reverse proxy, kebal putus koneksi silent, sangat stabil untuk tim CS internal. | Latensi tampilan pesan baru 3–5 detik (sangat wajar untuk CS WhatsApp). | **Dipilih untuk v1** (diisolasi di hook `useInboxSync` agar mudah diganti ke Reverb di v2) |
| **B. Laravel Reverb / WebSocket** | Pembaruan sub-detik (*instant*). | Menambah service daemon, overhead memori, proxy upgrade headers, serta autentikasi channel sejak hari pertama. | Ditunda ke v2 bila admin serentak > 10 orang |

### 2.4 Penyimpanan Media: Local Private Disk vs S3/MinIO
| Opsi | Kelebihan | Kekurangan | Keputusan |
| --- | --- | --- | --- |
| **A. Laravel Private Disk (Docker Persistent Volume) + Authorized Endpoint** *(Rekomendasi v1)* | Tanpa container MinIO tambahan, backup menyatu dengan strategi backup VPS, kontrol akses lewat Laravel Policy. | Cocok untuk deployment single-node VPS. | **Dipilih untuk v1** (tetap via abstraksi `Storage::disk('private_media')` sehingga migrasi ke S3 cukup ubah `.env`) |
| **B. Self-hosted MinIO / Managed S3** | Siap multi-server sejak awal. | Menambah konsumsi RAM dan beban operasi untuk skala 2+ nomor. | Opsional di v2 |

---

## 3. Arsitektur Sistem & Topologi Deployment

### 3.1 Diagram Arsitektur Tingkat Tinggi

```mermaid
flowchart LR
    WA[WhatsApp Network] <--> WAHA[WAHA Core Container<br/>Multi-Session Engine]

    subgraph InternalNet["Docker Internal Network (Tidak Terekspos Publik)"]
        WAHA -- "POST /internal/webhooks/waha<br/>(HMAC-SHA512 Raw Body)" --> App[Laravel Web / PHP-FPM + Nginx]
        App -- "REST API + X-Api-Key" --> WAHA
        App <--> PG[(PostgreSQL 16)]
        App <--> Redis[(Redis 7<br/>Queue + Atomic Locks)]
        WorkerHigh[Worker Pool A: inbound, admin<br/>Auto-Reply & Balasan Admin] <--> PG
        WorkerHigh <--> Redis
        WorkerHigh -- "REST API" --> WAHA
        WorkerCamp[Worker Pool B: broadcast<br/>Self-Chaining Campaign Pacing] <--> PG
        WorkerCamp <--> Redis
        WorkerCamp -- "REST API" --> WAHA
        Scheduler[Laravel Scheduler<br/>Setiap Menit: Dispatch + Sweeper] <--> PG
        Scheduler --> Redis
        Media[(Private Media Volume)] <--> App
        Media <--> WorkerHigh
        Media <--> WorkerCamp
    end

    Proxy[Reverse Proxy HTTPS<br/>Caddy / Nginx + TLS] <--> App
    Owner[Pemilik / Admin Browser] -- "HTTPS Only" --> Proxy
```

### 3.2 Batas Keamanan & Isolasi Antrean (Trust Boundaries)
1. **Zona Publik (HTTPS saja):** Hanya Reverse Proxy (port `443`, redirect `80 -> 443`) terbuka ke internet. Reverse proxy memblokir path `/internal/*` dari trafik publik (`403`/`404`).
2. **Zona Internal Docker (`backend_internal`):** WAHA (`3000`), PostgreSQL (`5432`), Redis (`6379`), dan `/internal/webhooks/waha` hanya dapat diakses antar-container internal.
3. **Isolasi Worker & Prioritas Antrean:**
   - **Worker Pool A (`inbound`, `admin`):** Memproses webhook masuk, pembaruan inbox, `STOP` opt-out, evaluasi auto-reply, dan balasan manual admin.
   - **Worker Pool B (`broadcast`):** Terisolasi khusus untuk pengiriman kampanye dengan *concurrency* 1 penerima aktif per nomor + jeda acak. Kampanye tidak pernah memperlambat balasan pelanggan maupun admin.
4. **Aliran Media Privat:**
   - Upload gambar kampanye (serta unduhan media masuk pelanggan) divalidasi MIME aktual (`image/jpeg`, `image/png`, `image/webp`; ditambah `application/pdf` untuk lampiran masuk) dan ukuran maksimal `5 MB`, lalu disimpan di `private_media`.
   - Akses preview dashboard wajib melalui `GET /media/{mediaId}` yang dilindungi autentikasi + Laravel Policy.
   - Pengiriman media dari worker ke WAHA menggunakan payload base64/multipart atau *signed internal URL* berumur pendek (2 menit) pada jaringan internal Docker, disesuaikan hasil uji Tahap 1.

---

## 4. Desain Basis Data Final (PostgreSQL 16)

Seluruh timestamp disimpan dalam **UTC** (`timestamptz`). Evaluasi jam kerja/libur dan tampilan jadwal UI menggunakan **`Asia/Jakarta` (WIB)**.

### 4.1 Diagram Relasi Entitas Utama

```mermaid
erDiagram
    users ||--o{ whatsapp_account_user : assigned_to
    whatsapp_accounts ||--o{ whatsapp_account_user : has_admins
    whatsapp_accounts ||--o{ account_config_snapshots : publishes
    whatsapp_accounts ||--o{ business_hours : edits_draft_schedule
    whatsapp_accounts ||--o{ holidays : edits_draft_holidays
    whatsapp_accounts ||--o{ menu_nodes : edits_draft_menus
    whatsapp_accounts ||--o{ keyword_rules : edits_draft_keywords
    whatsapp_accounts ||--o{ catalog_items : owns_products
    whatsapp_accounts ||--o{ contacts : owns_contacts
    whatsapp_accounts ||--o{ conversations : has_conversations
    whatsapp_accounts ||--o{ campaigns : sends_campaigns
    contacts ||--o{ contact_consents : has_consent
    contact_consents ||--o{ consent_histories : logs_changes
    contacts ||--o{ conversations : participates
    conversations ||--o{ messages : contains
    campaigns ||--o{ campaign_recipients : targets
    contacts ||--o{ campaign_recipients : receives
```

### 4.2 Spesifikasi Tabel, Kolom Kritis, dan Constraint

| Grup | Tabel | Kolom Utama & Constraint Kunci |
| --- | --- | --- |
| **1. Pengguna & Akses** | `users` | `id`, `name`, `email` (UNIQUE), `password`, `role` (`owner` \| `admin`), `is_active`, `timestamps`. |
| | `whatsapp_account_user` | `whatsapp_account_id`, `user_id`, `created_at` — **PK/UNIQUE `(whatsapp_account_id, user_id)`**. `owner` otomatis berwenang atas semua nomor; `admin` hanya nomor di pivot ini. |
| **2. Akun WhatsApp & Snapshot Konfigurasi** | `whatsapp_accounts` | `id`, `label`, `waha_session_name` (UNIQUE slug, mis. `rajahemat_cs_1`), `expected_phone_e164` (nullable), `connected_phone_e164` (nullable), `connected_wa_id` (nullable), `connection_status` (`disconnected` \| `starting` \| `scan_qr` \| `working` \| `identity_mismatch` \| `failed`), `requires_manual_verification` (boolean default `true` untuk akun baru/pasca-restore — memblokir seluruh kiriman keluar sampai pemilik mengonfirmasi identitas nomor), `timezone` (default `'Asia/Jakarta'`), `closed_message_template`, `fallback_message_template`, `admin_handoff_message`, `stale_message_minutes` (default `15`), `fallback_repeat_limit` (default `2`), `broadcast_delay_min_sec` (default `4`), `broadcast_delay_max_sec` (default `12`), `active_config_snapshot_id` (nullable FK ke `account_config_snapshots`), `last_seen_at`, `timestamps`. |
| | `account_config_snapshots` | `id`, `whatsapp_account_id`, `version` (integer, **UNIQUE `(whatsapp_account_id, version)`**), `payload_json` (`JSONB` imutabel berisi jadwal, hari libur, pohon menu, aturan keyword, dan template pesan yang telah lolos validasi), `published_by_user_id`, `published_at`. **Mesin auto-reply runtime hanya membaca snapshot aktif ini**, sehingga pengeditan draf di dashboard tidak pernah merusak layanan live! |
| **3. Draf Operasional & Libur** | `business_hours` | `id`, `whatsapp_account_id`, `day_of_week` (`0..6`, Minggu..Sabtu), `start_time` (`TIME`, inklusif), `end_time` (`TIME`, eksklusif), `is_active`. Mendukung multi-rentang per hari (shift lintas tengah malam dipecah menjadi dua rentang pada hari berurutan). |
| | `holidays` | `id`, `whatsapp_account_id`, `holiday_date` (`DATE`), `name`, `custom_message`, `reopen_date` (`DATE`, nullable), `reopen_note` (nullable), `is_active` — **UNIQUE `(whatsapp_account_id, holiday_date)`**. |
| **4. Draf Menu, Keyword & Katalog Live** | `menu_nodes` | `id`, `whatsapp_account_id`, `parent_id` (nullable FK self), `option_key` (mis. `'1'`, `'2'`; null untuk root), `title`, `body_template`, `action_type` (`submenu` \| `show_catalog_category` \| `show_catalog_item` \| `static_reply` \| `handoff_admin`), `target_catalog_item_id` (nullable), `target_category` (nullable), `sort_order`, `is_root` (boolean), `is_active` (boolean) — Partial UNIQUE satu `is_root=true` aktif per akun, dan UNIQUE `(whatsapp_account_id, parent_id, option_key)` untuk node aktif. |
| | `keyword_rules` | `id`, `whatsapp_account_id`, `normalized_keyword` (lowercase, trimmed, spasi tunggal), `match_type` (`exact` default v1 \| `contains` opsional), `priority` (integer, kecil = prioritas lebih tinggi), `action_type` (`static_reply` \| `open_menu_node` \| `show_catalog_item` \| `show_catalog_category` \| `handoff_admin`), `response_text` (nullable), `target_menu_node_id` (nullable), `target_catalog_item_id` (nullable), `target_category` (nullable), `is_active` — UNIQUE `(whatsapp_account_id, normalized_keyword, match_type)` untuk rule aktif. |
| | `catalog_items` | `id`, `whatsapp_account_id`, `category`, `name`, `short_description`, `product_url` (nullable, validasi `http/https`), `sort_order`, `is_active`, `timestamps`. *(Design Call: Katalog bersifat live — menonaktifkan produk langsung menyembunyikannya dari jawaban bot tanpa perlu publish ulang seluruh bot, sesuai FR-10).* |
| **5. Kontak & Persetujuan** | `contacts` | `id`, `whatsapp_account_id`, `external_chat_id` (ID chat utama yang WAHA gunakan pada sesi tersebut), `external_lid` (nullable, index `(whatsapp_account_id, external_lid)`), `phone_e164` (nullable), `identity_needs_review` (boolean default `false` bila `@lid` gagal diresolusi), `display_name` (nullable), `tags` (`JSONB` array string), `last_inbound_at`, `timestamps` — **UNIQUE `(whatsapp_account_id, external_chat_id)`** dan **Partial UNIQUE `(whatsapp_account_id, phone_e164) WHERE phone_e164 IS NOT NULL`**. |
| | `contact_consents` | `id`, `whatsapp_account_id`, `contact_id` (**UNIQUE `(whatsapp_account_id, contact_id)`**), `status` (`opted_in` \| `opted_out` \| `unknown`), `source` (`manual_dashboard` \| `csv_import` \| `inbound_opt_out` \| `customer_request`), `consented_at`, `revoked_at`, `updated_by_user_id` (nullable), `timestamps`. |
| | `consent_histories` | `id`, `contact_consent_id`, `previous_status`, `new_status`, `source`, `trigger_message_id` (nullable), `actor_user_id` (nullable), `note`, `created_at` (append-only, permanen). |
| **6. Percakapan & Pesan** | `conversations` | `id`, `whatsapp_account_id`, `contact_id` (**UNIQUE `(whatsapp_account_id, contact_id)`**), `mode` (`bot` \| `admin`), `mode_version` (integer, naik tiap ganti mode), `assigned_admin_id` (nullable FK `users`), `current_menu_node_id` (nullable bigint — **tanpa hard FK cascade** agar aman jika node draf dihapus pasca-publish), `last_closed_notice_key` (nullable string), `consecutive_fallback_count` (smallint default `0`), `last_fallback_at`, `last_message_at` (diperbarui hanya oleh chat pelanggan/bot/admin — **tidak** dibump oleh broadcast agar inbox tidak tenggelam), `last_message_preview`, `unread_count` (integer default `0`), `timestamps`. |
| | `messages` | `id`, `conversation_id`, `whatsapp_account_id`, `direction` (`inbound` \| `outbound`), `sender_type` (`customer` \| `bot` \| `admin` \| `campaign` \| `system_external`), `sender_user_id` (nullable), `campaign_recipient_id` (nullable), `body` (text nullable), `media_asset_id` (nullable FK `media_assets`), `media_placeholder` (nullable string untuk video/audio/sticker yang tidak diunduh), `provider_message_id` (nullable), `delivery_status` (`pending` \| `submitted` \| `server_ack` \| `delivered` \| `read` \| `failed` \| `needs_review` \| `cancelled`), `ack_level` (smallint nullable), `provider_timestamp` (`timestamptz`), `error_code` (nullable), `error_message` (nullable), `created_at` — **Partial UNIQUE `(whatsapp_account_id, provider_message_id) WHERE provider_message_id IS NOT NULL`**. |
| **7. Media** | `media_assets` | `id`, `disk` (`private_media`), `storage_path`, `original_filename`, `mime_type`, `size_bytes`, `sha256_hash`, `uploaded_by_user_id` (nullable untuk media masuk pelanggan), `expires_at` (nullable), `created_at`. |
| **8. Kampanye & Penerima** | `campaigns` | `id`, `whatsapp_account_id`, `name`, `status` (`draft` \| `scheduled` \| `queued` \| `running` \| `paused` \| `completed` \| `completed_with_errors` \| `cancelled` \| `expired`), `content_type` (`text` \| `image`), `body_snapshot` (text), `media_asset_id` (nullable), `content_fingerprint` (char 64, SHA-256 teks/caption + media hash untuk rekonsiliasi `needs_review`), `audience_filter_snapshot` (`JSONB`), `scheduled_at` (`timestamptz` UTC, nullable untuk kirim langsung), `expires_at` (`timestamptz` UTC, wajib saat konfirmasi), `confirmed_at`, `started_at`, `finished_at`, `created_by_user_id`, `confirmed_by_user_id`, `paused_reason` (nullable), `total_recipients`, `timestamps`. |
| | `campaign_recipients` | `id`, `campaign_id`, `contact_id` (**UNIQUE `(campaign_id, contact_id)`**), `target_chat_id_snapshot`, `status` (`pending` \| `paused` \| `processing` \| `submitted` \| `confirmed` \| `failed` \| `needs_review` \| `skipped_or_cancelled`), `skip_or_fail_reason` (nullable), `provider_message_id` (nullable), `ack_level` (smallint nullable), `attempt_count` (smallint default `0`), `claimed_at`, `submitted_at`, `confirmed_at`, `last_error` (text nullable), `timestamps` — Index pada `(campaign_id, status)`, `(status, claimed_at)` (untuk sweeper stuck job), dan `(provider_message_id)`. |
| **9. Webhook & Audit** | `webhook_events` | `id`, `whatsapp_account_id` (nullable), `waha_session_name`, `event_type`, `dedup_key` (UNIQUE), `payload_meta` (`JSONB` non-sensitif), `processing_status` (`received` \| `processed` \| `ignored` \| `ignored_identity_mismatch` \| `deferred_ack` \| `failed`), `received_at`, `processed_at`, `error_message`. |
| | `audit_logs` | `id`, `actor_user_id` (nullable), `whatsapp_account_id` (nullable), `action`, `subject_type`, `subject_id`, `metadata` (`JSONB` bebas isi chat/rahasia), `ip_address`, `created_at`. |

---

## 5. Spesifikasi Detail Alur Kerja, Mesin Aturan & Ketahanan

### 5.1 Verifikasi Sesi, Identitas Nomor & Kunci Pasca-Restore
1. **Onboarding & Verifikasi Identitas (FR-01):**
   - Pemilik dapat mengisi `expected_phone_e164` saat membuat akun (verifikasi otomatis saat QR dipindai) atau membiarkannya kosong hingga pindai QR pertama.
   - Saat akun baru pertama kali mencapai `WORKING`, jika `expected_phone_e164` kosong, akun tetap dalam `requires_manual_verification = true` hingga pemilik meninjau nomor tersambung (`connected_phone_e164`) dan menekan **"Konfirmasi & Aktifkan Nomor"** (yang mengunci `expected_phone_e164`).
   - Jika saat tersambung `connected_phone_e164 !== expected_phone_e164`:
     - Status akun langsung diubah ke **`identity_mismatch`**.
     - Laravel otomatis memanggil WAHA `POST /api/sessions/{session}/stop` untuk memutus sesi keliru tersebut.
     - **Baik pengiriman keluar MAUPUN penyimpanan webhook masuk diblokir** (event masuk ditandai `ignored_identity_mismatch`) sehingga chat pribadi dari HP yang salah pindai tidak pernah mencemari inbox bisnis.
2. **Kunci Pasca-Restore Database:**
   - Prosedur pemulihan resmi menjalankan command `php artisan app:post-restore-lock` segera setelah `pg_restore`, yang menyetel `requires_manual_verification = true` pada seluruh akun.
   - Pekerjaan sinkronisasi kesehatan 5-menitan dari WAHA tetap memperbarui `last_seen_at` & `connected_phone_e164` untuk visibilitas, tetapi **tidak boleh** menghapus `requires_manual_verification` secara otomatis — hanya pemilik yang dapat mengaktifkan kembali tiap nomor setelah verifikasi.

### 5.2 Penerimaan Webhook, Resolusi `@lid`, & Penanganan Race Condition

```mermaid
sequenceDiagram
    participant WAHA
    participant Web as Laravel Webhook Endpoint
    participant PG as PostgreSQL
    participant Q as Worker Pool A (inbound)
    participant Redis

    WAHA->>Web: POST /internal/webhooks/waha (Raw JSON + HMAC Header)
    Web->>Web: 1. Verifikasi HMAC-SHA512 (timing-safe) atas raw body
    Web->>PG: 2. INSERT webhook_events ON CONFLICT (dedup_key) DO NOTHING
    alt Event Duplikat
        Web-->>WAHA: 200 OK (ignored duplicate)
    else Event Baru
        Web->>Redis: 3. Dispatch ProcessWahaEventJob (queue: inbound)
        Web-->>WAHA: 200 OK (accepted)
        Q->>PG: 4. Cek status akun (tolak bila identity_mismatch)
        Q->>WAHA: 5. Resolusi @lid -> phone_e164 (bila kontak @lid baru)
        Q->>Redis: 6. Acquire Lock lock:conv:{account_id}:{contact_id} (TTL 30s)
        Q->>PG: 7. Simpan pesan & evaluasi 7-tahap aturan (baca snapshot aktif)
        Q->>PG: 8. Re-check mode percakapan, sesi working, & !requires_manual_verification
        Q->>WAHA: 9. POST /api/sendText (jika layak)
        Q->>PG: 10. Upsert provider_message_id & status submitted
        Q->>Redis: 11. Release Lock
    end
```

**Penanganan Edge Case Kritis Webhook:**
1. **Resolusi Identitas `@lid` ↔ `phone_e164`:**
   - Jika webhook masuk membawa pengenal `@lid` yang belum tercatat pada `contacts`: worker memanggil API resolusi LID/kontak milik WAHA (diverifikasi pada Tahap 1) untuk memperoleh `phone_e164`.
   - Jika `phone_e164` sudah ada di `contacts` (mis. dari impor CSV/kontak opt-in sebelumnya), sistem **menautkan `external_lid` ke record `contacts` yang sama** — sehingga perintah `STOP` dari chat `@lid` langsung membatalkan status `opted_in` pada kontak yang tepat!
   - Jika WAHA gagal meresolusi `@lid`, kontak tetap dibuat dengan flag `identity_needs_review = true` (tampil di dashboard agar pemilik dapat menggabungkannya bila perlu), dan `STOP` tetap segera dicatat.
2. **Race Condition Webhook `fromMe` / `message.ack` Datang Lebih Cepat dari Respons HTTP WAHA:**
   - Pada engine WebSocket (`GOWS`/`NOWEB`), webhook `message.any` (`fromMe = true`) atau `message.ack` sering tiba di Laravel beberapa milidetik sebelum `POST /api/sendText|sendImage` mengembalikan `provider_message_id` ke worker.
   - **Solusi:**
     - Worker pengirim (bot/admin) menahan conversation lock saat mengirim & menulis `provider_message_id`.
     - Jika webhook `message.any` (`fromMe=true`) tetap sempat lebih dulu menyisipkan baris `messages` sebagai `system_external`, maka saat worker pengirim menyimpan `provider_message_id`, ia memakai **UPSERT** pada `(whatsapp_account_id, provider_message_id)` untuk memperbarui `sender_type` (`bot`/`admin`/`campaign`), `sender_user_id`, dan `campaign_recipient_id` secara bersih tanpa error UNIQUE constraint!
     - Jika webhook `message.ack` tiba sebelum `provider_message_id` ditemukan di `messages` maupun `campaign_recipients`, job menandai `webhook_events.processing_status = 'deferred_ack'` dan menjadwalkan ulang 1–2 kali dengan jeda 3 detik (maksimal 2 percobaan) agar ACK tidak pernah hilang diam-diam.
3. **Pencegahan Echo Loop & Filter Non-Layanan:**
   - Event `fromMe === true` **tidak pernah** masuk ke mesin auto-reply. Jika bukan pesan yang dikirim sistem (admin membalas langsung dari HP), ia disimpan di inbox sebagai `direction = outbound`, `sender_type = system_external`.
   - Abaikan otomatis chat grup (`@g.us`), status (`status@broadcast`), channel (`@newsletter`), reaction, dan protocol events.
4. **Media Masuk Pelanggan:**
   - Jika pelanggan mengirim gambar atau PDF (`<= 5 MB`, MIME `image/jpeg`, `image/png`, `image/webp`, `application/pdf`), worker mengunduhnya ke `private_media` dan menautkannya ke `messages.media_asset_id`.
   - Untuk media lain (video, voice note, stiker, atau file `> 5 MB`), simpan ringkasan di `messages.media_placeholder` (mis. `[Media: voice note tidak diunduh]`) agar webhook tetap sukses dan inbox informatif.

### 5.3 Mesin Evaluasi Auto-Reply (7 Tahap Berurutan)

Seluruh evaluasi membaca **`account_config_snapshots` aktif** (di-cache Redis per `snapshot_id`) di dalam lock percakapan `lock:conv:{account_id}:{contact_id}`. Jika akun belum memiliki snapshot terbit atau sedang `requires_manual_verification = true`, pesan hanya disimpan di inbox tanpa auto-reply (kecuali pencatatan opt-out `STOP`).

| Urutan | Tahap | Logika Eksekusi Exact |
| --- | --- | --- |
| **1** | **Kelayakan Pesan & Normalisasi** | Pastikan `direction = inbound`, chat pribadi, bukan duplikat, bukan `fromMe`. Ambil teks dari `body` (atau `caption` bila pesan berupa media ber-caption). Normalisasi: `trim`, kompres spasi berlebih menjadi 1 spasi, buat versi `lowercase`. |
| **2** | **Opt-Out Promosi (`STOP`)** | Jika teks normalisasi (tanda baca tepi dibuang) cocok dengan perintah berhenti (`stop`, `berhenti`, `unsub`, `unsubscribe`):<br>• Bila status consent saat ini bukan `opted_out`: ubah ke `opted_out`, tambah `consent_histories`, ubah seluruh `campaign_recipients` milik `(account_id, contact_id)` berstatus `pending`/`paused` menjadi `skipped_or_cancelled` (`reason: opted_out`), lalu kirim **1 konfirmasi singkat** (jika sesi `working` & `!requires_manual_verification`).<br>• Bila sudah `opted_out`: tidak perlu kirim konfirmasi ulang.<br>• **Berhenti di sini** (termasuk tetap berjalan meski pesan melewati batas stale!). |
| **3** | **Cek Pesan Basi (*Stale*) & Mode Admin** | • Jika `now_utc - provider_timestamp > stale_message_minutes` (default 15 menit): simpan di inbox, **berhenti**.<br>• Jika `conversations.mode === 'admin'`: simpan di inbox, tambah `unread_count`, **berhenti** (bot diam total). |
| **4** | **Hari Libur & Di Luar Jam Kerja (WIB)** | Konversi `now` ke `Asia/Jakarta`:<br>• Cek `holidays` aktif untuk tanggal hari ini (`Y-m-d`). Hari libur **mengalahkan** jadwal mingguan → `window_key = "holiday:{Y-m-d}"`, balasan = `custom_message` (+ info `reopen_date` bila tersedia).<br>• Jika bukan libur, cek `business_hours` aktif pada `day_of_week` hari ini (`start_time <= current_time < end_time`, mulai inklusif, tutup eksklusif). Jika di luar seluruh rentang buka → hitung **`window_key` dengan menelusuri mundur maksimal 7 hari ke timestamp akhir shift buka terakhir** (mis. `closed:2026-12-04T17:00+07:00`). Dengan anchor ini, penutupan lintas akhir pekan (Jumat 17:00 – Senin 09:00) dihitung **1 periode tutup yang sama**.<br>• Jika `conversations.last_closed_notice_key !== window_key`, kirim balasan tutup/libur dan simpan `last_closed_notice_key = window_key`. Jika sama, jangan kirim ulang. **Berhenti** (balasan layanan lain ditahan selama tutup). |
| **5** | **Navigasi Menu & Katalog** | Reset `last_closed_notice_key = null` karena sedang jam buka.<br>• **Media tanpa caption (teks kosong):** lewati pencocokan menu/keyword, lanjut langsung ke Tahap 7 (Fallback terkendali).<br>• **Perintah Global:**<br>  - `menu` / `utama`: set `current_menu_node_id = root_node.id`, reset `consecutive_fallback_count = 0`, kirim menu utama.<br>  - `kembali` / `0` (bila sedang di submenu ber-induk): set `current_menu_node_id = parent_id`, reset fallback counter, kirim menu induk.<br>  - `admin` / `cs` / `bantuan admin`: set `mode = 'admin'`, `mode_version++`, `current_menu_node_id = null`, kirim `admin_handoff_message`.<br>• **Pilihan Angka Submenu:** Cek apakah `current_menu_node_id` masih ada & aktif di snapshot terbaru. Jika hilang/nonaktif → reset ke `root_node` dan tampilkan menu utama. Jika input cocok `option_key` anak aktif:<br>  - `submenu` → pindahkan `current_menu_node_id` ke node anak tersebut, tampilkan daftar opsi anak.<br>  - `show_catalog_category` → render daftar teks rapi seluruh item aktif di `catalog_items` untuk kategori tersebut (nama, deskripsi singkat, tautan opsional) + footer navigasi (`0`/`KEMBALI`, `MENU`, `ADMIN`). **`current_menu_node_id` tetap di menu induk** agar pelanggan bisa langsung memilih angka saudara atau `0`.<br>  - `show_catalog_item` / `static_reply` → kirim detail item aktif (atau teks statis) + footer navigasi; **`current_menu_node_id` tetap di menu induk**.<br>  - `handoff_admin` → alihkan ke mode `admin` & kirim pesan handoff.<br>  - **Guard Katalog Kosong:** Jika item/kategori tidak memiliki item `is_active = true`, kirim pesan sopan ("Produk/kategori sedang tidak tersedia...") dan pertahankan `current_menu_node_id` di induk. |
| **6** | **Pencocokan Keyword** | Cocokkan teks normalisasi terhadap `keyword_rules` aktif pada snapshot, urut `priority ASC` (`exact` dievaluasi sebelum `contains` bila diaktifkan). Jika cocok → jalankan aksi target (balasan teks, detail/kategori katalog aktif, pindah ke node menu, atau handoff admin) dan reset `consecutive_fallback_count = 0`. |
| **7** | **Fallback Terkendali** | • Jika pelanggan mengetik angka keliru saat berada di menu aktif → kirim koreksi singkat + tampilkan ulang pilihan menu aktif.<br>• Jika teks bebas atau media tanpa caption tidak cocok apapun → kirim `fallback_message_template` (arahan ketik `MENU` atau `ADMIN`).<br>• **Anti-Spam Fallback:** Jika `last_fallback_at` masih dalam 30 menit terakhir, naikkan `consecutive_fallback_count` (jika tidak, reset ke `1`). Jika melebihi `fallback_repeat_limit` (default `2`), hentikan balasan fallback otomatis berikutnya hingga pelanggan mengirim perintah valid atau admin membalas. |

**Proteksi Race Condition Bot vs Admin:**
Tepat sebelum memanggil WAHA untuk mengirim balasan bot, worker membaca ulang `conversations.mode`, `whatsapp_accounts.connection_status`, dan `requires_manual_verification`. Jika mode telah berubah ke `admin` atau akun tidak siap kirim, pengiriman dibatalkan (`delivery_status = cancelled`).

### 5.4 Validasi & Publikasi Konfigurasi Per Nomor (FR-04)
Saat pemilik menekan **"Validasi & Terbitkan"**, `AccountConfigValidator` memeriksa draf nomor tersebut secara atomik:
1. **Jadwal:** Wajib memiliki **minimal 1 shift `business_hours` aktif** (mencegah kesalahan "tutup selamanya" & loop lookback); `start_time < end_time`; nol tumpang tindih (*overlap*) antar-shift aktif pada hari yang sama.
2. **Menu:** Tepat 1 `is_root = true` aktif; nol siklus `parent_id`; nol `option_key` ganda di bawah induk yang sama; seluruh node `show_catalog_item` menunjuk item katalog yang saat ini aktif.
3. **Keyword:** Nol duplikasi `(normalized_keyword, match_type)` aktif; keyword tidak menabrak perintah sistem wajib (`stop`, `berhenti`, `unsub`, `unsubscribe`, `menu`, `utama`, `kembali`, `admin`).
4. Jika lolos, sistem membuat baris baru di `account_config_snapshots` (`version++`), mengarahkan `whatsapp_accounts.active_config_snapshot_id` ke snapshot baru dalam satu transaksi, dan mencatat `audit_logs`.

### 5.5 Mesin Broadcast, State Machine & Orkestrasi Anti-Duplikasi

#### State Machine `campaigns.status`
```mermaid
stateDiagram-v2
    [*] --> draft
    draft --> scheduled : Konfirmasi (Jadwal WIB + expires_at)
    draft --> queued : Konfirmasi (Kirim Sekarang + expires_at)
    scheduled --> queued : Scheduler (scheduled_at <= now < expires_at)
    scheduled --> cancelled : Pemilik Batalkan
    scheduled --> expired : Scheduler (now >= expires_at)
    queued --> running : Akun Bebas (1 Kampanye Aktif / Nomor)
    queued --> paused : Pemilik Jeda / Sesi Putus
    queued --> cancelled : Pemilik Batalkan
    queued --> expired : Scheduler (now >= expires_at)
    running --> paused : Pemilik Jeda / Sesi Putus
    running --> cancelled : Pemilik Batalkan
    running --> expired : Scheduler (now >= expires_at)
    running --> completed : 0 pending/paused/processing & 0 failed/needs_review
    running --> completed_with_errors : 0 pending/paused/processing & ada failed/needs_review
    paused --> queued : Pemilik Lanjutkan (now < expires_at)
    paused --> cancelled : Pemilik Batalkan
    paused --> expired : Scheduler (now >= expires_at)
    completed --> completed_with_errors : Late message.ack ERROR tiba
    completed_with_errors --> queued : Pemilik Ulangi Penerima failed (set/cek expires_at)
```

#### State Machine `campaign_recipients.status`
```mermaid
stateDiagram-v2
    [*] --> pending : Konfirmasi Kampanye (Snapshot Imutabel)
    pending --> paused : Kampanye Dijeda / Sesi Putus
    paused --> pending : Kampanye Dilanjutkan (now < expires_at)
    paused --> skipped_or_cancelled : Opt-Out / Dibatalkan / Kedaluwarsa
    pending --> skipped_or_cancelled : Opt-Out / Dibatalkan / Kedaluwarsa
    pending --> processing : Worker Klaim Atomik (FOR UPDATE SKIP LOCKED)
    processing --> paused : Pre-Send Guard (Kampanye Dijeda / Sesi Putus)
    processing --> skipped_or_cancelled : Pre-Send Guard (Opt-Out / Batal / Kedaluwarsa)
    processing --> submitted : WAHA HTTP 2xx + provider_message_id
    processing --> failed : WAHA HTTP 4xx / Validasi Gagal (Pasti Belum Terkirim)
    processing --> needs_review : HTTP Timeout / Sweeper Worker Crash (> 90 detik)
    submitted --> confirmed : Webhook message.ack (ack >= 2: delivered/read)
    submitted --> failed : Webhook message.ack (ERROR / sendFailure)
    needs_review --> submitted : Rekonsiliasi Temukan Bukti Terkirim di WAHA
    needs_review --> confirmed : Pemilik Tandai Terkirim (Audit Note)
    needs_review --> pending : Pemilik Verifikasi Belum Terkirim & Ulangi (Audit Note)
    failed --> pending : Pemilik Pilih Ulangi Penerima Gagal
```

**Aturan Orkestrasi & Ketahanan Broadcast (Design Call):**
1. **Pola Eksekusi — *Self-Chaining Single-Recipient Job* (`$tries = 1`):**
   - Satu nomor WhatsApp menjalankan **maksimal 1 kampanye `running` sekaligus** (kampanye lain mengantre di status `queued` secara FIFO).
   - Job `ProcessCampaignNextRecipientJob($campaignId)` berjalan pada queue `broadcast` dengan **`$tries = 1`** (dilarang auto-retry!).
   - Langkah job:
     1. Ambil Redis lock non-blocking `lock:broadcast_session:{account_id}` (TTL 90 detik). Bila lock sedang dipegang worker lain, langsung keluar tenang tanpa error.
     2. Klaim 1 penerima atomik dengan `SELECT ... FROM campaign_recipients WHERE campaign_id = ? AND status = 'pending' ORDER BY id LIMIT 1 FOR UPDATE SKIP LOCKED`, ubah ke `processing`, catat `claimed_at = now()`, `attempt_count++`, lalu commit transaksi klaim.
     3. Jika tidak ada penerima `pending` tersisa → hitung ulang agregat kampanye (`completed` bila nol `failed`/`needs_review` & nol `paused`/`processing`, atau `completed_with_errors`), lepaskan lock, selesai.
     4. **Pre-Send Guard:** Baca ulang dari DB:
        - Jika kampanye `cancelled` atau `now >= expires_at` → ubah penerima ke `skipped_or_cancelled`.
        - Jika kampanye `paused` atau akun tidak `working` atau `requires_manual_verification = true` → kembalikan penerima ini ke **`paused`** (dapat dilanjutkan nanti!), ubah kampanye ke `paused` (`paused_reason = session_disconnected` bila sesi putus), lepaskan lock, berhenti.
        - Jika `contact_consents.status !== 'opted_in'` → ubah penerima ke `skipped_or_cancelled` (`reason: opted_out_before_send`), lanjut chain penerima berikutnya tanpa jeda panjang.
     5. Panggil WAHA (`connect_timeout = 5s`, `timeout = 25s`).
        - HTTP 2xx → simpan `provider_message_id`, ubah penerima ke `submitted`, serta catat pesan di tabel `messages` (`sender_type = 'campaign'`, **tanpa menaikkan `conversations.last_message_at` maupun `unread_count`** agar inbox admin tidak tenggelam!).
        - HTTP 4xx / kegagalan pra-kirim → ubah ke `failed` + catat penyebab.
        - Timeout / network reset → ubah ke **`needs_review`** (tanpa retry otomatis!).
     6. Lepaskan session lock, lalu jika kampanye masih `running`, dispatch `ProcessCampaignNextRecipientJob($campaignId)->delay(random_int($minDelay, $maxDelay))`.
2. **Scheduler Sweeper & Re-Kicker (Setiap Menit):**
   - **Stuck `processing` Sweeper:** Penerima berstatus `processing` dengan `claimed_at < now() - 90 seconds` (akibat crash/OOM worker) otomatis dipindahkan ke **`needs_review`** (`last_error = worker_crash_unknown_outcome`) — tidak pernah dikembalikan ke `pending` agar bebas kiriman ganda.
   - **Expiry Sweeper:** Kampanye yang melewati `expires_at` otomatis menandai penerima `pending`/`paused` menjadi `skipped_or_cancelled` (`campaign_expired`) dan menutup kampanye.
   - **Promotor & Re-Kicker:** Mempromosikan kampanye `scheduled` jatuh tempo → `queued`; mempromosikan `queued` terlama per akun bebas → `running`; serta memicu ulang `ProcessCampaignNextRecipientJob` bila ada kampanye `running` yang masih punya `pending` namun tidak sedang memegang lock > 2 menit (self-healing pasca-deploy).
3. **Rekonsiliasi `needs_review` Tanpa `provider_message_id`:**
   - Tombol **"Cek Status di WAHA"** memeriksa: (a) tabel `messages` lokal untuk pesan `fromMe` pada jendela `[claimed_at - 10s, claimed_at + 120s]` dengan `content_fingerprint` cocok, dan (b) riwayat chat terakhir lewat `WahaGatewayInterface::getRecentChatMessages()` (kemampuan ini diverifikasi di Tahap 1).
   - Jika ditemukan kecocokan → lengkapi `provider_message_id` dan ubah status ke `submitted`/`confirmed`.
   - Jika tidak ditemukan atau engine tidak mendukung riwayat → pemilik dapat memutuskan manual (**"Tandai Sudah Terkirim"** atau **"Tandai Belum Terkirim & Ulangi"**) dengan **catatan audit wajib**.
4. **Kepatuhan Impor Kontak & Re-Opt-In:**
   - Impor CSV / tambah massal **dilarang keras** mengubah kontak berstatus `opted_out` kembali menjadi `opted_in`; baris tersebut dilewati dan dilaporkan pada ringkasan impor.
   - Mengaktifkan kembali izin kontak `opted_out` hanya dapat dilakukan satu per satu oleh `owner` di halaman kontak dengan **catatan audit wajib** yang tersimpan permanen di `consent_histories`.

---

## 6. Rancangan Modul Dashboard UI/UX (React + Inertia.js)

Antarmuka memakai **React + Inertia.js + Tailwind CSS + komponen aksesibel (shadcn/ui)** dengan kejelasan konteks nomor WhatsApp di setiap layar. *(Detail sistem desain, token visual, dan aksesibilitas akan diterapkan pada Tahap 2 memakai skill `ui-ux-pro-max` / `ui-styling`).*

| Modul / Halaman | Akses | Fungsi Kunci |
| --- | --- | --- |
| **1. Kesehatan Sistem** | Pemilik | Status tiap sesi WAHA (`Working` / `Scan QR` / `Terputus` / `Identity Mismatch` / `Perlu Verifikasi`), detak jantung Scheduler & Worker, ringkasan error webhook, dan kampanye tertahan. |
| **2. Manajemen Nomor & QR** | Pemilik | Tambah nomor, modal QR (hanya pemilik, tercatat di `audit_logs`), tombol **Konfirmasi & Aktifkan Nomor** (untuk verifikasi awal & pasca-restore), sinkronisasi status, sambung ulang/logout, serta penugasan admin per nomor. |
| **3. Konfigurasi Bot (Draf → Publish)** | Pemilik | Tab per nomor: Jadwal Mingguan WIB, Kalender Hari Libur, Builder Menu Bertingkat berbasis tree + live preview teks WA, Daftar Keyword & prioritas, indikator "Ada Perubahan Draf Belum Diterbitkan", dan tombol **Validasi & Terbitkan**. |
| **4. Katalog Produk (Live)** | Pemilik | CRUD produk per nomor (nama, kategori, deskripsi singkat, tautan opsional, toggle aktif/nonaktif langsung berlaku). |
| **5. Inbox Bersama** | Pemilik & Admin (sesuai penugasan) | 3 kolom: Daftar percakapan (filter nomor, filter mode Bot/Admin, pencarian, smart polling 3–5 detik) \| Ruang chat (balasan **teks maupun gambar/foto + caption opsional** dari nomor terkait, penanda Bot/Admin/Campaign/HP, preview media masuk/keluar terotorisasi, status centang ACK) \| Panel kontak (tag, status opt-in/out, menu aktif, tombol **Ambil Alih / Kembalikan ke Bot**). *(Keputusan Pemilik: admin wajib bisa mengirim gambar/foto dari Inbox pada v1, dengan validasi MIME `image/jpeg`, `image/png`, `image/webp`, maks `5 MB`, disimpan di `private_media` dan dikirim lewat queue `admin`).* |
| **6. Kontak & Persetujuan** | Pemilik | Daftar kontak per nomor, filter izin & badge `Perlu Pencocokan Nomor` (untuk `@lid` tak teresolusi), kelola tag, impor CSV aman opt-out, override manual dengan catatan wajib, dan drawer riwayat `consent_histories`. |
| **7. Kampanye Broadcast** | Pemilik | Wizard 4 langkah: Pilih nomor pengirim → Susun teks atau unggah 1 gambar + caption (live preview bubble WA) → Pilih audiens bertag/manual (otomatis hitung `opted_in` unik) → Kirim sekarang atau jadwal WIB + `expires_at` → **Konfirmasi Snapshot**. Halaman detail menampilkan 8 status penerima secara real-time, tombol Jeda/Lanjutkan/Batalkan, rekonsiliasi `needs_review`, dan ulangi selektif `failed`. |
| **8. Pengguna & Audit Log** | Pemilik | Kelola akun `owner`/`admin`, penugasan nomor, dan penelusuran log audit aksi penting. |

---

## 7. Keamanan, Privasi, Pemantauan & Pemulihan

### 7.1 Matriks Otorisasi Server-Side (Laravel Policies)
| Operasi | Pemilik (`owner`) | Admin (`admin`) |
| --- | --- | --- |
| Kelola pengguna, penugasan nomor, & audit log | Ya | Tidak (`403`) |
| Kelola sesi WAHA, lihat QR, verifikasi nomor, konfigurasi bot, katalog | Ya | Tidak (`403`) |
| Buat, konfirmasi, jeda, batalkan, rekonsiliasi kampanye & kelola persetujuan | Ya | Tidak (`403`) |
| Lihat inbox, ambil alih, balas chat, kembalikan ke bot | Ya (semua nomor) | **Hanya nomor pada `whatsapp_account_user`** |
| Akses media privat (`GET /media/{id}`) | Ya | Hanya media pada percakapan nomor yang ditugaskan |

### 7.2 Privasi & Kebijakan Retensi Default
- **Redaksi Log:** Custom log formatter menyaring seluruh isi chat pelanggan, QR base64, header `X-Api-Key`, dan secret HMAC agar tidak pernah tercatat di file log/stacktrace.
- **Retensi Default (Dapat Disesuaikan Pemilik):** `webhook_events` 30 hari; `media_assets` (kampanye & lampiran masuk) 90 hari; `messages` 365 hari; `consent_histories` & `audit_logs` permanen.

### 7.3 Pemantauan & Pemulihan Bencana (Disaster Recovery)
1. **Heartbeat & Health Sync:** Scheduler menulis heartbeat ke Redis setiap menit (peringatan merah di dashboard bila > 2 menit). Rekonsiliasi status sesi WAHA berjalan tiap 5 menit (tanpa pernah membuka kunci `requires_manual_verification`).
2. **Backup & Simulasi Restore:** Backup harian otomatis `pg_dump` terenkripsi (retensi 14 hari) ke storage terpisah + sinkronisasi volume `private_media`. Prosedur restore wajib menjalankan `php artisan app:post-restore-lock` sebelum menyalakan worker, lalu pemilik memverifikasi tiap sesi (dan memindai ulang QR bila perlu) sebelum mengaktifkan pengiriman.

---

## 8. Roadmap Pengembangan Bertahap & Matriks Regresi

Setiap tahap merupakan deliverable utuh yang dapat diuji terpisah (dengan TDD untuk seluruh logika domain).

| Tahap | Cakupan Pekerjaan | Kriteria Selesai (Exit Criteria) |
| --- | --- | --- |
| **Tahap 0: Fondasi & Docker** | Inisialisasi Git, Laravel + Inertia React, PostgreSQL 16, Redis 7, Docker Compose jaringan internal, WAHA Core, struktur modul domain, test suite PHPUnit/Pest. | `docker compose up` sehat; endpoint `/internal/*` terblokir dari publik; test dasar hijau. |
| **Tahap 1: Uji Integrasi WAHA (Spike & Kunci Engine)** | Uji 2 sesi WAHA Core (`GOWS` vs `NOWEB`, fallback `WEBJS`): QR, kirim teks & gambar+caption, event `message`/`message.any`/`message.ack`/`session.status`, resolusi `@lid` ↔ `phone_e164`, kemampuan `getRecentChatMessages`, dan perilaku pasca-restart. Implementasi `WahaGatewayInterface`, `WahaWebhookController` (HMAC + idempotensi), dan `WahaPayloadNormalizer`. | Tag image & engine dikunci; 2 sesi kirim/terima akurat; format `@lid`, duplikat, `fromMe`, grup, media, dan history API terverifikasi. |
| **Tahap 2: Auth, RBAC, Manajemen Nomor/QR & Inbox** | Login, peran `owner`/`admin`, Policies, halaman Nomor & QR, guard `identity_mismatch` & `requires_manual_verification`, Inbox 3 kolom + smart polling + balasan **teks & gambar/foto (+ caption)** admin + ambil alih/kembalikan ke bot + preview media masuk/keluar. | US-01 & US-05 lulus; admin tidak berwenang kena `403`; scan HP salah langsung stop sesi & blokir ingest; balasan teks & gambar selalu keluar dari nomor tepat. |
| **Tahap 3: Auto-Reply, Jadwal WIB, Libur, Menu & Katalog** | `AccountConfigValidator`, `account_config_snapshots`, `ScheduleEvaluator` (WIB, batas inklusif/eksklusif, multi-shift, libur, lookback 7 hari `window_key`), `MenuNavigator`, `KeywordMatcher`, `CatalogService`, UI konfigurasi Draf→Publish & Katalog live. | US-02, US-03, US-04, UR-07 lulus; seluruh skenario batas jam, libur, menu 3 tingkat, katalog kosong, hapus menu pasca-publish, fallback cap, dan draf tak ganggu live lulus test. |
| **Tahap 4: Opt-In/Out & Mesin Kampanye Broadcast** | Kontak + resolusi `@lid`, `contact_consents`, `consent_histories`, impor CSV aman opt-out, prioritas `STOP`, Wizard Kampanye + snapshot + jadwal WIB/`expires_at`, `ProcessCampaignNextRecipientJob` (`$tries=1`, `SKIP LOCKED`, pacing), Scheduler sweeper/re-kicker, rekonsiliasi `needs_review`, retry selektif `failed`. | US-06, US-07, US-08 lulus; uji 2 worker paralel, audiens duplikat, `STOP` pasca-jadwal, sesi putus tengah kampanye, crash/timeout worker, dan late ACK seluruhnya lulus. |
| **Tahap 5: Hardening, Uji Restore & Pilot Terbatas** | Reverse proxy HTTPS produksi, redaksi log, halaman Kesehatan Sistem, backup otomatis + **simulasi restore penuh DB & media + `post-restore-lock`**, uji penuh Matriks Regresi R-01..R-12, lalu pilot pada 2 nomor uji Rajahemat. | Pemilik berhasil simulasi restore, verifikasi ulang sesi, rekonsiliasi `needs_review`, dan hentikan kampanye dalam < 15 menit. |

### 8.1 Matriks Uji Regresi Kritis (Wajib Otomatis + E2E)
| # | Skenario Regresi | Perilaku Wajib Sistem |
| --- | --- | --- |
| R-01 | **Webhook Ganda** (payload identik 2x bersamaan) | `webhook_events` menolak duplikat; pesan tersimpan 1x; balasan bot 1x. |
| R-02 | **Crash Worker / HTTP Timeout Pasca-Request Kirim** | Status penerima menjadi `needs_review` (langsung atau via sweeper > 90 dtk); nol auto-retry; rekonsiliasi tersedia. |
| R-03 | **Restart Scheduler Saat Kampanye Jatuh Tempo** | Kampanye yang lewat `scheduled_at` dan belum `expires_at` dilepas tepat 1x tanpa duplikasi penerima. |
| R-04 | **Sesi Putus di Tengah Kampanye** | Penerima sedang diklaim kembali ke `paused`; kampanye berpindah ke `paused` (`session_disconnected`); pasca-pulih tidak jalan otomatis tanpa aksi pemilik dan tetap cek `expires_at`. |
| R-05 | **Pelanggan Kirim `STOP` (termasuk dari `@lid`) Saat Kampanye Terjadwal/Berjalan** | `@lid` ditautkan ke kontak; consent jadi `opted_out`; penerima `pending`/`paused` jadi `skipped_or_cancelled`; pre-send check mencegah kirim. |
| R-06 | **Admin Ambil Alih Saat Balasan Bot Masih di Antrean** | Worker cek ulang `conversations.mode` sebelum memanggil WAHA dan membatalkan kiriman bot. |
| R-07 | **Dua Worker Broadcast Berjalan Bersamaan** | `FOR UPDATE SKIP LOCKED` + session lock menjamin nol kiriman ganda. |
| R-08 | **Scan QR dengan HP yang Salah** | `identity_mismatch` otomatis stop sesi WAHA, blokir kirim keluar & blokir ingest webhook masuk. |
| R-09 | **Pesan Masuk Terlambat Pasca-Downtime (> 15 Menit)** | Masuk inbox, tidak memicu auto-reply (kecuali `STOP` tetap diproses!). |
| R-10 | **Akses Lintas Nomor oleh Admin Tidak Berwenang** | Seluruh akses chat/balas/media nomor lain ditolak server `403 Forbidden`. |
| R-11 | **Webhook `fromMe`/`message.ack` Datang Lebih Cepat dari Respons HTTP WAHA** | Upsert `provider_message_id` tidak gagal UNIQUE dan `deferred_ack` tidak kehilangan status pengiriman. |
| R-12 | **Edit Draf Menu/Jadwal Tanpa Klik Publish** | Pelanggan live tetap dilayani `account_config_snapshots` versi terbit sebelumnya sampai draf lolos validasi & diterbitkan. |

---

## 9. Ringkasan Keputusan Final yang Disetujui & Nilai Operasional Go-Live

### 9.1 Keputusan Arsitektur & Produk Final (Disetujui 2 Desember 2026)
1. **Model Konfigurasi:** Draf di tabel editor + snapshot imutabel `account_config_snapshots` untuk runtime bot; `catalog_items` bersifat live.
2. **Engine WAHA:** Uji `GOWS` lalu `NOWEB` pada Tahap 1 (`WEBJS` hanya fallback); isolasi via `WahaGatewayInterface`.
3. **Sinkronisasi Inbox v1:** Inertia Smart Polling (3–5 detik saat tab aktif) agar operasional ringan, siap naik ke Reverb di v2.
4. **Media v1 (Disetujui Pemilik):** Docker `private_media` volume (siap pindah S3); unduh media masuk gambar/PDF ≤ 5 MB untuk inbox; **admin wajib bisa mengirim gambar/foto (+ caption opsional, ≤ 5 MB, JPEG/PNG/WebP) langsung dari Inbox** melalui queue `admin`.
5. **Orkestrasi Broadcast:** 1 kampanye aktif per nomor (FIFO), self-chaining job `$tries = 1`, jeda acak 4–12 detik, `expires_at` default +24 jam, sweeper stuck `processing` → `needs_review` (> 90 detik), broadcast tidak menaikkan posisi chat di puncak inbox.
6. **Navigasi Katalog (Disetujui Pemilik):** `show_catalog_category` merender daftar item aktif dalam **1 pesan teks rapi tanpa submenu angka otomatis** dan menjaga state pada menu induk.
7. **Kepatuhan Opt-Out:** Impor CSV dilarang membalikkan kontak `opted_out` menjadi `opted_in`; re-opt-in hanya manual per kontak oleh pemilik dengan catatan audit wajib.

### 9.2 Nilai Operasional yang Ditetapkan Menjelang Pilot / Go-Live
*(Seluruh nilai ini dikonfigurasi via dashboard/.env sehingga tidak menghambat implementasi Tahap 0–4)*:
1. Jam operasional aktual, daftar hari libur awal, dan 1 alur produk pilot Rajahemat (memakai data contoh selama pengembangan).
2. Spesifikasi VPS & domain HTTPS produksi (rekomendasi minimal **2 vCPU / 4 GB RAM / 40 GB SSD** untuk `GOWS`/`NOWEB`, atau **4 vCPU / 8 GB RAM** bila memakai `WEBJS`).
3. Kebijakan retensi final (default diterapkan: webhook 30 hari, media 90 hari, chat 365 hari, bukti opt-out & audit log permanen).
