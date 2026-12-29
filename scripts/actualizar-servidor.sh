#!/usr/bin/env bash
# Vendix — actualizar el servidor a la última versión de la rama (como root).
#   sudo bash /var/www/vendix/scripts/actualizar-servidor.sh
set -euo pipefail
APP_DIR="${APP_DIR:-/var/www/vendix}"
APP_USER="www-data"
RAMA="${RAMA:-main}"
cd "$APP_DIR"
corre() { sudo -u "$APP_USER" "$@"; }

echo "==> Respaldo antes de actualizar"
corre php artisan erp:respaldo
echo "==> Modo mantenimiento"
corre php artisan down --retry=30 || true
trap 'corre php artisan up || true' EXIT

echo "==> Código"
# El código es de www-data y git corre como root: sin esto se niega ("dubious ownership").
git config --global --get-all safe.directory | grep -qxF "$APP_DIR" || git config --global --add safe.directory "$APP_DIR"
git fetch origin "$RAMA" && git reset --hard "origin/$RAMA"
chown -R "$APP_USER":"$APP_USER" "$APP_DIR"

echo "==> Dependencias"
corre env COMPOSER_HOME=/tmp/composer composer install --no-dev --optimize-autoloader --no-interaction
corre env npm_config_cache=/tmp/npm-vendix npm ci --no-audit --no-fund
corre env npm_config_cache=/tmp/npm-vendix npm run build

echo "==> Base de datos y caché"
corre php artisan migrate --force
corre php artisan erp:sincronizar-permisos
corre php artisan optimize
corre php artisan queue:restart

corre php artisan up
trap - EXIT
corre php artisan erp:verificar-instalacion || true
echo "Listo."
