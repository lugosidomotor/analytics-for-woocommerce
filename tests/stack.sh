#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
export WC_PATH="${WC_PATH:?Set WC_PATH to a local woocommerce directory}"
dc() { docker compose -p "${AFW_PROJECT:-afw-integration}" -f compose.yaml "$@"; }
wp() { dc exec -T -u www-data wp php -d memory_limit=512M /tmp/wp-cli "$@"; }
case "${1:-}" in
  up)
    dc up -d
    for i in {1..45}; do dc exec -T wp test -s wp-config.php && break; sleep 1; done
    docker run --rm --network none --entrypoint cat wordpress:cli-php8.3 /usr/local/bin/wp | dc exec -T wp sh -c 'cat >/tmp/wp-cli'
    wp core install --url=http://localhost --title=AFW --admin_user=local_test --admin_password="$(openssl rand -hex 23)" --admin_email=local@example.test --skip-email
    wp plugin activate woocommerce
    wp eval 'WC_Install::create_pages(); update_option("woocommerce_coming_soon","no"); update_option("woocommerce_currency","HUF");'
    ;;
  wp) shift; wp "$@" ;;
  down) dc down -v ;;
  dc) shift; dc "$@" ;;
  *) echo 'Usage: tests/stack.sh up|down|wp ...|dc ...'; exit 2 ;;
esac
