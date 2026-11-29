#!/usr/bin/env bash
# Smoke: admin backup download via HTTP returns a non-empty zip (Docker layout).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${BIRKLY_SMOKE_PORT:-8099}"
IMAGE="${BIRKLY_DOCKER_IMAGE:-birkly-backup-smoke:local}"
ADMIN_EMAIL="${BIRKLY_SMOKE_ADMIN_EMAIL:-admin@localhost}"
ADMIN_PASSWORD="${BIRKLY_SMOKE_ADMIN_PASSWORD:-BackupSmokeTest123!}"

if ! command -v docker >/dev/null 2>&1; then
  echo "SKIP docker-backup-smoke: docker not installed"
  exit 0
fi

if [ -z "${BIRKLY_DOCKER_IMAGE:-}" ]; then
  echo "Building local image ${IMAGE}..."
  docker build -t "${IMAGE}" "${ROOT}" >/dev/null
fi

cleanup() {
  docker rm -f birkly-backup-smoke 2>/dev/null || true
  rm -f "${COOKIE_JAR:-}" 2>/dev/null || true
  rm -rf "${SMOKE_DIR:-}" 2>/dev/null || true
}
trap cleanup EXIT

cleanup
SMOKE_DIR="$(mktemp -d -t birkly-backup-smoke.XXXXXX)"
BACKUP_ZIP="${SMOKE_DIR}/backup.zip"
COOKIE_JAR="${SMOKE_DIR}/cookies.txt"

docker run -d --name birkly-backup-smoke -p "${PORT}:80" -e BIRKLY_DATA=/app/data "${IMAGE}" >/dev/null
for i in $(seq 1 60); do
  if curl -fsS "http://127.0.0.1:${PORT}/api/health.php" >/dev/null 2>&1; then
    break
  fi
  sleep 1
done

curl -fsS "http://127.0.0.1:${PORT}/api/health.php" >/dev/null

docker exec -e BIRKLY_ADMIN_PASSWORD="${ADMIN_PASSWORD}" birkly-backup-smoke \
  php /app/scripts/create-default-user.php --email="${ADMIN_EMAIL}" >/dev/null

docker exec birkly-backup-smoke sh -c \
  'mkdir -p /app/data/content/collections/smoke/entries && printf %s "{\"id\":\"e1\",\"title\":\"smoke-backup-marker\"}\n" > /app/data/content/collections/smoke/entries/e1.json'

LOGIN_BODY="$(curl -fsS -c "${COOKIE_JAR}" -b "${COOKIE_JAR}" \
  -H 'Content-Type: application/json' \
  -d "{\"email\":\"${ADMIN_EMAIL}\",\"password\":\"${ADMIN_PASSWORD}\"}" \
  "http://127.0.0.1:${PORT}/api/users.php?action=login")"
if ! echo "${LOGIN_BODY}" | grep -q '"status":"ok"'; then
  echo "docker-backup-smoke: FAIL login: ${LOGIN_BODY}" >&2
  exit 1
fi

HTTP_CODE="$(curl -sS -c "${COOKIE_JAR}" -b "${COOKIE_JAR}" -o "${BACKUP_ZIP}" -w '%{http_code}' \
  "http://127.0.0.1:${PORT}/api/backup.php?action=backup")"
SIZE="$(wc -c < "${BACKUP_ZIP}" | tr -d ' ')"

if [ "${HTTP_CODE}" != "200" ]; then
  echo "docker-backup-smoke: FAIL HTTP ${HTTP_CODE}: $(head -c 500 "${BACKUP_ZIP}")" >&2
  exit 1
fi
if [ "${SIZE}" -lt 50 ]; then
  echo "docker-backup-smoke: FAIL zip too small (${SIZE} bytes)" >&2
  exit 1
fi

LISTING="$(unzip -l "${BACKUP_ZIP}" 2>/dev/null || true)"
if ! grep -q 'content/collections/smoke/entries/e1.json' <<<"${LISTING}"; then
  echo "docker-backup-smoke: FAIL zip missing smoke entry" >&2
  printf '%s\n' "${LISTING}" >&2
  exit 1
fi

echo "docker-backup-smoke: PASS (http=${HTTP_CODE}, size=${SIZE})"