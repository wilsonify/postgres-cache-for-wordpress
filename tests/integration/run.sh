#!/usr/bin/env bash
# Run Postgres Cache integration tests against real WordPress 7.2,
# WooCommerce 11.4.1, PostgreSQL 18 and pg4wp, using throwaway Docker
# containers.
#
# Requirements: Docker and the shop WordPress image (local or pullable), which
# contains WordPress 7.2, WooCommerce 11.4.1 and pg4wp:
#   WORDPRESS_IMAGE=ghcr.io/wilsonify/renewed-renaissance-woocommerce:php8.4.29-wp7.2-wc11.4.1-20261226-pg4wp
# Override WORDPRESS_IMAGE or POSTGRES_IMAGE to run elsewhere.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
IMAGE="${WORDPRESS_IMAGE:-ghcr.io/wilsonify/renewed-renaissance-woocommerce:php8.4.29-wp7.2-wc11.4.1-20261226-pg4wp}"
PG_IMAGE="${POSTGRES_IMAGE:-postgres:18.4}"
PG_NAME="pgcache-it-pg"
WP_NAME="pgcache-it-wp"
NET_NAME="pgcache-it-net"

if ! command -v docker >/dev/null 2>&1; then
  echo "docker is required for the integration harness" >&2
  exit 2
fi

cleanup() {
  if [[ "${KEEP_HARNESS:-0}" != "1" ]]; then
    docker rm -f "$WP_NAME" "$PG_NAME" >/dev/null 2>&1 || true
    docker network rm "$NET_NAME" >/dev/null 2>&1 || true
  fi
}
trap cleanup EXIT

docker rm -f "$WP_NAME" "$PG_NAME" >/dev/null 2>&1 || true
docker network rm "$NET_NAME" >/dev/null 2>&1 || true
docker network create "$NET_NAME" >/dev/null

docker run -d --name "$PG_NAME" --network "$NET_NAME" \
  -e POSTGRES_PASSWORD=wordpress -e POSTGRES_USER=wordpress -e POSTGRES_DB=wordpress \
  "$PG_IMAGE" >/dev/null

CONFIG_EXTRA="if(!defined('WP_HOME')){define('WP_HOME','http://pgcache.test');} if(!defined('WP_SITEURL')){define('WP_SITEURL','http://pgcache.test');} if(!defined('WP_CACHE')){define('WP_CACHE', false);} if(!defined('DISABLE_WP_CRON')){define('DISABLE_WP_CRON', true);} if(!defined('WP_DEBUG')){define('WP_DEBUG', true);} if(!defined('WP_DEBUG_DISPLAY')){define('WP_DEBUG_DISPLAY', false);} if(!defined('WP_DEBUG_LOG')){define('WP_DEBUG_LOG', '/tmp/wp-debug.log');}"

# PGCACHE_MAX_ROWS=100 keeps the soft cap scenario fast.
docker run -d --name "$WP_NAME" --network "$NET_NAME" \
  --entrypoint sh \
  -e WORDPRESS_DB_HOST="$PG_NAME:5432" \
  -e WORDPRESS_DB_NAME=wordpress \
  -e WORDPRESS_DB_USER=wordpress \
  -e WORDPRESS_DB_PASSWORD=wordpress \
  -e WORDPRESS_TABLE_PREFIX=wp_ \
  -e WORDPRESS_CONFIG_EXTRA="$CONFIG_EXTRA" \
  -e PGCACHE_ENABLED=1 \
  -e PGCACHE_PERSISTENT=1 \
  -e PGCACHE_PREFIX=it \
  -e PGCACHE_DEFAULT_TTL=3600 \
  -e PGCACHE_MAX_ROWS=100 \
  -e PGCACHE_CLEANUP_INTERVAL=60 \
  -v "$ROOT:/opt/pgcache:ro" \
  "$IMAGE" -c 'sleep infinity' >/dev/null

echo "Waiting for PostgreSQL through WordPress..."
ready=0
for _ in $(seq 1 60); do
  if docker exec "$WP_NAME" php -r '
    $conn = @pg_connect("host=pgcache-it-pg port=5432 user=wordpress password=wordpress dbname=wordpress");
    exit($conn ? 0 : 1);
  ' >/dev/null 2>&1; then
    ready=1
    break
  fi
  sleep 1
done
if [[ "$ready" != "1" ]]; then
  echo "PostgreSQL did not become ready" >&2
  docker logs "$PG_NAME" >&2 || true
  exit 1
fi

echo "Installing WordPress and the plugin..."
docker exec "$WP_NAME" sh -ec '
  rm -f /var/www/html/wp-content/object-cache.php
  wp --allow-root --path=/var/www/html core install \
    --url=http://pgcache.test --title="Postgres Cache Integration" \
    --admin_user=admin --admin_password=password --admin_email=admin@example.com --skip-email >/dev/null
  rm -rf /var/www/html/wp-content/plugins/postgres-cache-for-wordpress
  mkdir -p /var/www/html/wp-content/plugins/postgres-cache-for-wordpress
  cp -a /opt/pgcache/postgres-cache.php /opt/pgcache/object-cache.php /opt/pgcache/uninstall.php /opt/pgcache/includes /var/www/html/wp-content/plugins/postgres-cache-for-wordpress/
  # Missing pg4wp fallback: with no pg4wp loaded the drop-in must not define the cache API.
  php -r "define(\"ABSPATH\", \"/var/www/html/\"); define(\"WP_CONTENT_DIR\", \"/tmp/empty-wp-content\"); require \"/opt/pgcache/object-cache.php\"; exit(function_exists(\"wp_cache_init\") ? 1 : 0);"
  wp --allow-root --path=/var/www/html plugin activate postgres-cache-for-wordpress/postgres-cache.php
  test -f /var/www/html/wp-content/object-cache.php
  wp --allow-root --path=/var/www/html plugin activate woocommerce >/dev/null
  wp --allow-root --path=/var/www/html option update permalink_structure "/%postname%/" >/dev/null
  wp --allow-root --path=/var/www/html rewrite flush >/dev/null || true
'

docker exec "$WP_NAME" sh -ec 'rm -f /tmp/wp-debug.log /var/www/html/wp-content/pg4wp/logs/pg4wp_errors.log'

echo "Running integration scenarios..."
docker exec "$WP_NAME" php /opt/pgcache/tests/integration/run.php

echo "Running concurrency scenario..."
docker exec "$WP_NAME" sh -ec '
  php /opt/pgcache/tests/integration/concurrent_setup.php
  for i in $(seq 1 8); do
    php /opt/pgcache/tests/integration/concurrent_writer.php &
  done
  wait
  php /opt/pgcache/tests/integration/concurrent_check.php
'

echo "Starting Apache and running HTTP render checks..."
docker exec -d "$WP_NAME" apache2-foreground
http_ready=0
for _ in $(seq 1 30); do
  if docker exec "$WP_NAME" sh -ec 'curl -fsS -H "Host: pgcache.test" http://127.0.0.1/wp-login.php >/dev/null 2>&1'; then
    http_ready=1
    break
  fi
  sleep 1
done
if [[ "$http_ready" != "1" ]]; then
  echo "Apache did not start" >&2
  docker exec "$WP_NAME" sh -ec 'tail -50 /var/log/apache2/error.log 2>/dev/null || true' >&2 || true
  docker logs "$WP_NAME" >&2 || true
  exit 1
fi
docker exec "$WP_NAME" php /opt/pgcache/tests/integration/http_check.php

echo "Checking WordPress and pg4wp logs..."
if docker exec "$WP_NAME" sh -ec 'test -s /tmp/wp-debug.log && cat /tmp/wp-debug.log'; then
  echo "FAIL: WordPress debug log is not empty" >&2
  exit 1
fi
echo "PASS: no PHP notices, warnings or errors in the WordPress debug log"
if docker exec "$WP_NAME" sh -ec 'test -s /var/www/html/wp-content/pg4wp/logs/pg4wp_errors.log && cat /var/www/html/wp-content/pg4wp/logs/pg4wp_errors.log'; then
  echo "FAIL: pg4wp error log is not empty" >&2
  exit 1
fi
echo "PASS: pg4wp error log is empty"

echo "Integration harness finished successfully."
