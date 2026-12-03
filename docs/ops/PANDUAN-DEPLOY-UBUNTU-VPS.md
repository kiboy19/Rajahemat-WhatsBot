# Panduan Lengkap Deployment Rajahemat WhatsBOT di VPS Ubuntu Server (Tanpa Domain / Pakai IP VPS + Multi-Project Bersama Bot Telegram)

Panduan ini disusun khusus untuk pengguna pemula dengan dua kondisi nyata:
1. **Tanpa Domain (cukup pakai IP VPS saja)** — misalnya `http://103.123.45.67:8080`.
2. **Satu VPS dipakai bersama project lain (misalnya Bot Telegram yang sudah berjalan)** — seluruh langkah dirancang agar **100% terisolasi dan TIDAK mengganggu, menimpa, atau membentrokkan** Bot Telegram Anda yang sudah hidup.

---

## Mengapa Aman Berdampingan dengan Bot Telegram di 1 VPS?

Arsitektur Docker Rajahemat WhatsBOT sudah terisolasi penuh:
- **Nama Project Docker Terpisah** (`COMPOSE_PROJECT_NAME=rajahemat_whatsbot`): semua container, network, dan volume mendapat awalan `rajahemat_whatsbot_*`, tidak menyentuh container atau service Bot Telegram Anda.
- **Tidak Memakai Port Database/Redis Host:** PostgreSQL (`5432`), Redis (`6379`), dan WAHA (`3000`) **tidak diekspos** ke port VPS — jadi meskipun Bot Telegram Anda memakai PostgreSQL/Redis/MySQL di VPS yang sama, **tidak akan bentrok port**.
- **Hanya Membuka 1 Port Web Khusus** (default `8080`, bisa diganti bebas ke `8090`, `8888`, dll. jika `8080` sudah terpakai).
- **Tidak Memakai Port `80` atau `443`:** Aman jika Bot Telegram atau web lain Anda sudah memakai Nginx/Apache/webhook di port `80`/`443`.

---

## Langkah 1: Login SSH & Cek Kondisi VPS Saat Ini (Jangan Ganggu Bot Lama!)

Login ke VPS Ubuntu Anda dari PowerShell / Terminal:

```bash
ssh root@IP_VPS_ANDA
```

### 1.1 Cek Sisa RAM & Disk (Penting untuk Multi-Bot)

```bash
free -h
df -h /
```

- Ideal untuk menjalankan Bot Telegram + Rajahemat WhatsBOT (engine WAHA `GOWS`): sisa RAM minimal **1.5–2 GB** dan sisa disk minimal **15 GB**.
- **Jika total RAM VPS Anda hanya 2 GB (atau Swap masih `0B`)**, tambahkan **Swap 2 GB** dulu agar VPS tidak kehabisan memori (*OOM*) saat kedua bot aktif bersamaan:

```bash
# Jalankan blok ini HANYA jika di `free -h` baris Swap masih 0B:
fallocate -l 2G /swapfile
chmod 600 /swapfile
mkswap /swapfile
swapon /swapfile
echo '/swapfile none swap sw 0 0' >> /etc/fstab
free -h
```

### 1.2 Cek Port yang Sudah Dipakai Bot Telegram Anda

```bash
ss -tulpn
```

Perhatikan kolom `Local Address:Port`.
- Jika port **`8080`** **tidak ada** di daftar → kita pakai port **`8080`** (`http://IP_VPS_ANDA:8080`).
- Jika port **`8080`** sudah dipakai Bot Telegram / aplikasi lain → pilih angka port bebas lain, misalnya **`8090`** atau **`8888`** (ingat angka ini untuk Langkah 5 & 6).

---

## Langkah 2: Cek Software & Pasang Yang Belum Ada (Aman Untuk Sistem Lama)

Jalankan pengecekan singkat dulu (tidak mengubah apa pun):

```bash
docker --version || echo "Docker belum ada"
docker compose version || echo "Docker Compose belum ada"
node -v || echo "Node belum ada"
```

### 2.1 Pasang Paket Dasar (Tanpa Mereset Service Lama)

```bash
apt update
apt install -y curl git ca-certificates gnupg openssl
```

### 2.2 Install Docker *(Lewati jika di cek atas Docker sudah muncul versinya)*

```bash
curl -fsSL https://get.docker.com | sh
systemctl enable --now docker
docker compose version
```

### 2.3 Install Node.js 22 *(Lewati jika `node -v` sudah v20 atau v22+)*

> **Catatan Multi-Project:** Jika Bot Telegram Anda menggunakan Node.js versi tertentu via `nvm` atau `pm2`, Anda tidak perlu menimpa Node host! Anda cukup build frontend nanti pakai container Docker Node sementara (caranya saya tulis di Langkah 6 Opsi B).
> Jika Bot Telegram Anda pakai Python/Go/PHP atau tidak terikat versi Node khusus, install Node 22 langsung:

```bash
curl -fsSL https://deb.nodesource.com/setup_22.x | bash -
apt install -y nodejs
node -v
```

---

## Langkah 3: Buka 1 Port di Firewall (Tanpa Mengganggu Aturan Bot Telegram!)

Cek status firewall UFW Anda saat ini terlebih dahulu:

```bash
ufw status
```

- **Jika hasilnya `Status: active`:** Cukup **tambahkan** 1 port web WhatsBOT (misal `8080`, atau ganti sesuai port bebas dari Langkah 1.2). **JANGAN jalankan `ufw reset`!**
  ```bash
  ufw allow 8080/tcp
  ufw status
  ```
- **Jika hasilnya `Status: inactive`:** Anda tidak wajib menyalakan UFW jika belum yakin port apa saja yang dipakai Bot Telegram Anda (atau pastikan Anda sudah menambahkan `ufw allow 22/tcp`, seluruh port Bot Telegram dari `ss -tulpn`, dan `ufw allow 8080/tcp` sebelum mengaktifkan UFW).

> **Catatan Cloud VPS (Alibaba Cloud / AWS / GCP / Oracle / Biznet / DigitalOcean):** Jika penyedia VPS Anda memiliki menu **Security Group / Cloud Firewall** di panel web, buka juga **TCP Port `8080`** (Inbound) di panel tersebut.

---

## Langkah 4: Unduh Source Code ke Folder Terpisah (`/opt/rajahemat-whatsbot`)

Letakkan project ini di folder khusus yang terpisah dari folder Bot Telegram Anda:

```bash
mkdir -p /opt/rajahemat-whatsbot
cd /opt/rajahemat-whatsbot
git clone URL_REPOSITORI_ANDA.git .
chmod +x scripts/backup.sh scripts/restore.sh
```

*(Jika Anda tidak memakai Git, unggah folder project dari komputer Windows ke `/opt/rajahemat-whatsbot` memakai **WinSCP / FileZilla** — tidak perlu unggah folder `node_modules` dan `vendor`.)*

---

## Langkah 5: Buat File `.env` Khusus Mode IP VPS (Tanpa Domain)

Salin template:

```bash
cd /opt/rajahemat-whatsbot
cp .env.docker.example .env
```

Generate 5 kunci rahasia acak yang kuat:

```bash
echo "APP_KEY=base64:$(openssl rand -base64 32)"
echo "DB_PASSWORD=$(openssl rand -hex 20)"
echo "WAHA_API_KEY=$(openssl rand -hex 24)"
echo "WAHA_WEBHOOK_HMAC_SECRET=$(openssl rand -hex 32)"
echo "BACKUP_ENCRYPTION_KEY=$(openssl rand -hex 32)"
```

Salin hasil 5 kunci tersebut (simpan `BACKUP_ENCRYPTION_KEY` di tempat aman!), lalu buka `.env`:

```bash
nano .env
```

Ubah/pastikan baris-baris berikut sesuai IP VPS dan port pilihan Anda (contoh memakai IP `103.123.45.67` dan port `8080` — **ganti dengan IP VPS Anda!**):

```dotenv
COMPOSE_PROJECT_NAME=rajahemat_whatsbot

APP_NAME="Rajahemat WhatsBOT"
APP_ENV=production
APP_KEY=base64:TEMPEL_APP_KEY_DARI_ATAS
APP_DEBUG=false
APP_URL=http://103.123.45.67:8080
APP_TIMEZONE=UTC

# Wajib 0.0.0.0 agar bisa dibuka dari browser pakai http://IP_VPS:8080
APP_HTTP_BIND=0.0.0.0
APP_HTTP_PORT=8080

LOG_CHANNEL=stderr
LOG_LEVEL=info

DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=rajahemat_bot
DB_USERNAME=rajahemat
DB_PASSWORD=TEMPEL_DB_PASSWORD_DARI_ATAS

SESSION_DRIVER=redis
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
# WAJIB false jika akses memakai http://IP_VPS (tanpa HTTPS/domain)!
# Jika diisi true di HTTP, browser akan menolak cookie sehingga login terus gagal/419.
SESSION_SECURE_COOKIE=false

QUEUE_CONNECTION=redis
CACHE_STORE=redis
REDIS_CLIENT=phpredis
REDIS_HOST=redis
REDIS_PASSWORD=null
REDIS_PORT=6379

FILESYSTEM_DISK=local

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

Simpan & keluar dari `nano` (`Ctrl + O` → `Enter` → `Ctrl + X`), lalu amankan izin file `.env`:

```bash
chmod 600 .env
```

---

## Langkah 6: Build Aset Tampilan Frontend (React + Vite)

Pilih salah satu opsi di bawah ini:

### Opsi A — Jika Node.js 22 sudah terpasang di VPS:

```bash
cd /opt/rajahemat-whatsbot
npm ci
npm run build
```

### Opsi B — Tanpa Install Node.js di VPS (Pakai Container Node Sementara — Paling Aman untuk Multi-Project):

```bash
cd /opt/rajahemat-whatsbot
docker run --rm -v "$(pwd):/app" -w /app node:22-alpine sh -c "npm ci && npm run build"
```

Pastikan muncul tulisan `✓ built in ...s` dan file `public/build/manifest.json` berhasil terbentuk.

---

## Langkah 7: Jalankan Container (Mode IP VPS — Tanpa `docker-compose.prod.yml`)

> **Perhatian:** Karena kita **tidak memakai domain/Caddy HTTPS**, jalankan **hanya** `docker-compose.yml` (JANGAN sertakan `-f docker-compose.prod.yml`, agar tidak memakai port `80`/`443` dan tidak mencari domain SSL).

```bash
cd /opt/rajahemat-whatsbot
docker compose up -d --build
```

Tunggu 2–4 menit pada build pertama, lalu pastikan ke-8 service berjalan normal:

```bash
docker compose ps
```

Anda akan melihat **8 service** berawalan `rajahemat_whatsbot-`: `nginx`, `app`, `worker-high`, `worker-broadcast`, `scheduler`, `waha`, `postgres`, dan `redis`. Bot Telegram lama Anda tetap berjalan tenang tanpa tersentuh!

---

## Langkah 8: Migrasi Database & Buat Akun Pemilik (Owner)

### 8.1 Buat Seluruh Tabel Database

```bash
cd /opt/rajahemat-whatsbot
docker compose exec app php artisan migrate --force
```

### 8.2 Buat Akun Pemilik (Owner) Pertama

Ganti email dan password sesuai keinginan Anda:

```bash
docker compose exec app php artisan tinker --execute="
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

## Langkah 9: Verifikasi Keamanan & Login Dashboard

### 9.1 Pastikan Webhook Internal Terblokir dari Luar

Jalankan di VPS — keduanya **WAJIB mengembalikan `404 Not Found`**:

```bash
curl -I http://127.0.0.1:8080/internal/webhooks/waha
curl -I http://127.0.0.1:8080/index.php/internal/webhooks/waha
```

### 9.2 Buka Dashboard di Browser

1. Buka browser dan ketik alamat: **`http://IP_VPS_ANDA:8080`** (sesuaikan jika memakai port lain).
2. Login menggunakan email & password Owner dari Langkah 8.2.
3. Klik menu **Kesehatan** (`/health`) → tunggu ±1 menit lalu refresh; pastikan banner hijau **Scheduler Aktif & Sehat** menyala.

> **Tips Keamanan Ekstra Tanpa Beli Domain (Opsional — SSH Tunnel):**
> Karena akses langsung `http://IP_VPS:8080` belum terenkripsi HTTPS, hindari login dari Wi-Fi publik terbuka. Jika Anda ingin akses **100% terenkripsi tanpa beli domain**:
> 1. Ubah `APP_HTTP_BIND=127.0.0.1` dan `APP_URL=http://127.0.0.1:8080` di `.env`, lalu `docker compose up -d nginx app`.
> 2. Tutup port `8080` dari publik (`ufw delete allow 8080/tcp`).
> 3. Setiap kali mau membuka dashboard dari laptop/PC, jalankan di PowerShell laptop Anda:
>    ```powershell
>    ssh -L 8080:127.0.0.1:8080 root@IP_VPS_ANDA
>    ```
> 4. Buka **`http://127.0.0.1:8080`** di browser laptop — trafik sepenuhnya terenkripsi melalui SSH dan dashboard tidak terlihat sama sekali dari internet publik!

---

## Langkah 10: Uji WAHA & Hubungkan Nomor WhatsApp Bisnis

1. *(Opsional pra-pilot)* Uji 2 sesi WAHA Core:
   ```bash
   cd /opt/rajahemat-whatsbot
   docker compose exec app php artisan waha:spike-verify --sessions=rajahemat_cs_1,rajahemat_cs_2
   ```
2. Di dashboard, buka menu **Nomor WA & QR** (`/accounts`):
   - Klik tambah nomor (mis. Label `CS 1`, Session `rajahemat_cs_1`, Nomor Diharapkan `+628...`).
   - Klik **Lihat QR**, pindai pakai HP WhatsApp Bisnis yang sesuai.
   - Setelah status `Working` dan nomor cocok, klik **Konfirmasi & Aktifkan Nomor**.
3. Masuk ke **Konfigurasi Bot** → isi Jam Operasional WIB, Menu Utama (Root), dan Keyword → klik **Validasi & Terbitkan**.
4. Masuk ke **Katalog Produk** → tambahkan daftar produk aktif Anda.

---

## Langkah 11: Pasang Backup Harian Otomatis (Mode IP / Tanpa `docker-compose.prod.yml`)

Karena kita memakai `docker-compose.yml` saja (bukan `prod.yml`), kita tambahkan `COMPOSE_CMD="docker compose -f docker-compose.yml"` di file konfigurasi backup agar skrip [backup.sh](file:///e:/Project/WhatsBOT/scripts/backup.sh) dan [restore.sh](file:///e:/Project/WhatsBOT/scripts/restore.sh) berjalan mulus:

```bash
{
  grep '^BACKUP_ENCRYPTION_KEY=' /opt/rajahemat-whatsbot/.env
  echo 'COMPOSE_CMD="docker compose -f docker-compose.yml"'
} > /etc/rajahemat-backup.env
chmod 600 /etc/rajahemat-backup.env
```

Tes backup manual 1 kali:

```bash
set -a && . /etc/rajahemat-backup.env && set +a
cd /opt/rajahemat-whatsbot
./scripts/backup.sh /var/backups/rajahemat-whatsbot
ls -lh /var/backups/rajahemat-whatsbot
```

Pasang cron harian (jalan tiap jam 02:00 WIB / 19:00 UTC) tanpa menghapus cron Bot Telegram Anda yang sudah ada:

```bash
crontab -e
```

Tambahkan baris ini di paling bawah, lalu simpan (`Ctrl + O`, `Enter`, `Ctrl + X`):

```cron
0 19 * * * bash -c 'set -a; . /etc/rajahemat-backup.env; set +a; cd /opt/rajahemat-whatsbot && ./scripts/backup.sh /var/backups/rajahemat-whatsbot' >> /var/log/rajahemat-backup.log 2>&1
```

---

## Contekan Harian (Update, Log, Restore & Troubleshooting)

### Update Kode Baru
```bash
cd /opt/rajahemat-whatsbot
git pull origin main
docker run --rm -v "$(pwd):/app" -w /app node:22-alpine sh -c "npm ci && npm run build"
docker compose up -d --build
docker compose exec app php artisan migrate --force
```

### Cek Log Khusus WhatsBOT (Tidak Tercampur Log Bot Telegram)
```bash
cd /opt/rajahemat-whatsbot
docker compose logs -f --tail=100 app
docker compose logs -f --tail=100 worker-high
docker compose logs -f --tail=100 worker-broadcast
docker compose logs -f --tail=100 waha
```

### Restore Backup Jika Diperlukan (DR < 15 Menit)
```bash
set -a && . /etc/rajahemat-backup.env && set +a
cd /opt/rajahemat-whatsbot
./scripts/restore.sh \
  /var/backups/rajahemat-whatsbot/pg_TANGGAL.dump.enc \
  /var/backups/rajahemat-whatsbot/media_TANGGAL.tar.gz.enc
```
*(Otomatis menghentikan pengiriman, memulihkan DB + media, membersihkan cache Redis, dan menjalankan `app:post-restore-lock` — tanpa menyentuh Bot Telegram Anda.)*

### Troubleshooting Cepat

| Gejala | Penyebab | Solusi |
| --- | --- | --- |
| Login selalu balik ke halaman login / error `419 Page Expired` | `SESSION_SECURE_COOKIE` masih `true` padahal memakai `http://IP_VPS` | Ubah `SESSION_SECURE_COOKIE=false` di `.env`, lalu jalankan `docker compose up -d app` |
| Error `Bind for 0.0.0.0:8080 failed: port is already allocated` | Port `8080` sudah dipakai Bot Telegram atau service lain | Ganti `APP_HTTP_PORT=8090` dan `APP_URL=http://IP_VPS:8090` di `.env`, buka port `8090` di UFW, lalu `docker compose up -d` |
| Halaman blank / error `Vite manifest not found` | Belum menjalankan `npm run build` sebelum `docker compose up --build` | Jalankan Langkah 6 (Opsi A atau B) lalu `docker compose up -d --build` |
| VPS terasa lambat / container tiba-tiba restart saat 2 bot jalan | RAM VPS penuh (OOM) | Pastikan Swap 2 GB sudah aktif (`free -h`) dan `WAHA_DEFAULT_ENGINE=GOWS` (jangan `WEBJS`) |
| QR WhatsApp tidak muncul pada engine `GOWS` | Kendala kompatibilitas `GOWS` di VPS | Ganti `WAHA_DEFAULT_ENGINE=NOWEB` di `.env`, lalu `docker compose up -d waha` |

---

## Lampiran Opsional: Jika Suatu Saat Anda Membeli Domain & Ingin HTTPS

Jika suatu hari Anda memutuskan menambahkan subdomain (mis. `bot.rajahemat.id`) dan port `80`/`443` VPS tidak dipakai project lain:
1. Arahkan DNS A Record `bot.rajahemat.id` → IP VPS Anda.
2. Di `.env`, ubah `APP_DOMAIN=bot.rajahemat.id`, `APP_URL=https://bot.rajahemat.id`, `SESSION_SECURE_COOKIE=true`.
3. Jalankan dengan override Caddy HTTPS: `docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build`.
4. Hapus baris `COMPOSE_CMD=...` di `/etc/rajahemat-backup.env` agar backup memakai default `prod.yml`.
