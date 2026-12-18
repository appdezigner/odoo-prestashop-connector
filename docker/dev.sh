#!/usr/bin/env bash
# Development environment in one command: PrestaShop + Odoo, module installed and configured.
#
#   docker/dev.sh            start (ODOO_VERSION=17.0 PRESTASHOP_TAG=8.1.7-8.1-apache to choose the versions)
#   docker/dev.sh update     rebuild the module and reinstall its files
#   docker/dev.sh stop       stop and delete everything
source "$(dirname "${BASH_SOURCE[0]}")/lib.sh"

case "${1:-start}" in
  stop)
    compose down -v
    ;;
  update)
    build_module
    copy_module
    compose exec -T shop sh -c 'rm -rf var/cache/*'
    ;;
  start)
    build_module
    start_odoo
    start_shop
    wait_for "Odoo" 180 odoo_ready
    mkdir -p "$DOCKER_DIR/.runtime"
    setup_odoo > "$DOCKER_DIR/.runtime/$COMPOSE_PROJECT_NAME.json"
    install_module
    compose exec -T -u www-data shop php /e2e/configure.php < "$DOCKER_DIR/.runtime/$COMPOSE_PROJECT_NAME.json"
    echo
    echo "PrestaShop  http://localhost:${SHOP_PORT:-8080}/admin-dev/   admin@example.com / Connector-Dev-2026!"
    echo "Odoo        https://localhost:${ODOO_PORT:-8443}/            admin / admin"
    ;;
  *)
    echo "Usage: $0 [start|update|stop]" >&2
    exit 2
    ;;
esac
