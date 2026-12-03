#!/usr/bin/env bash
set -euo pipefail

# Safe DR restore script:
# 1) Stops workers & scheduler FIRST (prevents any unintended outbound message)
# 2) Verifies SHA-256 checksums & decrypts backups
# 3) Restores PostgreSQL & private_media
# 4) Runs `php artisan app:post-restore-lock` BEFORE restarting workers/scheduler
#
# Usage: BACKUP_ENCRYPTION_KEY="..." ./scripts/restore.sh <pg_dump.enc> [media.tar.gz.enc]

PG_FILE="${1:?Usage: restore.sh <pg_dump.enc> [media.tar.gz.enc]}"
MEDIA_FILE="${2:-}"
COMPOSE_CMD="${COMPOSE_CMD:-docker compose -f docker-compose.yml -f docker-compose.prod.yml}"

: "${BACKUP_ENCRYPTION_KEY:?ERROR: BACKUP_ENCRYPTION_KEY environment variable is required}"
DB_USER="${DB_USERNAME:-rajahemat}"
DB_NAME="${DB_DATABASE:-rajahemat_bot}"

if [ -f "${PG_FILE}.sha256" ]; then
  echo "[restore] Verifying PostgreSQL backup checksum..."
  sha256sum -c "${PG_FILE}.sha256"
fi

if [ -n "${MEDIA_FILE}" ] && [ -f "${MEDIA_FILE}.sha256" ]; then
  echo "[restore] Verifying media backup checksum..."
  sha256sum -c "${MEDIA_FILE}.sha256"
fi

echo "[restore] Stopping worker-high, worker-broadcast, and scheduler BEFORE restore..."
${COMPOSE_CMD} stop worker-high worker-broadcast scheduler

echo "[restore] Decrypting and restoring PostgreSQL database (${DB_NAME})..."
openssl enc -d -aes-256-cbc -pbkdf2 -iter 100000 -pass env:BACKUP_ENCRYPTION_KEY -in "${PG_FILE}" \
  | ${COMPOSE_CMD} exec -T postgres pg_restore -U "${DB_USER}" -d "${DB_NAME}" --clean --if-exists --no-owner

if [ -n "${MEDIA_FILE}" ]; then
  echo "[restore] Decrypting and restoring private_media volume..."
  openssl enc -d -aes-256-cbc -pbkdf2 -iter 100000 -pass env:BACKUP_ENCRYPTION_KEY -in "${MEDIA_FILE}" \
    | ${COMPOSE_CMD} exec -T app tar -xzf - -C /var/www/html/storage/app
fi

echo "[restore] Applying mandatory post-restore lock BEFORE restarting workers..."
${COMPOSE_CMD} exec -T app php artisan app:post-restore-lock

echo "[restore] Restarting worker-high, worker-broadcast, and scheduler..."
${COMPOSE_CMD} start worker-high worker-broadcast scheduler

echo "[restore] DONE. Next steps for Owner (< 15 minutes):"
echo "  1. Open /health and verify Scheduler Heartbeat is green."
echo "  2. Open /accounts, verify each WhatsApp number (re-scan QR if needed), then click 'Konfirmasi & Aktifkan Nomor'."
echo "  3. Open /campaigns to review any paused ('post_restore_lock') campaigns before resuming."
