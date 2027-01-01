#!/usr/bin/env bash
# Vendix — REEMPLAZA los datos de este servidor por los de un respaldo (como root).
#   bash /var/www/vendix/scripts/restaurar-respaldo.sh            (de la nube)
#   bash /var/www/vendix/scripts/restaurar-respaldo.sh --local    (de este mismo servidor)
# En un servidor nuevo: primero instalar-servidor.sh y configurar-respaldo.sh (con la clave guardada).
set -euo pipefail
cd "${APP_DIR:-/var/www/vendix}"
corre() { sudo -u www-data "$@"; }
encender() { supervisorctl start "vendix-worker:*" >/dev/null 2>&1 || true; corre php artisan up || true; }

corre php artisan down --retry=30 || true
supervisorctl stop "vendix-worker:*" >/dev/null 2>&1 || true
trap encender EXIT

corre php artisan erp:restaurar "$@"
echo "==> Poniendo la base al día con esta versión"
corre php artisan optimize:clear >/dev/null
corre php artisan migrate --force
corre php artisan erp:sincronizar-permisos
corre php artisan optimize >/dev/null
echo "Listo. Entre y revise la última venta."
