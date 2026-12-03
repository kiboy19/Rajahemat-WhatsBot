#!/usr/bin/env bash
set -euo pipefail

# Daily encrypted backup for PostgreSQL 16 + private_media volume (14-day retention)
# Usage: BACKUP_ENCRYPTION_KEY="..." ./scripts/backup.sh [backup_dir]

BACKUP_DIR="${1:-/var/backups/rajahemat-whatsbot}"
TIMESTAMP="$(date -u +%Y%m%dT%H%M%SZ)"
COMPOSE_CMD="${COMPOSE_CMD:-docker compose -f docker-compose.yml -f docker-compose.prod.yml}"

# Load DB_USERNAME / DB_DATABASE from .env if not already exported
if [ -f .env ]; then
  DB_USERNAME="${DB_USERNAME:-$(grep -E '^DB_USERNAME=' .env | head -n1 | cut -d= -f2- | tr -d '"' || true)}"
  DB_DATABASE="${DB_DATABASE:-$(grep -E '^DB_DATABASE=' .env | head -n1 | cut -d= -f2- | tr -d '"' || true)}"
fi

: "${BACKUP_ENCRYPTION_KEY:?ERROR: BACKUP_ENCRYPTION_KEY environment variable is required}"
DB_USER="${DB_USERNAME:-rajahemat}"
DB_NAME="${DB_DATABASE:-rajahemat_bot}"

umask 077
mkdir -p "${BACKUP_DIR}"

PG_FILE="${BACKUP_DIR}/pg_${TIMESTAMP}.dump.enc"
MEDIA_FILE="${BACKUP_DIR}/media_${TIMESTAMP}.tar.gz.enc"

echo "[backup] Starting encrypted PostgreSQL dump (${TIMESTAMP})..."
${COMPOSE_CMD} exec -T postgres pg_dump -U "${DB_USER}" -d "${DB_NAME}" -Fc \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 100000 -salt -pass env:BACKUP_ENCRYPTION_KEY -out "${PG_FILE}"
(cd "${BACKUP_DIR}" && sha256sum "$(basename "${PG_FILE}")" > "$(basename "${PG_FILE}").sha256")

echo "[backup] Starting encrypted private_media archive (${TIMESTAMP})..."
${COMPOSE_CMD} exec -T app tar -czf - -C /var/www/html/storage/app private_media \
  | openssl enc -aes-256-cbc -pbkdf2 -iter 100000 -salt -pass env:BACKUP_ENCRYPTION_KEY -out "${MEDIA_FILE}"
(cd "${BACKUP_DIR}" && sha256sum "$(basename "${MEDIA_FILE}")" > "$(basename "${MEDIA_FILE}").sha256")

echo "[backup] Pruning backups older than 14 days..."
find "${BACKUP_DIR}" -type f \( -name "*.enc" -o -name "*.sha256" \) -mtime +14 -delete

echo "[backup] Completed successfully: ${PG_FILE} and ${MEDIA_FILE}"
