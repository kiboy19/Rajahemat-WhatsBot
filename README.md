<div align="center">

# Rajahemat WhatsBOT

### Platform Otomasi, Shared Inbox & Distribusi WhatsApp Bisnis Multi-Nomor Siap Pakai

**Satu ruang kendali untuk melayani pelanggan 24/7, mengelola katalog produk live, mengirim promosi terukur, hingga menjadwalkan distribusi pesan ke ratusan grup WhatsApp — tanpa biaya langganan per-pesan.**

![Laravel 13](https://img.shields.io/badge/Laravel-13.x-FF2D20?style=for-the-badge&logo=laravel&logoColor=white)
![React 19](https://img.shields.io/badge/React-19-61DAFB?style=for-the-badge&logo=react&logoColor=14162E)
![TypeScript](https://img.shields.io/badge/TypeScript-5.x-3178C6?style=for-the-badge&logo=typescript&logoColor=white)
![Tailwind CSS v4](https://img.shields.io/badge/Tailwind_CSS-v4-06B6D4?style=for-the-badge&logo=tailwindcss&logoColor=white)
![PostgreSQL 16](https://img.shields.io/badge/PostgreSQL-16-4169E1?style=for-the-badge&logo=postgresql&logoColor=white)
![Redis 7](https://img.shields.io/badge/Redis-7-DC382D?style=for-the-badge&logo=redis&logoColor=white)
![Docker Ready](https://img.shields.io/badge/Docker-8_Services-2496ED?style=for-the-badge&logo=docker&logoColor=white)
![Tests Passing](https://img.shields.io/badge/PHPUnit-187_Tests_Passing-059669?style=for-the-badge&logo=phpunit&logoColor=white)

</div>

---

## Daftar Isi

1. [Latar Belakang Project](#1-latar-belakang-project)
2. [User Story](#2-user-story)
3. [User Requirements](#3-user-requirements)
4. [Software Requirements](#4-software-requirements)
5. [Core Features](#5-core-features)
6. [Alur Kerja Sistem](#6-alur-kerja-sistem)
7. [Tech Stack](#7-tech-stack)
8. [Struktur Direktori Project](#8-struktur-direktori-project)
9. [Kesimpulan](#9-kesimpulan)

---

## 1. Latar Belakang Project

Di Indonesia, lebih dari 80% transaksi UMKM, toko produk digital, hingga reseller terjadi di **WhatsApp**. Namun saat volume chat dan promosi mulai tumbuh, bisnis hampir selalu terjebak pada 4 masalah klasik:

1. **Respon Lambat & Kehilangan Pembeli:** Admin CS kewalahan membalas pertanyaan berulang (daftar harga, stok, cara order), apalagi di luar jam kerja.
2. **Nomor Bisnis Terpecah & Sulit Dikontrol:** Satu HP hanya bisa dipegang satu orang; pemilik bisnis tidak bisa memantau percakapan tim CS secara terpusat atau membagi akses per nomor WA.
3. **Promosi Manual yang Melelahkan & Berisiko:** Mengirim broadcast atau meneruskan info promo ke puluhan grup secara manual menyita waktu berjam-jam — sementara tools murahan yang mengirim serentak tanpa jeda justru memicu pembatasan (*restricted*) pada nomor WhatsApp.
4. **Biaya SaaS Bulanan yang Mencekik:** Platform pihak ketiga mematok biaya langganan mahal per agen, per nomor, atau per percakapan, serta menyimpan data pelanggan di server orang lain.

**Rajahemat WhatsBOT** hadir sebagai solusi **self-hosted end-to-end** yang menyatukan **Customer Service Otomatis + Shared Inbox Multi-Admin + Safe Broadcast + Group Forwarding Multi-Jadwal + Auto Join Grup Massal** dalam satu dashboard web modern (**Rajahemat Royale UI**). Anda memegang kendali penuh atas server, database pelanggan, dan seluruh operasional WhatsApp bisnis Anda.

---

## 2. User Story

Setiap modul di Rajahemat WhatsBOT dirancang dari kebutuhan nyata pengguna harian di lapangan:

### A. Pemilik Bisnis (*Owner*)
- *"Sebagai pemilik bisnis, saya ingin menghubungkan beberapa nomor WhatsApp bisnis dalam satu dashboard lewat scan QR, agar seluruh operasional CS dan promosi terkendali dari satu tempat."*
- *"Sebagai pemilik bisnis, saya ingin mengatur bot menu bertingkat, katalog produk, dan jam kerja mingguan tanpa perlu menyentuh kode program, sehingga pelanggan tetap terlayani otomatis 24 jam."*
- *"Sebagai pemilik bisnis, saya ingin menjadwalkan forward pesan promo dari supplier atau Inbox ke puluhan grup secara rutin tiap 1 jam, agar promosi jalan otomatis tanpa saya harus begadang."*
- *"Sebagai pemilik bisnis, saya ingin sistem memiliki jeda acak, istirahat batch, dan rem darurat otomatis saat error, agar nomor WhatsApp bisnis saya lebih aman dan stabil."*

### B. Admin CS (*Inbox Operator*)
- *"Sebagai admin CS, saya ingin melihat seluruh chat masuk hanya dari nomor WA yang ditugaskan kepada saya, agar fokus bekerja tanpa tercampur nomor divisi lain."*
- *"Sebagai admin CS, saya ingin mengambil alih chat dari bot dalam 1 klik saat pelanggan siap checkout, lalu mengembalikannya ke bot setelah transaksi selesai."*

### C. Tim Promosi & Distribusi
- *"Sebagai tim promosi, saya ingin menyinkronkan kontak dari WhatsApp dengan pratinjau terlebih dahulu, agar bisa membuang nomor keluarga/pribadi sebelum masuk daftar broadcast."*
- *"Sebagai tim promosi, saya ingin menempelkan puluhan link grup WhatsApp sekaligus untuk di-join secara bertahap dengan label preset otomatis, lalu langsung menggunakannya sebagai target Forward Grup."*

### D. Pelanggan Akhir (*End Customer*)
- *"Sebagai pelanggan, saya ingin mendapatkan info harga dan menu produk dalam hitungan detik meski chat di tengah malam, dan bisa langsung terhubung ke admin manusia saat ingin memesan."*

---

## 3. User Requirements

### Kebutuhan Fungsional (Apa yang Harus Bisa Dilakukan Pengguna)
| Kategori | Kebutuhan Pengguna |
| :--- | :--- |
| **Manajemen Nomor WA** | Tambah banyak nomor WhatsApp, scan QR langsung dari web, verifikasi kepemilikan nomor, sinkronisasi status sesi, dan penugasan admin per nomor. |
| **Inbox & Kolaborasi Tim** | Kotak masuk bersama 3-panel (*real-time polling*), kirim teks & gambar (JPEG/PNG/WebP), indikator status kirim/baca (ACK), dan alih kendali **Bot ↔ Admin** 1 klik. |
| **Otomasi Bot & Katalog** | Pengaturan jam kerja mingguan (WIB), tanggal libur khusus, pesan luar jam kerja, pesan *fallback*, menu interaktif bertingkat, aturan kata kunci (*exact* & *contains*), pratinjau balasan, sistem draf + terbitkan (*versioned snapshot*), serta katalog produk *live*. |
| **Kontak & Kepatuhan Izin** | Tarik kontak & riwayat chat dari WAHA lewat 2 tahap (*Preview & Select*), impor CSV, manajemen tag segmen, serta pelacakan izin **Opt-In / Opt-Out (`STOP`)** beserta riwayat audit permanen. |
| **Kampanye Broadcast** | Wizard 4 langkah pembuatan kampanye teks/gambar, personalisasi `{nama}`, opsi footer `STOP`, filter kontak aktif (*warm contacts*), *frequency cap*, jadwal kirim, kontrol Jeda/Lanjutkan/Batal, dan resolusi manual untuk status ambigu (*needs review*). |
| **Forward Grup Multi-Jadwal** | Sinkron daftar grup WA otomatis, deteksi grup khusus admin (*read-only*), pemberian label preset grup, pilih pesan sumber dari **Inbox** maupun **20 pesan terakhir Chat/Grup WAHA**, serta 3 mode jadwal (**Kirim Sekarang**, **Multi Tanggal & Jam +1 Jam**, dan **Jadwal Berulang hingga 24x/hari**). |
| **Auto Join Grup Massal** | Paste 1–50 link `chat.whatsapp.com` sekaligus (ekstraksi & deduplikasi otomatis), antrean join berurutan dengan jeda & istirahat batch aman, auto-simpan ke daftar grup + auto-label preset, dan pantau status detail per link. |
| **Keamanan & Observabilitas** | Kontrol akses berbasis peran (**Owner** vs **Admin**), panel kesehatan sistem (*scheduler heartbeat*, queue, sesi WAHA, retensi data), audit log operasional permanen, serta pengaman pasca-restore database (`app:post-restore-lock`). |

### Kebutuhan Non-Fungsional (Standar Kualitas Operasional)
- **Keamanan Pengiriman & Anti-Tabrakan:** Hanya 1 tugas outbound (*Campaign*, *Forward Grup*, atau *Auto Join*) yang berjalan per nomor WA pada satu waktu menggunakan *distributed Redis lock*.
- **Keandalan Antrean:** Pemisahan antrean prioritas tinggi (`inbound,admin`) agar balasan CS/bot tidak pernah terhambat oleh antrean promosi (`broadcast`).
- **Tampilan Modern & Responsif:** Antarmuka **Rajahemat Royale** dengan ikon **Font Awesome self-hosted** (tanpa ketergantungan CDN), navigasi rapi anti-meluber, serta nyaman digunakan di desktop maupun mobile.
- **Siap Produksi & Mudah Dipindahkan:** Seluruh layanan terkontainerisasi penuh lewat Docker Compose (8 container) sehingga mudah di-deploy, di-backup, maupun dimigrasi antar VPS.

---

## 4. Software Requirements

### Lingkungan Server Produksi (Direkomendasikan)
| Komponen | Spesifikasi Minimum | Spesifikasi Rekomendasi |
| :--- | :--- | :--- |
| **Sistem Operasi** | Ubuntu 22.04 / 24.04 LTS (64-bit) | Ubuntu 24.04 LTS (64-bit) |
| **CPU & RAM** | 2 vCPU · 2 GB RAM | 2–4 vCPU · 4 GB RAM |
| **Penyimpanan** | 25 GB SSD | 40+ GB NVMe SSD |
| **Container Engine** | Docker Engine 24+ & Docker Compose v2 | Versi stabil terbaru |
| **Jaringan / Port** | Port TCP `8080` (atau `80`/`443` via Caddy/Nginx) | HTTPS via Reverse Proxy / Domain |

### Lingkungan Pengembangan Lokal (*Local Development*)
- **PHP:** `>= 8.4.1` (ekstensi `pdo_pgsql`, `redis`, `gd`, `intl`, `bcmath`, `pcntl`, `zip`)
- **Composer:** `2.x`
- **Node.js & npm:** Node `20+` / `22 LTS`
- **Database & Cache:** PostgreSQL `16` + Redis `7` (atau SQLite untuk menjalankan test suite lokal)
- **WhatsApp Gateway:** Self-hosted WAHA (`devlikeapro/waha:gows`)

---

## 5. Core Features

### 1. Multi-Number WhatsApp Hub & Manajemen QR
Hubungkan dan kelola banyak nomor WhatsApp bisnis sekaligus dalam satu layar. Dilengkapi verifikasi nomor tertaut (*identity lock* agar tidak salah scan HP), sinkronisasi status sesi otomatis, dan penugasan Admin CS per nomor.

### 2. Shared Inbox 3-Panel & Alih Kendali Bot ↔ Admin
Ruang kerja CS modern dengan pembaruan *real-time* (polling otomatis), pratinjau lampiran gambar, indikator status pesan (`Terkirim`, `Dibaca`, `Gagal`), serta tombol **Ambil Alih dari Bot** dan **Aktifkan Kembali Bot** tanpa memutus riwayat percakapan.

### 3. Smart Auto-Reply Bot & Katalog Produk Live
- **Menu Interaktif Bertingkat & Keyword Pintar:** Tangani pertanyaan berulang pelanggan secara otomatis memakai tombol angka (`1`, `2`, `0`, `MENU`, `ADMIN`) maupun kata kunci (*exact* / *contains*) berprioritas.
- **Jam Kerja WIB & Hari Libur Khusus:** Atur shift harian (Senin–Minggu), tanggal libur dengan pesan kustom, batas pesan basi (*stale message*), dan batas pengulangan *fallback*.
- **Draf & Terbitkan Terversi (*Snapshot*):** Edit konfigurasi bot dengan tenang, lihat pratinjau pesan langsung, lalu terbitkan saat siap — sementara **Katalog Produk** langsung berlaku *live* tanpa perlu terbitkan ulang.

### 4. Manajemen Kontak Pintar & Kepatuhan Opt-In / Opt-Out
- **WAHA Contact Sync 2-Tahap:** Tarik kontak HP dan/atau riwayat chat 1-on-1 ke layar pratinjau, pilih siapa yang ingin disimpan, buang nomor pribadi, dan tambahkan tag segmen secara massal.
- **Impor CSV & Perlindungan `STOP`:** Otomatis melindungi kontak yang sudah *Opt-Out* agar tidak pernah tertimpa kembali menjadi *Opt-In*, lengkap dengan riwayat persetujuan (*Consent History*) permanen.

### 5. Mesin Pacing Pengiriman Aman (*Outbound Pacing Engine*)
Dirancang khusus untuk menjaga pola pengiriman tetap natural dan terkendali di seluruh fitur outbound:
- **Jeda Acak Natural (*Triangular Jitter*):** Jeda antar-pesan tidak statis (default `30–60 detik`, plus jeda ekstra untuk media).
- **Istirahat Batch Otomatis:** Berhenti sejenak beberapa menit (misal `10–15 menit`) setiap selesai satu batch pesan.
- **Kuota Per Jam Gabungan & Preset 1-Klik:** Tersedia preset **Pemulihan / Super Aman**, **Normal**, dan **Kustom** tanpa batasan kuota harian yang memotong kampanye/jadwal 24 jam.
- **Rem Darurat (*Circuit Breaker*):** Otomatis menjeda pengiriman jika terjadi error beruntun (`>= 3`) atau rasio gagal tinggi.

### 6. Kampanye Broadcast Tertarget
Wizard 4 langkah untuk mengirim promo teks maupun gambar + caption, lengkap dengan personalisasi otomatis `{nama}` (fallback `Kak`), footer pengingat `STOP`, filter kontak hangat (*warm days*), *frequency cap*, pemantauan status ACK per penerima, dan fitur resolusi manual (*Needs Review*).

### 7. Forward Pesan ke Grup WhatsApp (Multi-Jadwal 24 Jam)
- **Sumber Pesan Fleksibel:** Teruskan pesan orang lain langsung dari **Inbox** atau ambil dari **20 pesan terakhir di Chat/Grup WAHA mana saja** memakai native forwarding WAHA.
- **Direktori Grup & Label Preset:** Sinkron seluruh grup yang diikuti, tandai otomatis grup khusus admin (*read-only* `is_announce`), dan kelompokkan grup dengan label preset (`#promo-utama`, `#reseller`) untuk pilih cepat 1 klik.
- **3 Mode Penjadwalan + Generator `+1 Jam`:**
  - **Kirim Sekarang**
  - **Multi Tanggal & Jam** (hingga 100 slot, dilengkapi tombol `+ Tambah (+1 Jam)` dan generator otomatis *Nx +1 Jam*)
  - **Jadwal Berulang** (hingga **24 jam/hari** dan 720 eksekusi, dilengkapi generator *Tiap 1 Jam* & tombol *24 Jam Penuh*, berjalan 24 jam tanpa pembatasan jam kerja)

### 8. Auto Join Grup WhatsApp Massal
Cukup tempel **1 hingga 50 link grup** (`https://chat.whatsapp.com/...`) atau salinan chat yang berisi banyak link. Sistem otomatis mengekstrak & membuang duplikat, memproses join **1-per-1 secara aman** dengan jeda + istirahat batch, membedakan status (`Berhasil Join`, `Approval Admin`, `Sudah Member`, `Link Invalid/Penuh`, `Gagal`), serta **langsung menyimpan grup + label presetnya** ke daftar Forward Grup.

### 9. Kesehatan Sistem, Audit Log, RBAC & UI Rajahemat Royale
- **Dashboard Kesehatan:** Pantau detak jantung *scheduler*, jumlah *failed jobs*, error webhook 24 jam, status seluruh sesi WAHA, dan volume retensi data.
- **Audit Log Permanen & Post-Restore Lock:** Seluruh aksi sensitif tercatat permanen; perintah `php artisan app:post-restore-lock` mengunci akun dan menjeda seluruh antrean secara otomatis setelah proses restore database agar tidak terjadi pengiriman tak terduga.
- **Desain Rajahemat Royale:** UI bersih dan premium (*Floating Top Command Dock*, kartu Bento modern, tipografi `Outfit` + `DM Sans`, dan ikon **Font Awesome** terbundel lokal).

---

## 6. Alur Kerja Sistem

### Diagram Arsitektur & Alur Data

```mermaid
flowchart LR
    WA["WhatsApp Users & Groups"] <--> WAHA["WAHA Engine (GOWS)"]
    WAHA -- "Webhook HMAC-SHA256\n(message, ack, session)" --> NGINX["Nginx Edge (:8080)"]
    NGINX --> APP["Laravel 13 + Inertia React\n(Web App & API)"]

    APP <--> PG[("PostgreSQL 16\nData, Snapshot & Audit")]
    APP <--> REDIS[("Redis 7\nQueue, Cache & Session Lock")]

    REDIS --> WH["Worker High Priority\n(inbound & admin replies)"]
    REDIS --> WB["Worker Broadcast\n(campaigns, forward & join)"]
    SCHED["Laravel Scheduler\n(every minute tick)"] --> REDIS

    WH --> WAHA
    WB -- "Shared Session Lock\n& Safe Pacing" --> WAHA
```

### Penjelasan Alur Operasional Utama

1. **Alur Pesan Masuk (*Inbound → Bot → Shared Inbox*):**
   - Pelanggan mengirim pesan ke nomor WhatsApp bisnis → WAHA meneruskan *webhook* bertanda tangan **HMAC-SHA256** ke endpoint internal Nginx/Laravel.
   - Event masuk dideduplikasi (`webhook_events`), disimpan ke PostgreSQL, dan diproses cepat oleh `worker-high` (`queue: inbound`).
   - Jika percakapan berada dalam **Mode Bot**, mesin otomasi memeriksa jam kerja/libur WIB, keyword, dan menu bertingkat dari *snapshot* aktif lalu membalas otomatis. Jika pelanggan meminta bantuan admin atau admin menekan **Ambil Alih**, mode berpindah ke **Mode Admin** dan percakapan ditangani langsung dari Shared Inbox.

2. **Alur Pengiriman Massal (*Campaign / Forward Grup / Auto Join*):**
   - Pemilik membuat tugas lewat Wizard di Dashboard (Kampanye, Forward Grup Multi-Jadwal, atau Auto Join Grup).
   - `scheduler` menjalankan pengecekan tiap menit (`campaigns:tick` & `forwarding:tick`) untuk mempromosikan jadwal yang jatuh tempo serta membangunkan tugas yang selesai masa istirahat batch (`next_dispatch_at`).
   - `worker-broadcast` memproses item **satu per satu** di bawah kunci eksklusif per nomor WA (`lock:broadcast_session:{account_id}`) agar tidak ada dua pekerjaan outbound yang berjalan paralel pada nomor yang sama.
   - Setiap respons pengiriman & event `message.ack` dari WAHA memperbarui status secara *real-time* di Dashboard.

---

## 7. Tech Stack

| Layer | Teknologi | Peran Utama |
| :--- | :--- | :--- |
| **Backend Framework** | **Laravel 13** (PHP 8.4+) | Arsitektur Modular Domain, Queue Workers, Scheduler, RBAC Gate/Policy, HMAC Webhook Verification |
| **Frontend & UI** | **React 19**, **TypeScript**, **Inertia.js v3** | SPA modern tanpa kompleksitas REST terpisah, tipe data aman, *real-time polling* |
| **Styling & Ikon** | **Tailwind CSS v4**, **Font Awesome 6** (Self-Hosted), **Vite 8** | Sistem desain *Rajahemat Royale*, webfont ikon terbundel lokal, build cepat |
| **Database** | **PostgreSQL 16** | Penyimpanan relasional & `jsonb`, locking atomik `FOR UPDATE SKIP LOCKED`, timezone-aware (`timestampTz`) |
| **Queue & Locking** | **Redis 7** (`phpredis`) | Antrean terpisah (`inbound,admin` & `broadcast`), cache pratinjau kontak, *distributed session lock* |
| **WhatsApp Engine** | **WAHA (`devlikeapro/waha:gows`)** | Multi-session WhatsApp gateway untuk kirim teks/media, kontak, grup, native forward, dan join grup |
| **Infrastruktur** | **Docker & Docker Compose**, **Nginx 1.27**, **Caddy** | 8 container terisolasi (`public_edge`, `backend_internal`, `waha_egress`) siap deploy VPS |
| **Quality Assurance** | **PHPUnit 12** (39 test files · **187 tests · 1.490 assertions**) | Verifikasi regresi menyeluruh lintas domain (Auth, RBAC, Bot, Inbox, Pacing, Campaign, Group Forward & Join) |

---

## 8. Struktur Direktori Project

Proyek disusun dengan pendekatan **Domain-Driven Modular Architecture** agar mudah dipelajari, dirawat, dan dikembangkan ulang (*re-branding* / *custom client*):

```text
Rajahemat-WhatsBot/
├── app/
│   ├── Console/Commands/            # Scheduler ticks, post-restore lock, retention pruning, health sync
│   ├── Domains/
│   │   ├── Automation/              # Mesin bot, jam kerja, hari libur, menu bertingkat, keyword & publisher snapshot
│   │   ├── Campaigns/               # Lifecycle kampanye broadcast, orchestrator, worker pengiriman & ACK
│   │   ├── Catalog/                 # CRUD katalog produk live per nomor WhatsApp
│   │   ├── Contacts/                # Direktori kontak, impor CSV, WAHA 2-step sync, Opt-In/Opt-Out compliance
│   │   ├── GroupForwarding/         # Sinkron grup, jadwal multi-slot/berulang, worker forward & Auto Join massal
│   │   ├── Inbox/                   # Shared Inbox 3-panel, inbound event handler, takeover/release Bot ↔ Admin
│   │   ├── Media/                   # Penyimpanan & penayangan aman media privat (gambar/lampiran)
│   │   ├── Outbound/                # Mesin Pacing bersama (jitter, cooldown, kuota per jam, circuit breaker, lock)
│   │   ├── System/                  # Dashboard kesehatan sistem, Audit Log, manajemen pengguna & RBAC
│   │   └── Waha/                    # Kontrak gateway, HTTP client WAHA, normalizer payload & verifikasi webhook
│   ├── Models/                      # 24 Eloquent Models (Account, Contact, Campaign, GroupForward*, GroupJoin*, dll.)
│   └── Policies/                    # Otorisasi Owner vs Admin berbasis penugasan akun
├── database/
│   ├── migrations/                  # 26 migrasi skema PostgreSQL terstruktur
│   └── seeders/                     # Seeder Owner awal & contoh katalog/konfigurasi bot Rajahemat
├── docker/
│   ├── caddy/Caddyfile              # Konfigurasi reverse proxy HTTPS siap pakai
│   ├── nginx/default.conf           # Konfigurasi Nginx + dynamic DNS resolver & internal webhook route
│   └── php/Dockerfile               # Image PHP 8.4-FPM Alpine teroptimasi produksi
├── docs/
│   ├── superpowers/specs/           # Dokumen desain arsitektur & spesifikasi teknis
│   └── ui-redesign-concepts/        # Galeri prototipe visual HTML 3 konsep UI
├── resources/
│   ├── css/app.css                  # Token desain Rajahemat Royale & bundel Font Awesome
│   ├── views/app.blade.php          # Root template Inertia + tipografi Outfit & DM Sans
│   └── js/
│       ├── components/              # Modal Pacing & Modal Pratinjau Sinkronisasi Kontak WAHA
│       ├── hooks/                   # Hook auto-polling real-time (useInboxPolling)
│       ├── layouts/AppLayout.tsx    # Floating Top Command Dock & navigasi responsif
│       └── pages/                   # 17 halaman React/TSX (Accounts, AuditLogs, Auth, BotConfig, Campaigns,
│                                    # Catalog, Contacts, GroupForwards + Join, Health, Inbox, Users)
├── routes/
│   ├── web.php                      # Seluruh route dashboard terproteksi auth, active & RBAC
│   ├── api.php                      # Endpoint internal webhook WAHA (HMAC verified)
│   └── console.php                  # Jadwal otomatis tiap menit & pembersihan retensi harian
├── tests/                           # 39 suite test Unit & Feature (187 tests passing)
└── docker-compose.yml               # Orkestrasi 8 service siap produksi
```

---

## 9. Kesimpulan

**Rajahemat WhatsBOT** bukan sekadar skrip bot WhatsApp biasa — melainkan **platform operasional bisnis WhatsApp kelas produksi** yang dibangun di atas arsitektur modular Laravel 13 + React 19 + PostgreSQL 16 + Redis 7 + Docker.

### Mengapa Proyek Ini Bernilai Tinggi untuk Bisnis Maupun Produk Jual?
- **Siap Pakai & Siap Jual (*Turnkey Ready*):** Mencakup seluruh siklus penjualan di WhatsApp — mulai dari akuisisi grup (*Auto Join*), promosi terjadwal (*Broadcast & Forward Grup 24 Jam*), layanan otomatis (*Bot & Katalog Live*), hingga closing oleh tim manusia (*Shared Inbox Multi-Admin*).
- **Dirancang untuk Keamanan & Skala Nyata:** Pemisahan antrean prioritas, penguncian sesi terpusat, mekanisme *Safe Pacing*, kepatuhan *Opt-Out*, *Audit Log* permanen, serta pengaman pasca-restore database.
- **Teruji Secara Otomatis:** Didukung **187 automated tests (1.490 assertions)** yang menjamin stabilitas logika bisnis sebelum dan sesudah pengembangan fitur baru.
- **Tampilan Premium & Mudah Di-rebrand:** Antarmuka **Rajahemat Royale** dengan ikon Font Awesome self-hosted memberikan kesan produk SaaS kelas atas sejak layar login pertama, dan sangat mudah disesuaikan nama merek, logo, maupun katalognya untuk berbagai jenis bisnis.

---

### Mulai Cepat di VPS Ubuntu (Docker)

```bash
# 1. Clone repository & siapkan .env (atur APP_KEY, DB_PASSWORD, WAHA_API_KEY, WAHA_WEBHOOK_HMAC_SECRET)
git clone https://github.com/kiboy19/Rajahemat-WhatsBot.git
cd Rajahemat-WhatsBot
cp .env.example .env

# 2. Build aset frontend (React + Tailwind + Font Awesome)
docker run --rm -v "$(pwd):/app" -w /app node:22-alpine sh -c "npm ci && npm run build"

# 3. Jalankan seluruh 8 layanan Docker
docker compose up -d --build

# 4. Jalankan migrasi & buat akun Owner awal
docker compose exec app php artisan migrate --force
docker compose exec app php artisan db:seed --force
docker compose exec app php artisan optimize
```

> **Catatan Transparansi Platform:** Integrasi WhatsApp pada proyek ini menggunakan engine self-hosted WAHA (`GOWS`). Fitur *Safe Pacing*, jeda acak, istirahat batch, dan kepatuhan *Opt-Out* dirancang untuk menjaga pola penggunaan tetap wajar dan meminimalkan risiko pembatasan akun, serta disarankan menggunakan nomor operasional terpisah untuk aktivitas promosi bervolume tinggi.
