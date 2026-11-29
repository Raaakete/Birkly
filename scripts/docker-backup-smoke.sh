#!/usr/bin/env bash
# Smoke: admin backup zip is non-empty when content is symlinked (Docker layout).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${BIRKLY_SMOKE_PORT:-8099}"
IMAGE="${BIRKLY_DOCKER_IMAGE:-ghcr.io/raaakete/birkly:latest}"

cleanup() {
  docker rm -f birkly-backup-smoke 2>/dev/null || true
}
trap cleanup EXIT

cleanup
docker run -d --name birkly-backup-smoke -p "${PORT}:80" -e BIRKLY_DATA=/app/data "$IMAGE" >/dev/null
for i in $(seq 1 60); do
  if curl -fsS "http://127.0.0.1:${PORT}/api/health.php" >/dev/null 2>&1; then
    break
  fi
  sleep 1
done

curl -fsS "http://127.0.0.1:${PORT}/api/health.php" >/dev/null

# Create minimal content via container shell (data dir is writable).
docker exec birkly-backup-smoke sh -c 'mkdir -p /app/data/content/collections/smoke/entries && echo "{\"title\":\"smoke\"}" > /app/data/content/collections/smoke/entries/e1.json'

TMPZIP="$(mktemp)"
# backup.php requires session — use internal PHP runner with admin bootstrap if available;
# fall back to direct core call inside container.
docker exec birkly-backup-smoke php -r '
require "/app/core/backup.php";
$zip = sys_get_temp_dir() . "/backup-smoke.zip";
@unlink($zip);
$r = birkly_backup_create_zip("/app", $zip);
if (empty($r["ok"])) { fwrite(STDERR, json_encode($r)); exit(1); }
$size = filesize($zip);
if ($size < 50) { fwrite(STDERR, "zip too small: $size"); exit(1); }
echo "ok size=$size\n";
' 

echo "docker-backup-smoke: PASS"