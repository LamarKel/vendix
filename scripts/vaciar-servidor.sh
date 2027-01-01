#!/usr/bin/env bash
# Vendix — deja el servidor EN CERO para empezar con un cliente (como root). Borra TODAS las empresas,
# ventas, usuarios, fotos y tablets vinculadas. No reinstala nada.
#   bash /var/www/vendix/scripts/vaciar-servidor.sh
# Antes de borrar guarda una copia en /root y, si se cambia el dominio, saca el certificado nuevo: si algo
# de eso falla, se detiene sin haber borrado nada.
set -euo pipefail
APP_DIR="${APP_DIR:-/var/www/vendix}"
NGINX_SITIO="${NGINX_SITIO:-/etc/nginx/sites-available/vendix}"
GUARDADO="${GUARDADO:-/root/vendix-antes-de-vaciar}"
ADMIN_PASS_FILE="${ADMIN_PASS_FILE:-/root/.vendix-admin-pass}"
cd "$APP_DIR"
corre() { sudo -u www-data "$@"; }
lee_env() { grep -E "^$1=" .env | head -1 | cut -d= -f2- | tr -d "\"' \r" || true; }
set_env() { if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=\"$2\"|" .env; else echo "$1=\"$2\"" >> .env; fi; }
para() { echo; echo "ALTO: $*"; echo "No se borró nada."; exit 1; }

VIEJO="$(lee_env APP_URL | sed -E 's#^https?://##; s#[:/].*$##')"
[[ -n "$VIEJO" ]] || para "no encuentro APP_URL en el .env."

echo "Esto BORRA todo lo que tiene $VIEJO: empresas, ventas, productos, usuarios, mesas y fotos."
read -rp "Dirección que va a usar [$VIEJO]: " NUEVO
NUEVO="$(echo "${NUEVO:-$VIEJO}" | tr 'A-Z' 'a-z' | sed -E 's#^https?://##; s#/.*$##; s/[[:space:]]//g')"
[[ "$NUEVO" =~ ^[a-z0-9.-]+\.[a-z0-9-]+$ ]] || para "«$NUEVO» no es una dirección válida."
CORREO_VIEJO="$(lee_env SUPER_ADMIN_EMAIL)"
read -rp "Su correo de súper administrador [$CORREO_VIEJO]: " CORREO
CORREO="$(echo "${CORREO:-$CORREO_VIEJO}" | sed 's/[[:space:]]//g')"
[[ "$CORREO" =~ ^[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}$ ]] || para "«$CORREO» no es un correo válido."
read -rp "Escriba VACIAR para seguir: " OK
[[ "$OK" == "VACIAR" ]] || para "no se confirmó."

echo; echo "==> 1. Copia de lo que hay ahora"
corre php artisan erp:respaldo || para "no se pudo hacer la copia."
ULTIMO="$(ls -t storage/app/respaldos/erp-*.dump 2>/dev/null | head -1)"
[[ -s "$ULTIMO" ]] || para "no encuentro la copia en storage/app/respaldos."
mkdir -p "$GUARDADO"; chmod 700 "$GUARDADO"
cp "${ULTIMO%.dump}"* "$GUARDADO"/ || para "no se pudo guardar la copia en $GUARDADO."

if [[ "$NUEVO" != "$VIEJO" ]]; then
    echo; echo "==> 2. Dirección $NUEVO"
    getent ahostsv4 "$NUEVO" >/dev/null || para "$NUEVO todavía no existe. Cree en Cloudflare el registro A hacia la IP de este servidor, espere unos minutos y vuelva a correr esto."
    cp "$NGINX_SITIO" "$NGINX_SITIO.antes"
    sed -i "s/\b${VIEJO//./\\.}\b/$NUEVO/g; s#/etc/letsencrypt/live/${NUEVO//./\\.}/#/etc/letsencrypt/live/$VIEJO/#g" "$NGINX_SITIO"
    if ! { nginx -t && systemctl reload nginx && certbot --nginx -d "$NUEVO" --non-interactive --agree-tos --redirect; }; then
        mv "$NGINX_SITIO.antes" "$NGINX_SITIO"; nginx -t && systemctl reload nginx || true
        para "no se pudo sacar el certificado de $NUEVO. El servidor sigue como estaba, en $VIEJO."
    fi
    # Fuera de sites-enabled, pero así no confunde a nadie.
    mv "$NGINX_SITIO.antes" "$GUARDADO/nginx-vendix"
    # El certificado viejo ya no se usa: si se queda, fallará al renovarse.
    grep -q "/live/$VIEJO/" "$NGINX_SITIO" || certbot delete --cert-name "$VIEJO" --non-interactive >/dev/null 2>&1 || true
fi

echo; echo "==> 3. Vaciando"
encender() { supervisorctl start "vendix-worker:*" >/dev/null 2>&1 || true; corre php artisan up >/dev/null || true; }
corre php artisan down --retry=30 || true
supervisorctl stop "vendix-worker:*" >/dev/null 2>&1 || true
trap 'encender; echo; echo "Se quedó a medias. Vuelva a correrlo; la copia está en $GUARDADO"' EXIT

CLAVE="$(openssl rand -hex 12)"
(umask 077; echo "$CLAVE" > "$ADMIN_PASS_FILE")
set_env APP_URL "https://$NUEVO"
set_env SUPER_ADMIN_EMAIL "$CORREO"
set_env SUPER_ADMIN_PASSWORD "$CLAVE"
[[ "$(lee_env RESPALDO_HORA)" == "12:30" ]] && set_env RESPALDO_HORA "04:30"
# Los respaldos del cliente no se mezclan con los de prueba.
[[ -n "$(lee_env RESPALDO_NUBE_BUCKET)" ]] && set_env RESPALDO_NUBE_CARPETA "$NUEVO"

corre php artisan config:clear >/dev/null
corre php artisan migrate:fresh --force >/dev/null
corre php artisan db:seed --class=FilamentAdminSeeder --force
corre php artisan db:seed --class=RolePermissionSeeder --force
find storage/app/public storage/app/private -mindepth 1 ! -name .gitignore -delete
find storage/framework/sessions -type f ! -name .gitignore -delete 2>/dev/null || true
corre php artisan optimize:clear >/dev/null
corre php artisan optimize >/dev/null

echo; echo "==> 4. La empresa del cliente (lo que no sepa todavía se cambia después en el panel)"
corre php artisan erp:crear-empresa || echo "No se creó. Hágalo antes de entrar: cd $APP_DIR && sudo -u www-data php artisan erp:crear-empresa"

encender
trap - EXIT

cat <<FIN

==============================================================================
  Servidor en cero.   https://$NUEVO/admin
  Súper administrador: $CORREO
  Contraseña:          $CLAVE
  Guárdela y cámbiela al entrar (Perfil). No la mande por chat.

  La copia de lo que había quedó en $GUARDADO
  Las tablets hay que vincularlas otra vez.
==============================================================================
FIN
