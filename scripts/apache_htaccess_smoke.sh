#!/usr/bin/env bash
# Smoke-test .htaccess on real Apache (mod_rewrite + mod_headers, AllowOverride All).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CONTAINER="birkly-apache-htaccess-smoke-$$"
IMAGE="${BIRKLY_APACHE_IMAGE:-php:8.3-apache}"

cleanup() {
  docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
}
trap cleanup EXIT

mkdir -p "$ROOT/media"
echo 'apache-smoke' >"$ROOT/media/apache-smoke.txt"

docker run -d --name "$CONTAINER" -v "$ROOT:/var/www/html:ro" "$IMAGE" >/dev/null
docker exec "$CONTAINER" bash -c '
  set -e
  a2enmod rewrite headers >/dev/null
  sed -i "s/AllowOverride None/AllowOverride All/g" /etc/apache2/apache2.conf
  apache2ctl graceful
'

check() {
  local path="$1"
  local code
  code="$(docker exec "$CONTAINER" curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1${path}")"
  if [[ "$code" == "500" ]]; then
    echo "FAIL: ${path} returned HTTP 500" >&2
    docker exec "$CONTAINER" curl -s "http://127.0.0.1${path}" | head -c 400 >&2 || true
    exit 1
  fi
  echo "ok ${path} -> ${code}"
}

check "/"
check "/api/csrf.php"
check "/media/apache-smoke.txt"

echo "apache_htaccess_smoke: PASS"