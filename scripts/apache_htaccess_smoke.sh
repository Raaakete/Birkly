#!/usr/bin/env bash
# Smoke-test .htaccess on real Apache (mod_rewrite + mod_headers, AllowOverride All).
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CONTAINER="birkly-apache-htaccess-smoke-$$"
IMAGE="${BIRKLY_APACHE_IMAGE:-php:8.1-apache}"
SMOKE_ROOT="$(mktemp -d /tmp/birkly-apache-smoke-XXXXXX)"

cleanup() {
  docker rm -f "$CONTAINER" >/dev/null 2>&1 || true
  rm -rf "$SMOKE_ROOT" 2>/dev/null || true
}
trap cleanup EXIT

tar -C "$ROOT" --exclude='.git' -cf - . | tar -C "$SMOKE_ROOT" -xf -
mkdir -p "$SMOKE_ROOT/media" "$SMOKE_ROOT/logs" "$SMOKE_ROOT/settings" "$SMOKE_ROOT/content/project"
echo 'apache-smoke' >"$SMOKE_ROOT/media/apache-smoke.txt"
echo '<!DOCTYPE html><html><head><title>blog</title></head><body><p>apache smoke blog</p></body></html>' \
  >"$SMOKE_ROOT/content/project/blog.html"
ln -sfn content/project "$SMOKE_ROOT/project"
mkdir -p "$SMOKE_ROOT/temp"
echo '.birkly-apache-fieldtype-probe{color:red}' >"$SMOKE_ROOT/temp/fieldtypes-deadbeef.css"
echo '{"secret":true}' >"$SMOKE_ROOT/temp/secret.json"
mkdir -p "$SMOKE_ROOT/cms"
tar -C "$ROOT" --exclude='.git' -cf - . | tar -C "$SMOKE_ROOT/cms" -xf -
mkdir -p "$SMOKE_ROOT/cms/media" "$SMOKE_ROOT/cms/logs" "$SMOKE_ROOT/cms/settings" "$SMOKE_ROOT/cms/content/project"
ln -sfn content/project "$SMOKE_ROOT/cms/project"
mkdir -p "$SMOKE_ROOT/cms/temp"
echo '.birkly-apache-fieldtype-probe{color:red}' >"$SMOKE_ROOT/cms/temp/fieldtypes-deadbeef.css"
echo '{"secret":true}' >"$SMOKE_ROOT/cms/temp/secret.json"
cat >"$SMOKE_ROOT/settings/hosting.json" <<'JSON'
{
  "schema_version": 2,
  "cms_base_url": "http://127.0.0.1/",
  "public_site_mode": "project",
  "public_site_url": "http://127.0.0.1/",
  "same_host_landing": "public",
  "strict_admin_host": false
}
JSON

docker run -d --name "$CONTAINER" -v "$SMOKE_ROOT:/var/www/html" "$IMAGE" >/dev/null
docker exec "$CONTAINER" bash -c '
  set -e
  a2enmod rewrite headers >/dev/null
  sed -i "s/AllowOverride None/AllowOverride All/g" /etc/apache2/apache2.conf
  apache2ctl graceful
'

expect_code() {
  local path="$1"
  local want="$2"
  local code
  code="$(docker exec "$CONTAINER" curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1${path}")"
  if [[ "$code" == "500" ]]; then
    echo "FAIL: ${path} returned HTTP 500" >&2
    docker exec "$CONTAINER" curl -s "http://127.0.0.1${path}" | head -c 400 >&2 || true
    exit 1
  fi
  if [[ "$code" != "$want" ]]; then
    echo "FAIL: ${path} expected HTTP ${want}, got ${code}" >&2
    exit 1
  fi
  echo "ok ${path} -> ${code}"
}

expect_code "/" "200"
expect_code "/blog.html" "200"
expect_code "/api/csrf.php" "200"
expect_code "/media/apache-smoke.txt" "200"
unknown_body="$(docker exec "$CONTAINER" curl -s "http://127.0.0.1/no-such-path-9a00")"
unknown_code="$(docker exec "$CONTAINER" curl -s -o /dev/null -w "%{http_code}" "http://127.0.0.1/no-such-path-9a00")"
if echo "$unknown_body" | grep -q 'apache smoke blog'; then
  echo "FAIL: unknown path must not serve project blog.html" >&2
  exit 1
fi
if [[ "$unknown_code" != "404" ]] && ! echo "$unknown_body" | grep -qi 'not found'; then
  echo "FAIL: unknown path expected HTTP 404 or Not found body, got ${unknown_code}" >&2
  exit 1
fi
echo "ok /no-such-path-9a00 -> ${unknown_code} (not blog)"

for denied in /settings/ /users/ /content/ /private-files/ /backups/ /data/ /logs/; do
  expect_code "$denied" "403"
done

expect_code "/temp/fieldtypes-deadbeef.css" "200"
expect_code "/temp/secret.json" "403"
expect_code "/cms/temp/fieldtypes-deadbeef.css" "200"
expect_code "/cms/temp/secret.json" "403"

echo "apache_htaccess_smoke: PASS"