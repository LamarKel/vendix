#!/usr/bin/env bash
# Vendix — comprueba que el último respaldo de la nube sirve (como root). No toca los datos del negocio:
# lo restaura en una base aparte, enseña lo que trae y la borra.
#   bash /var/www/vendix/scripts/probar-respaldo.sh
set -euo pipefail
cd "${APP_DIR:-/var/www/vendix}"
BASE="vendix_prueba_respaldo"
DUENO="$(grep -E '^DB_USERNAME=' .env | cut -d= -f2- | tr -d "\"' \r")"
limpiar() { (cd / && sudo -u postgres dropdb --if-exists "$BASE"); }

limpiar 2>/dev/null
trap limpiar EXIT
(cd / && sudo -u postgres createdb -O "$DUENO" "$BASE")
sudo -u www-data php artisan erp:restaurar --base="$BASE" "$@"
