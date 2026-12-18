# Shared by dev.sh and e2e.sh. Expects ODOO_VERSION and PRESTASHOP_TAG.
set -euo pipefail

DOCKER_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
# Git Bash on Windows would rewrite container paths such as /setup/setup.py.
export MSYS_NO_PATHCONV=1 MSYS2_ARG_CONV_EXCL='*'
if command -v cygpath >/dev/null 2>&1; then
  DOCKER_DIR="$(cygpath -m "$DOCKER_DIR")"
fi

export ODOO_VERSION="${ODOO_VERSION:-19.0}"
export PRESTASHOP_TAG="${PRESTASHOP_TAG:-9.2.2-8.3}"
export COMPOSE_PROJECT_NAME="${COMPOSE_PROJECT_NAME:-odooconnector}"

compose() { docker compose -f "$DOCKER_DIR/docker-compose.yml" "$@"; }

wait_for() { # description, seconds, command...
  local what="$1" limit="$2" start=$SECONDS
  shift 2
  until "$@" >/dev/null 2>&1; do
    if (( SECONDS - start > limit )); then
      echo "Timeout: $what" >&2
      return 1
    fi
    sleep 2
  done
}

# Installs the Odoo apps in the "shop" database, then starts the server.
start_odoo() {
  local modules="sale_management,stock,delivery"
  compose up -d --wait odoo-db
  compose run --rm -T odoo odoo -d shop -i "$modules" --load-language=fr_FR,en_US --without-demo=all --stop-after-init --log-level=error
  compose up -d odoo odoo-tls
}

# Prints the JSON written by odoo/setup.py (contains a fresh API key).
setup_odoo() {
  compose run --rm -T odoo odoo shell -d shop --no-http --log-level=error < "$DOCKER_DIR/odoo/setup.py" \
    | tr -d '\r' | grep -o 'CONNECTOR_SETUP=.*' | cut -d= -f2-
}

odoo_ready() { compose exec -T odoo curl -sf -o /dev/null http://localhost:8069/web/login; }

shop_installed() {
  compose exec -T shop sh -c 'test -f app/config/parameters.php && ! test -d install-dev && curl -s -o /dev/null -w "%{http_code}" http://localhost/ | grep -qE "^(200|30.)"'
}

shop_stopped() { [ -n "$(compose ps -q --status exited shop)" ]; }

# Waits for the automatic installation, then makes PHP trust the local certificate authority.
start_shop() {
  compose up -d --wait shop-db
  local attempt
  for attempt in 1 2 3; do
    compose up -d shop
    wait_for "PrestaShop installation" 1200 eval 'shop_installed || shop_stopped'
    shop_stopped || break
    # The installer downloads a language pack: one network failure stops the container.
    echo "PrestaShop installation failed (attempt $attempt)" >&2
    compose logs --tail=5 shop >&2
    [ "$attempt" -lt 3 ] || return 1
    compose rm -f shop
    compose exec -T shop-db mariadb -uroot -pprestashop -e 'DROP DATABASE prestashop; CREATE DATABASE prestashop'
  done
  wait_for "local certificate authority" 60 compose exec -T shop test -f /caddy/caddy/pki/authorities/local/root.crt
  compose exec -T -u root shop sh -c 'cp /caddy/caddy/pki/authorities/local/root.crt /usr/local/share/ca-certificates/odoo-test.crt && update-ca-certificates >/dev/null 2>&1'
}

build_module() { (cd "$DOCKER_DIR/.." && php bin/build.php); }

# Replaces the module files with those of the zip, as an upload in the back office would.
copy_module() {
  compose exec -T -u root shop sh -c 'rm -rf modules/odooconnector && php -r "
    \$zip = new ZipArchive();
    \$zip->open(\"/build/odooconnector.zip\") === true || exit(1);
    \$zip->extractTo(\"/var/www/html/modules\");" && chown -R www-data:www-data modules/odooconnector var'
}

install_module() {
  copy_module
  compose exec -T -u www-data shop php -d memory_limit=1G bin/console prestashop:module install odooconnector --env=prod --no-debug
  # The back office does this after an installation, the console does not.
  compose exec -T shop rm -rf var/cache/prod
}
