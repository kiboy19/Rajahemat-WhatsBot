# Runbook Deployment Produksi, Backup/Restore (DR) & Pilot — Rajahemat WhatsBOT

Panduan operasional resmi untuk menjalankan, mengamankan, mencadangkan, dan memulihkan platform **Rajahemat Multi-Number WhatsApp Bot** di VPS produksi (target pemulihan < 15 menit).

---

## 1. Prasyarat VPS & Konfigurasi `.env`

- **Spesifikasi Minimal VPS:** 2 vCPU / 4 GB RAM / 40 GB SSD untuk engine WAHA `GOWS` atau `NOWEB` (4 vCPU / 8 GB RAM jika terpaksa memakai `WEBJS`).
- **Software:** Docker Engine + Docker Compose v2, Node.js 22+ (untuk build aset Vite ke `public/build`), OpenSSL, firewall (`ufw`) hanya membuka port `22`, `80`, dan `443`.
- Salin `.env.docker.example` menjadi `.env` dan pastikan seluruh nilai berikut terisi unik & kuat:
  - `APP_KEY` (`php artisan key:generate`)
  - `APP_DOMAIN` (domain HTTPS produksi, mis. `bot.rajahemat.id`)
  - `APP_URL=https://bot.rajahemat.id`
  - `APP_DEBUG=false`, `SESSION_SECURE_COOKIE=true`
  - `DB_PASSWORD`, `WAHA_API_KEY`, `WAHA_WEBHOOK_HMAC_SECRET`, `BACKUP_ENCRYPTION_KEY`
  - `WAHA_PINNED_IMAGE=devlikeapro/waha:2026.6.1`, `WAHA_DEFAULT_ENGINE=GOWS`

---

## 2. Deployment Produksi (Build Frontend + HTTPS Caddy + Isolasi Jaringan Internal)

Karena `/public/build` tidak di-commit ke Git dan `./public` di-mount ke container `nginx`, wajib jalankan build aset Vite terlebih dahulu pada host (atau via container Node) sebelum menyalakan stack:

```bash
npm ci && npm run build
docker compose -f docker-compose.yml -f docker-compose.prod.yml up -d --build
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan migrate --force
```

Verifikasi batas keamanan publik:
```bash
# Wajib mengembalikan 404 dari internet publik:
curl -I https://${APP_DOMAIN}/internal/webhooks/waha
curl -I https://${APP_DOMAIN}/index.php/internal/webhooks/waha
```

---

## 3. Verifikasi 2 Sesi WAHA Core (Pra-Pilot)

Sebelum menambahkan nomor bisnis asli, jalankan uji spike 2 sesi pada lingkungan staging/VPS:
```bash
docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app \
  php artisan waha:spike-verify --sessions=rajahemat_cs_1,rajahemat_cs_2
```
Pastikan kedua sesi (`GOWS`, fallback `NOWEB`) mendukung QR, kirim teks & gambar+caption, `message`/`message.any`/`message.ack`/`session.status`, resolusi `@lid`, dan `getRecentChatMessages`.

---

## 4. Backup Harian Terenkripsi (Retensi 14 Hari)

Pasang cron harian pada host VPS (02:00 WIB / 19:00 UTC), menyimpan `BACKUP_ENCRYPTION_KEY` di file root-only (`chmod 600 /etc/rajahemat-backup.env`). Gunakan `set -a` agar seluruh variabel ter-export ke subproses `openssl`:

```cron
0 19 * * * bash -c 'set -a; . /etc/rajahemat-backup.env; set +a; cd /opt/rajahemat-whatsbot && ./scripts/backup.sh /var/backups/rajahemat-whatsbot' >> /var/log/rajahemat-backup.log 2>&1
```

Sinkronkan folder `/var/backups/rajahemat-whatsbot` (termasuk file `.sha256` yang memakai nama file relatif portabel) ke object storage / server cadangan terpisah setiap hari.

---

## 5. Prosedur Pemulihan Bencana (DR Restore < 15 Menit)

**Dilarang menyalakan nginx/worker sebelum `app:post-restore-lock` selesai!** Gunakan skrip resmi:

```bash
set -a && . /etc/rajahemat-backup.env && set +a
./scripts/restore.sh \
  /var/backups/rajahemat-whatsbot/pg_YYYYMMDDTHHMMSSZ.dump.enc \
  /var/backups/rajahemat-whatsbot/media_YYYYMMDDTHHMMSSZ.tar.gz.enc
```

Skrip `scripts/restore.sh` secara otomatis:
1. Menghentikan `nginx`, `worker-high`, `worker-broadcast`, dan `scheduler`.
2. Memverifikasi checksum `.sha256` & mendekripsi arsip PostgreSQL + `private_media`.
3. Menjalankan `pg_restore` dan ekstraksi volume media privat.
4. Membersihkan cache Redis (`php artisan cache:clear`) agar snapshot lama tidak terbaca.
5. Menjalankan **`php artisan app:post-restore-lock`** (mengunci semua akun `requires_manual_verification = true` dan menjeda seluruh kampanye `running`/`queued` dengan alasan `post_restore_lock`).
6. Menyalakan kembali `nginx`, worker, & scheduler dengan aman.

**Checklist Pemilik Pasca-Restore:**
1. Buka `/health` → pastikan **Scheduler Aktif & Sehat** dan status semua nomor tampil.
2. Buka `/accounts` → verifikasi nomor terhubung pada tiap sesi (pindai ulang QR bila diperlukan), lalu klik **Konfirmasi & Aktifkan Nomor**.
3. Buka `/campaigns` → tinjau kampanye berstatus **Dijeda (`post_restore_lock`)** sebelum memutuskan Lanjutkan atau Batalkan.

---

## 6. Prosedur Darurat Menghentikan Broadcast (< 1 Menit)

- **Via Dashboard (Utama):** Buka `/campaigns/{id}` → klik **Jeda Kampanye** atau **Batalkan Kampanye**.
- **Via CLI (Jika dashboard tidak dapat diakses):**
  ```bash
  docker compose -f docker-compose.yml -f docker-compose.prod.yml exec app php artisan app:post-restore-lock
  ```
  Perintah ini segera mengunci seluruh kiriman keluar dan menjeda semua kampanye aktif/antre secara atomik.
