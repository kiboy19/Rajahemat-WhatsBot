# Panduan Lengkap Deployment Rajahemat WhatsBOT di VPS Ubuntu Server (Untuk Pemula)

Panduan ini dirancang langkah demi langkah agar mudah diikuti meskipun Anda baru pertama kali mengelola VPS Ubuntu. Setiap perintah cukup **salin-tempel (copy-paste)** secara berurutan.

---

## Persiapan Sebelum Mulai (Yang Perlu Anda Siapkan)

1. **VPS Ubuntu Server 22.04 LTS atau 24.04 LTS**
   - Spesifikasi minimal yang disarankan: **2 vCPU, RAM 4 GB, SSD 40 GB** (untuk engine WAHA `GOWS`/`NOWEB`).
   - Pastikan Anda sudah memiliki **Alamat IP VPS** (contoh: `103.123.45.67`) dan akses login SSH (`root` atau user `sudo`).
2. **Satu Domain / Subdomain** (contoh: `bot.rajahemat.id`)
   - Domain ini wajib agar dashboard bisa dibuka lewat **HTTPS (gembok hijau)** secara otomatis menggunakan Caddy.
3. **Kode Project di Git** (GitHub / GitLab / Bitbucket) atau diunggah via SFTP/SCP ke VPS.

---

## Langkah 1: Arahkan Domain ke IP VPS (Setting DNS)

Buka panel domain Anda (Cloudflare, Niagahoster, DomaiNesia, Namecheap, dll.), masuk ke menu **DNS Management**, lalu tambahkan **1 baris A Record**:

| Type | Name / Host | Value / Target | Proxy (jika pakai Cloudflare) |
| --- | --- | --- | --- |
| `A` | `bot` *(untuk `bot.rajahemat.id`)* | `IP_VPS_ANDA` *(mis. `103.123.45.67`)* | **DNS Only (awan abu-abu)** dulu saat pertama kali agar SSL Caddy terbit lancar |

> **Tips Pemula:** Tunggu 2–5 menit sampai domain mengarah ke IP VPS. Anda bisa cek dari terminal/CMD komputer Anda dengan perintah:
> ```bash
> ping bot.rajahemat.id
> ```
> Jika alamat IP yang muncul sudah sama dengan IP VPS Anda, berarti DNS sudah siap.

---

## Langkah 2: Login ke VPS Ubuntu via SSH

Dari Terminal (Mac/Linux) atau PowerShell / Windows Terminal (Windows), jalankan:

```bash
ssh root@IP_VPS_ANDA
```

Masukkan password VPS Anda (saat mengetik password di Linux, huruf memang tidak muncul di layar — ketik saja lalu tekan **Enter**).

---

## Langkah 3: Update Ubuntu & Pasang Firewall Dasar (UFW)

Jalankan perintah berikut untuk memperbarui sistem dan mengamankan port VPS (hanya membuka SSH `22`, HTTP `80`, dan HTTPS `443`):

```bash
apt update && apt upgrade -y
apt install -y curl git ca-certificates gnupg openssl ufw
```

Aktifkan firewall (**penting: izinkan SSH `22` dulu agar Anda tidak terkunci keluar!**):

```bash
ufw allow 22/tcp
ufw allow 80/tcp
ufw allow 443/tcp
ufw --force enable
ufw status
```

Pastikan output menampilkan port `22`, `80`, dan `443` berstatus `ALLOW`.

---

## Langkah 4: Install Docker Engine, Docker Compose & Node.js 22

### 4.1 Install Docker (Cara Resmi Docker)

```bash
curl -fsSL https://get.docker.com | sh
systemctl enable --now docker
```

Cek apakah Docker & Docker Compose sudah terpasang:

```bash
docker --version
docker compose version
```

### 4.2 Install Node.js 22 (Untuk Build Tampilan React/Vite)

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
apt install -y nodejs
node -v
npm -v
```

---

## Langkah 5: Unduh / Salin Source Code ke VPS

Buat folder `/opt/rajahemat-whatsbot` dan clone repositori Anda ke sana:

```bash
mkdir -p /opt/rajahemat-whatsbot
cd /opt/rajahemat-whatsbot
git clone URL_REPOSITORI_ANDA.git .
```

*(Jika Anda belum menaruh project di Git, Anda bisa mengunggah folder project `WhatsBOT` dari Windows ke `/opt/rajahemat-whatsbot` menggunakan aplikasi **WinSCP** atau **FileZilla** via SFTP — tidak perlu mengunggah folder `node_modules` dan `vendor`.)*

Berikan izin eksekusi pada skrip backup dan restore:

```bash
chmod +x scripts/backup.sh scripts/restore.sh
```

---

## Langkah 6: Buat & Isi File Konfigurasi `.env`

Salin template konfigurasi Docker produksi menjadi `.env`:

```bash
cd /opt/rajahemat-whatsbot
cp .env.docker.example .env
```

Sekarang kita buat **5 kunci acak yang kuat** secara otomatis agar aman:

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "DB_PASSWORD=$(openssl rand -hex 20)"
echo "WAHA_API_KEY=$(openssl rand -hex 24)"
echo "WAHA_WEBHOOK_HMAC_SECRET=$(openssl rand -hex 32)"
echo "BACKUP_ENCRYPTION_KEY=$(openssl rand -hex 32)"
```

Salin hasil 5 baris di atas (simpan juga `BACKUP_ENCRYPTION_KEY` di tempat aman, misalnya password manager Anda!), lalu edit file `.env` menggunakan editor `nano`:

```bash
nano .env
```

Ubah baris-baris penting berikut di dalam `nano`:

```dotenv
APP_NAME="Rajahemat WhatsBOT"
APP_ENV=production
APP_KEY=base64:TEMPEL_APP_KEY_DARI_ATAS
APP_DEBUG=false
APP_DOMAIN=bot.rajahemat.id
APP_URL=https://bot.rajahemat.id
APP_TIMEZONE=UTC

DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=rajahemat_bot
DB_USERNAME=rajahemat
DB_PASSWORD=TEMPEL_DB_PASSWORD_DARI_ATAS

SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true

QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PASSWORD=null
REDIS_PORT=6379

WAHA_BASE_URL=http://waha:3000
WAHA_API_KEY=TEMPEL_WAHA_API_KEY_DARI_ATAS
WAHA_WEBHOOK_HMAC_SECRET=TEMPEL_WAHA_WEBHOOK_HMAC_SECRET_DARI_ATAS
WAHA_DEFAULT_ENGINE=GOWS
WAHA_PINNED_IMAGE=devlikeapro/waha:2026.6.1
WAHA_CONNECT_TIMEOUT=5
WAHA_TIMEOUT=25
WAHA_DISPLAY_TIMEZONE=Asia/Jakarta

RETENTION_WEBHOOK_EVENTS_DAYS=30
RETENTION_MEDIA_ASSETS_DAYS=90
RETENTION_MESSAGES_DAYS=365

BACKUP_ENCRYPTION_KEY=TEMPEL_BACKUP_ENCRYPTION_KEY_DARI_ATAS
```

**Cara menyimpan & keluar dari `nano`:**
1. Tekan `Ctrl + O` lalu tekan `Enter` (menyimpan).
2. Tekan `Ctrl + X` (keluar).

Kunci izin file `.env` agar hanya bisa dibaca `root`:

```bash
chmod 600 .env
```

---

## Langkah 7: Build Tampilan Frontend (React + Vite)

Langkah ini **wajib** dijalankan sebelum menyalakan Docker karena aset frontend (`public/build`) akan dimuat oleh container `nginx` dan `app`:

```bash
cd /opt/rajahemat-whatsbot
npm ci
npm run build
```

Pastikan muncul tulisan hijau `✓ built in ...s` dan folder `public/build/manifest.json` berhasil terbentuk.

---

## Langkah 8: Jalankan Seluruh Container Produksi (HTTPS Otomatis)

Sekarang nyalakan seluruh layanan (Caddy HTTPS, Nginx, PHP-FPM, Worker Inbound/Admin, Worker Broadcast, Scheduler, WAHA Core, PostgreSQL 16, dan Redis 7):

```bash
cd /opt/rajahemat-whatsbot
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
```

*(Build pertama kali biasanya memakan waktu 2–4 menit karena Docker mengunduh image dan memasang ekstensi PHP.)*

Setelah selesai, cek apakah semua container berjalan dengan status `Up` / `healthy`:

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml ps
```

Anda harus melihat **9 service** aktif: `caddy`, `nginx`, `app`, `worker-high`, `worker-broadcast`, `scheduler`, `waha`, `postgres`, dan `redis`.

---

## Langkah 9: Jalankan Migrasi Database & Buat Akun Pemilik (Owner)

### 9.1 Buat Seluruh Tabel Database

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force
```

### 9.2 Buat Akun Pemilik (Owner) Pertama

Jalankan perintah berikut (ganti nama, email, dan password dengan data milik Anda sendiri):

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan tinker --execute="
\App\Models\User::firstOrCreate(
    ['email' => 'owner@rajahemat.id'],
    [
        'name' => 'Pemilik Rajahemat',
        'password' => 'GantiPasswordKuatAnda123!',
        'role' => 'owner',
        'is_active' => true,
    ]
);
echo 'Owner berhasil dibuat!' . PHP_EOL;
"
```

---

## Langkah 10: Verifikasi Keamanan & Akses Dashboard

### 10.1 Verifikasi Endpoint Internal Terblokir dari Publik

Jalankan perintah ini di VPS — **keduanya WAJIB mengembalikan status `404`** (artinya webhook internal aman dan tidak bisa ditembak orang luar):

```bash
curl -I https://bot.rajahemat.id/internal/webhooks/waha
curl -I https://bot.rajahemat.id/index.php/internal/webhooks/waha
```

### 10.2 Buka Dashboard di Browser

1. Buka `https://bot.rajahemat.id` di browser Anda.
2. Pastikan muncul **gembok HTTPS** dan halaman **Login Rajahemat WhatsBOT**.
3. Login dengan email & password Owner yang baru dibuat di Langkah 9.2.
4. Buka menu **Kesehatan** (`/health`) → tunggu maksimal 1 menit, lalu refresh; pastikan muncul banner hijau **Scheduler Aktif & Sehat**.

---

## Langkah 11: Uji 2 Sesi WAHA & Hubungkan Nomor WhatsApp Bisnis

### 11.1 Uji Teknis WAHA Core (Opsional tapi Sangat Disarankan Sebelum Pilot)

```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app \
  php artisan waha:spike-verify --sessions=rajahemat_cs_1,rajahemat_cs_2
```

### 11.2 Tambah Nomor Bisnis dari Dashboard

1. Masuk ke menu **Nomor WA & QR** (`/accounts`).
2. Tambahkan nomor pertama (mis. Label `CS Utama`, Session `rajahemat_cs_1`, Nomor Diharapkan `+628...`).
3. Klik **Lihat QR**, lalu pindai dengan aplikasi WhatsApp Bisnis di HP CS yang tepat.
4. Setelah status berubah menjadi `Working` dan nomor tersambung cocok, klik **Konfirmasi & Aktifkan Nomor**.
5. Masuk ke **Konfigurasi Bot** → isi Jam Operasional WIB, Menu Utama (Root), dan Keyword → klik **Validasi & Terbitkan**.
6. Masuk ke **Katalog Produk** → tambahkan produk aktif Anda.

---

## Langkah 12: Pasang Backup Otomatis Harian Terenkripsi (Sangat Penting!)

Agar data database dan gambar media aman jika VPS bermasalah, pasang backup harian otomatis:

### 12.1 Simpan Kunci Enkripsi Backup di File Khusus Root

```bash
grep '^BACKUP_ENCRYPTION_KEY=' /opt/rajahemat-whatsbot/.env > /etc/rajahemat-backup.env
chmod 600 /etc/rajahemat-backup.env
```

### 12.2 Tes Jalankan Backup Manual 1 Kali

```bash
set -a && . /etc/rajahemat-backup.env && set +a
cd /opt/rajahemat-whatsbot
./scripts/backup.sh /var/backups/rajahemat-whatsbot
ls -lh /var/backups/rajahemat-whatsbot
```

Pastikan muncul 4 file baru: `pg_....dump.enc`, `pg_....dump.enc.sha256`, `media_....tar.gz.enc`, dan `media_....tar.gz.enc.sha256`.

### 12.3 Daftarkan Cron Harian (Jalan Otomatis Setiap Jam 02:00 WIB)

Buka crontab:

```bash
crontab -e
```
*(Jika diminta memilih editor, pilih `1` untuk `nano`.)*

Tambahkan 1 baris ini di paling bawah, lalu simpan (`Ctrl + O`, `Enter`, `Ctrl + X`):

```cron
0 19 * * * bash -c 'set -a; . /etc/rajahemat-backup.env; set +a; cd /opt/rajahemat-whatsbot && ./scripts/backup.sh /var/backups/rajahemat-whatsbot' >> /var/log/rajahemat-backup.log 2>&1
```

> **Catatan:** Jam `19:00 UTC` = jam **`02:00 WIB`**. Backup lama (> 14 hari) otomatis dibersihkan. Sangat disarankan menyalin isi `/var/backups/rajahemat-whatsbot` ke komputer/Google Drive/Object Storage terpisah secara berkala.

---

## Panduan Operasional Sehari-hari (Contekan Cepat)

### Cara Update Aplikasi Jika Ada Kode Baru di Git

```bash
cd /opt/rajahemat-whatsbot
git pull origin main
npm ci && npm run build
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force
```

### Cara Melihat Log Jika Ada Kendala

```bash
cd /opt/rajahemat-whatsbot
# Log aplikasi web Laravel:
docker compose -f docker-compose.yml -f docker-compose.prod.yml logs -f --tail=100 app
# Log worker inbox/bot:
docker compose -f docker-compose.yml -f docker-compose.prod.yml logs -f --tail=100 worker-high
# Log worker broadcast:
docker compose -f docker-compose.yml -f docker-compose.prod.yml logs -f --tail=100 worker-broadcast
# Log WAHA Core:
docker compose -f docker-compose.yml -f docker-compose.prod.yml logs -f --tail=100 waha
```

*(Tekan `Ctrl + C` untuk keluar dari tampilan log.)*

### Cara Restore Backup Jika Terjadi Kerusakan (DR < 15 Menit)

```bash
set -a && . /etc/rajahemat-backup.env && set +a
cd /opt/rajahemat-whatsbot
./scripts/restore.sh \
  /var/backups/rajahemat-whatsbot/pg_TANGGAL.dump.enc \
  /var/backups/rajahemat-whatsbot/media_TANGGAL.tar.gz.enc
```

Skrip ini otomatis menghentikan pengiriman, memulihkan database + media, membersihkan cache Redis, dan **mengunci semua nomor** (`app:post-restore-lock`) supaya tidak ada pesan keluar yang salah kirim. Setelah selesai, cukup buka `/accounts` → verifikasi nomor → klik **Konfirmasi & Aktifkan Nomor**.

---

## Troubleshooting Cepat Untuk Pemula

| Gejala | Penyebab Umum | Solusi Cepat |
| --- | --- | --- |
| Domain tidak bisa dibuka HTTPS | DNS belum mengarah ke VPS, atau Proxy Cloudflare masih oranye saat sertifikat belum terbit | Cek `ping bot.rajahemat.id`, matikan dulu awan oranye Cloudflare (jadi abu-abu), lalu cek `docker compose ... logs caddy` |
| Muncul error `Vite manifest not found` | Lupa menjalankan `npm run build` sebelum `docker compose up --build` | Jalankan `npm ci && npm run build` lalu `docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build` |
| Banner merah "Scheduler belum aktif" di `/health` | Container `scheduler` berhenti atau baru saja dinyalakan (< 1 menit) | Tunggu 60 detik lalu refresh; cek `docker compose ... logs scheduler` |
| QR WhatsApp tidak muncul / sesi gagal dengan `GOWS` | Engine `GOWS` terkendala kompatibilitas di VPS | Ubah `WAHA_DEFAULT_ENGINE=NOWEB` di `.env`, lalu jalankan `docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d waha` |
| Salah scan QR pakai HP pribadi | Status otomatis terkunci `Identity Mismatch` (sistem melindungi inbox bisnis!) | Di menu `/accounts`, klik **Logout / Putus Sesi**, klik **Sambung Ulang**, lalu scan ulang QR menggunakan HP bisnis yang benar |
