#!/usr/bin/env bash
# Vendix — copia cifrada del respaldo fuera del servidor, en Cloudflare R2 (como root).
#   bash /var/www/vendix/scripts/configurar-respaldo.sh
# Pregunta los datos, los prueba, los guarda en el .env y hace el primer respaldo.
set -euo pipefail
cd "${APP_DIR:-/var/www/vendix}"
corre() { sudo -u www-data "$@"; }

rc=0
corre php artisan erp:configurar-respaldo || rc=$?
[[ $rc -eq 0 || $rc -eq 3 ]] || exit "$rc"
corre php artisan optimize >/dev/null
corre php artisan queue:restart >/dev/null

if [[ $rc -eq 3 ]]; then
    echo
    echo "Ya había respaldos en la nube, así que no subí uno nuevo."
    echo "  Si este servidor es NUEVO y quiere recuperar los datos:"
    echo "    bash scripts/restaurar-respaldo.sh"
    echo "  Si solo estaba cambiando la configuración, no haga nada: el próximo sale solo de madrugada."
    exit 0
fi

echo
echo "==> Primer respaldo"
corre php artisan erp:respaldo
echo "Listo. Compruebe que abre con: bash scripts/probar-respaldo.sh"
