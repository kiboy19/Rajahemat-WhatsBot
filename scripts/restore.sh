#!/usr/bin/env bash
set -euo pipefail

# Safe DR restore script:
# 1) Stops nginx, workers, and scheduler FIRST (prevents lock contention and unintended outbound sends)
# 2) Verifies portable SHA-256 checksums & decrypts backups
# 3) Restores PostgreSQL & private_media
# 4) Clears stale Redis cache & runs `php artisan app:post-restore-lock` BEFORE restarting nginx/workers
#
# Usage: BACKUP_ENCRYPTION_KEY="..." ./scripts/restore.sh <pg_dump.enc> [media.tar.gz.enc]

PG_FILE="${1:?Usage: restore.sh <pg_dump.enc> [media.tar.gz.enc]}"
MEDIA_FILE="${2:-}"
COMPOSE_CMD="${COMPOSE_CMD:-docker compose -f docker-compose.yml -f docker-compose.prod.yml}"

if [ -f .env ]; then
  DB_USERNAME="${DB_USERNAME:-$(grep -E '^DB_USERNAME=' .env | head -n1 | cut -d= -f2- | tr -d '"' || true)}"
  DB_DATABASE="${DB_DATABASE:-$(grep -E '^DB_DATABASE=' .env | head -n1 | cut -d= -f2- | tr -d '"' || true)}"
fi

: "${BACKUP_ENCRYPTION_KEY:?ERROR: BACKUP_ENCRYPTION_KEY environment variable is required}"
DB_USER="${DB_USERNAME:-rajahemat}"
DB_NAME="${DB_DATABASE:-rajahemat_bot}"

if [ -f "${PG_FILE}.sha256" ]; then
  echo "[restore] Verifying PostgreSQL backup checksum..."
  (cd "$(dirname "${PG_FILE}")" && sha256sum -c "$(basename "${PG_FILE}.sha256")")
fi

if [ -n "${MEDIA_FILE}" ] && [ -f "${MEDIA_FILE}.sha256" ]; then
  echo "[restore] Verifying media backup checksum..."
  (cd "$(dirname "${MEDIA_FILE}")" && sha256sum -c "$(basename "${MEDIA_FILE}.sha256")")
fi

echo "[restore] Stopping nginx, worker-high, worker-broadcast, and scheduler BEFORE restore..."
${COMPOSE_CMD} stop nginx worker-high worker-broadcast scheduler

echo "[restore] Decrypting and restoring PostgreSQL database (${DB_NAME})..."
openssl enc -d -aes-256-cbc -pbkdf2 -iter 100000 -pass env:BACKUP_ENCRYPTION_KEY -in "${PG_FILE}" \
  | ${COMPOSE_CMD} exec -T postgres pg_restore -U "${DB_USER}" -d "${DB_NAME}" --clean --if-exists --no-owner

if [ -n "${MEDIA_FILE}" ]; then
  echo "[restore] Decrypting and restoring private_media volume..."
  openssl enc -d -aes-256-cbc -pbkdf2 -iter 100000 -pass env:BACKUP_ENCRYPTION_KEY -in "${MEDIA_FILE}" \
    | ${COMPOSE_CMD} exec -T app tar -xzf - -C /var/www/html/storage/app
fi

echo "[restore] Clearing stale Redis snapshot cache..."
${COMPOSE_CMD} exec -T app php artisan cache:clear

echo "[restore] Applying mandatory post-restore lock BEFORE restarting nginx and workers..."
${COMPOSE_CMD} exec -T app php artisan app:post-restore-lock

echo "[restore] Restarting nginx, worker-high, worker-broadcast, and scheduler..."
${COMPOSE_CMD} start nginx worker-high worker-broadcast scheduler

echo "[restore] DONE. Next steps for Owner (< 15 minutes):"
echo "  1. Open /health and verify Scheduler Heartbeat is green."
echo "  2. Open /accounts, verify each WhatsApp number (re-scan QR if needed), then click 'Konfirmasi & Aktifkan Nomor'."
echo "  3. Open /campaigns to review any paused ('post_restore_lock') campaigns before resuming."
