#!/usr/bin/env bash
# End-to-end tests of build/odooconnector.zip on real PrestaShop and Odoo servers.
#
#   ODOO_VERSION=17.0 PRESTASHOP_TAG=8.1.7-8.1-apache docker/e2e.sh
#
# KEEP=1 leaves the containers running afterwards.
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-odooconnector-e2e}"

if [ -z "${KEEP:-}" ]; then
  trap 'status=$?; [ $status -eq 0 ] || compose logs --tail=60 odoo shop || true; compose down -v >/dev/null 2>&1 || true; exit $status' EXIT
fi

[ -f "$DOCKER_DIR/../build/odooconnector.zip" ] || build_module
start_odoo
start_shop
wait_for "Odoo" 180 odoo_ready
setup="$(setup_odoo)"
install_module
printf '%s' "$setup" | compose exec -T -u www-data shop php /e2e/configure.php
printf '%s' "$setup" | compose exec -T -u www-data shop php -d memory_limit=1G /e2e/run.php
