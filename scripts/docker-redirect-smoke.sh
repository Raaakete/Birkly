#!/usr/bin/env bash
# Smoke: Docker port mapping preserves redirects (README docker run -p HOST:80).
# Usage: ./scripts/docker-redirect-smoke.sh [host_port]
# Requires docker and curl. Exits 0 with SKIP when docker is missing.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
PORT="${1:-18080}"
IMAGE="${DOCKER_REDIRECT_SMOKE_IMAGE:-birkly-redirect-smoke:local}"

if ! command -v docker >/dev/null 2>&1; then
  echo "SKIP docker-redirect-smoke: docker not installed"
  exit 0
fi

docker build -t "$IMAGE" "$ROOT" >/dev/null
cid="$(docker run -d --rm -p "${PORT}:80" "$IMAGE")"
trap 'docker stop "$cid" >/dev/null 2>&1 || true' EXIT

for _ in $(seq 1 40); do
  if curl -fsS "http://127.0.0.1:${PORT}/api/health.php" >/dev/null 2>&1; then
    break
  fi
  sleep 1
done

fetch_redirect() {
  local url="$1"
  local headers
  headers="$(curl -sS -D - -o /dev/null "$url" || true)"
  local code loc
  code="$(printf '%s' "$headers" | awk 'NR==1 {print $2}')"
  loc="$(printf '%s' "$headers" | awk -F': ' 'tolower($1)=="location" {sub(/\r$/,""); print $2}' | tail -1)"
  printf '%s|%s' "$code" "$loc"
}

location_ok_for_port() {
  local loc="$1"
  if [[ -z "$loc" ]]; then
    return 1
  fi
  if [[ "$loc" == /* ]]; then
    return 0
  fi
  if [[ "$loc" == *":${PORT}"* ]] || [[ "$loc" == *":${PORT}/"* ]]; then
    return 0
  fi
  return 1
}

check_redirect() {
  local label="$1"
  local url="$2"
  local line
  line="$(fetch_redirect "$url")"
  local code="${line%%|*}"
  local loc="${line#*|}"
  if [[ "$code" != "301" && "$code" != "302" && "$code" != "303" && "$code" != "307" && "$code" != "308" ]]; then
    echo "FAIL $label: expected redirect, got HTTP ${code:-?} (url=$url)"
    return 1
  fi
  if ! location_ok_for_port "$loc"; then
    echo "FAIL $label: need relative Location or :${PORT} in URL, got ${loc:-<empty>}"
    return 1
  fi
  echo "OK  $label ($loc)"
  return 0
}

fail=0
check_redirect 'GET /' "http://127.0.0.1:${PORT}/" || fail=1
check_redirect 'GET /' "http://localhost:${PORT}/" || fail=1
check_redirect 'GET /admin' "http://127.0.0.1:${PORT}/admin" || fail=1

exit "$fail"