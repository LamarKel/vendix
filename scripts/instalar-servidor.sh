#!/usr/bin/env bash
# =============================================================================
#  Vendix — instalación de un servidor nuevo (Ubuntu 24.04 LTS, VPS limpio)
#
#  Uso (como root):
#    curl -O .../instalar-servidor.sh   (o copiarlo con scp)
#    sudo DOMINIO=app.vendix.do CORREO=tu@correo.com \
#         REPO=git@github.com:LamarKel/vendix.git bash instalar-servidor.sh
#
#  Variables:
#    DOMINIO   (obligatoria) dominio que ya apunta (registro A) a la IP de este servidor.
#    CORREO    (obligatoria) correo del super-admin y para el certificado SSL.
#    REPO      (opcional)    URL del repo. Por defecto el de LamarKel. Si es privado, agregue
#                            antes una "deploy key" (ver docs/instalacion-servidor.md).
#    RAMA      (opcional)    por defecto main.
#    SIN_SSL=1 (opcional)    para probar con la IP sin certificado.
#
#  Instala: PHP 8.3 (+ bcmath, pgsql, imagick, intl, zip...), PostgreSQL 18, Nginx, Node 20,
#  Composer, Supervisor (worker de colas), cron (programador), certificado SSL y firewall.
#  Al final imprime la contraseña del super-admin y de la base: guárdelas.
#  Se puede volver a correr: lo que ya está instalado se salta.
# =============================================================================
set -euo pipefail

DOMINIO="${DOMINIO:?Defina DOMINIO, p. ej. DOMINIO=app.vendix.do}"
CORREO="${CORREO:?Defina CORREO (super-admin y certificado SSL)}"
REPO="${REPO:-git@github.com:LamarKel/vendix.git}"
RAMA="${RAMA:-main}"
APP_DIR="/var/www/vendix"
APP_USER="www-data"
DB_NAME="vendix"
DB_USER="vendix"
PHP_V="8.3"

paso() { printf '\n\033[1;32m==> %s\033[0m\n' "$*"; }
aviso() { printf '\033[1;33m!! %s\033[0m\n' "$*"; }

[[ $EUID -eq 0 ]] || { echo "Corra este script como root (sudo)."; exit 1; }
. /etc/os-release
[[ "${ID}" == "ubuntu" ]] || aviso "Probado en Ubuntu 24.04; está usando ${PRETTY_NAME}."

export DEBIAN_FRONTEND=noninteractive
export NEEDRESTART_MODE=a

# Un servidor recién creado todavía se está preparando y tiene apt ocupado: esperar en vez de fallar.
command -v cloud-init >/dev/null && { cloud-init status --wait >/dev/null 2>&1 || true; }
echo 'DPkg::Lock::Timeout "300";' > /etc/apt/apt.conf.d/90vendix-espera

paso "Paquetes base"
apt-get update -y
apt-get install -y ca-certificates curl gnupg lsb-release software-properties-common unzip git \
    nginx supervisor ufw cron

paso "PHP ${PHP_V}"
if ! command -v php >/dev/null || ! php -v | grep -q "PHP ${PHP_V}"; then
    add-apt-repository -y ppa:ondrej/php
    apt-get update -y
fi
apt-get install -y php${PHP_V}-fpm php${PHP_V}-cli php${PHP_V}-pgsql php${PHP_V}-bcmath \
    php${PHP_V}-mbstring php${PHP_V}-xml php${PHP_V}-curl php${PHP_V}-zip php${PHP_V}-intl \
    php${PHP_V}-gd php${PHP_V}-imagick php${PHP_V}-opcache php${PHP_V}-readline
sed -i 's/^;\?upload_max_filesize.*/upload_max_filesize = 20M/; s/^;\?post_max_size.*/post_max_size = 25M/; s/^;\?memory_limit.*/memory_limit = 512M/' \
    /etc/php/${PHP_V}/fpm/php.ini

paso "PostgreSQL 18"
if ! command -v psql >/dev/null || ! psql --version | grep -qE ' 1[89]\.| [2-9][0-9]\.'; then
    install -d /usr/share/postgresql-common/pgdg
    curl -fsSL https://www.postgresql.org/media/keys/ACCC4CF8.asc -o /usr/share/postgresql-common/pgdg/apt.postgresql.org.asc
    echo "deb [signed-by=/usr/share/postgresql-common/pgdg/apt.postgresql.org.asc] https://apt.postgresql.org/pub/repos/apt ${VERSION_CODENAME}-pgdg main" \
        > /etc/apt/sources.list.d/pgdg.list
    apt-get update -y
    apt-get install -y postgresql-18 postgresql-client-18
fi
systemctl enable --now postgresql

paso "Node 20 y Composer"
if ! command -v node >/dev/null || ! node -v | grep -qE '^v(2[0-9])'; then
    curl -fsSL https://deb.nodesource.com/setup_20.x | bash -
    apt-get install -y nodejs
fi
if ! command -v composer >/dev/null; then
    curl -fsSL https://getcomposer.org/installer -o /tmp/composer-setup.php
    php /tmp/composer-setup.php --install-dir=/usr/local/bin --filename=composer
fi

paso "Base de datos"
DB_PASS_FILE=/root/.vendix-db-pass
if [[ ! -f $DB_PASS_FILE ]]; then
    openssl rand -base64 24 | tr -d '/+=' > "$DB_PASS_FILE"
    chmod 600 "$DB_PASS_FILE"
fi
DB_PASS="$(cat "$DB_PASS_FILE")"
sudo -u postgres psql -tc "SELECT 1 FROM pg_roles WHERE rolname='${DB_USER}'" | grep -q 1 \
    || sudo -u postgres psql -c "CREATE ROLE ${DB_USER} LOGIN PASSWORD '${DB_PASS}'"
sudo -u postgres psql -tc "SELECT 1 FROM pg_database WHERE datname='${DB_NAME}'" | grep -q 1 \
    || sudo -u postgres createdb -O "${DB_USER}" "${DB_NAME}"

paso "Código"
mkdir -p /var/www
# El código es de www-data y git corre como root: sin esto se niega ("dubious ownership").
git config --global --get-all safe.directory | grep -qxF "$APP_DIR" || git config --global --add safe.directory "$APP_DIR"
if [[ ! -d "$APP_DIR/.git" ]]; then
    git clone --branch "$RAMA" "$REPO" "$APP_DIR" || {
        aviso "No se pudo clonar ${REPO}. Si el repo es privado, agregue la deploy key (ver docs/instalacion-servidor.md) y vuelva a correr."
        exit 1
    }
else
    git -C "$APP_DIR" fetch origin "$RAMA" && git -C "$APP_DIR" reset --hard "origin/$RAMA"
fi
chown -R "$APP_USER":"$APP_USER" "$APP_DIR"
cd "$APP_DIR"

paso "Archivo .env"
ADMIN_PASS_FILE=/root/.vendix-admin-pass
if [[ ! -f .env ]]; then
    cp .env.example .env
    openssl rand -base64 18 | tr -d '/+=' > "$ADMIN_PASS_FILE"; chmod 600 "$ADMIN_PASS_FILE"
    ESQUEMA=$([[ "${SIN_SSL:-}" == "1" ]] && echo http || echo https)
    set_env() { if grep -q "^$1=" .env; then sed -i "s|^$1=.*|$1=$2|" .env; else echo "$1=$2" >> .env; fi; }
    set_env APP_NAME Vendix
    set_env APP_ENV production
    set_env APP_DEBUG false
    set_env APP_URL "${ESQUEMA}://${DOMINIO}"
    set_env LOG_STACK daily
    set_env LOG_LEVEL warning
    set_env DB_HOST 127.0.0.1
    set_env DB_PORT 5432
    set_env DB_DATABASE "$DB_NAME"
    set_env DB_USERNAME "$DB_USER"
    set_env DB_PASSWORD "$DB_PASS"
    set_env SESSION_SECURE_COOKIE "$([[ $ESQUEMA == https ]] && echo true || echo false)"
    set_env SUPER_ADMIN_EMAIL "$CORREO"
    set_env SUPER_ADMIN_PASSWORD "$(cat "$ADMIN_PASS_FILE")"
    set_env DGII_FAKE_GATEWAY false
    set_env RESPALDO_HORA 04:30
    chown "$APP_USER":"$APP_USER" .env; chmod 640 .env
fi

paso "Dependencias y compilación"
sudo -u "$APP_USER" COMPOSER_HOME=/tmp/composer composer install --no-dev --optimize-autoloader --no-interaction
# La carpeta personal de www-data (/var/www) es de root: el caché de npm va aparte.
sudo -u "$APP_USER" env npm_config_cache=/tmp/npm-vendix npm ci --no-audit --no-fund
sudo -u "$APP_USER" env npm_config_cache=/tmp/npm-vendix npm run build
grep -q '^APP_KEY=base64' .env || sudo -u "$APP_USER" php artisan key:generate --force

paso "Migraciones y datos iniciales"
sudo -u "$APP_USER" php artisan migrate --force
sudo -u "$APP_USER" php artisan db:seed --class=FilamentAdminSeeder --force
sudo -u "$APP_USER" php artisan db:seed --class=RolePermissionSeeder --force
sudo -u "$APP_USER" php artisan storage:link || true
sudo -u "$APP_USER" php artisan optimize

paso "Nginx"
cat > /etc/nginx/sites-available/vendix <<NGINX
server {
    listen 80;
    server_name ${DOMINIO};
    root ${APP_DIR}/public;
    index index.php;
    client_max_body_size 25M;

    add_header X-Frame-Options "SAMEORIGIN";
    add_header X-Content-Type-Options "nosniff";

    location / {
        try_files \$uri \$uri/ /index.php?\$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php${PHP_V}-fpm.sock;
        fastcgi_param SCRIPT_FILENAME \$realpath_root\$fastcgi_script_name;
        fastcgi_read_timeout 120;
    }

    location ~ /\.(?!well-known).* { deny all; }
}
NGINX
ln -sf /etc/nginx/sites-available/vendix /etc/nginx/sites-enabled/vendix
rm -f /etc/nginx/sites-enabled/default
nginx -t && systemctl reload nginx
systemctl restart php${PHP_V}-fpm

paso "Firewall"
ufw allow OpenSSH >/dev/null
ufw allow 'Nginx Full' >/dev/null
ufw --force enable >/dev/null

if [[ "${SIN_SSL:-}" != "1" ]]; then
    paso "Certificado SSL (Let's Encrypt)"
    apt-get install -y certbot python3-certbot-nginx
    certbot --nginx -d "$DOMINIO" -m "$CORREO" --agree-tos --non-interactive --redirect \
        || aviso "No se pudo sacar el certificado. ¿El dominio ${DOMINIO} ya apunta a este servidor? Corra luego: certbot --nginx -d ${DOMINIO}"
fi

paso "Worker de colas (Supervisor) y programador (cron)"
cat > /etc/supervisor/conf.d/vendix-worker.conf <<SUP
[program:vendix-worker]
process_name=%(program_name)s_%(process_num)02d
command=php ${APP_DIR}/artisan queue:work --queue=ecf,default --sleep=3 --tries=3 --max-time=3600
user=${APP_USER}
numprocs=2
autostart=true
autorestart=true
stopasgroup=true
killasgroup=true
stopwaitsecs=3600
redirect_stderr=true
stdout_logfile=${APP_DIR}/storage/logs/worker.log
SUP
supervisorctl reread && supervisorctl update && supervisorctl restart "vendix-worker:*" || true
echo "* * * * * cd ${APP_DIR} && php artisan schedule:run >> /dev/null 2>&1" | crontab -u "$APP_USER" -

paso "Verificación"
sudo -u "$APP_USER" php artisan erp:verificar-instalacion || true

cat <<FIN

==============================================================================
  Vendix instalado en: $(grep '^APP_URL=' .env | cut -d= -f2)/admin

  Super-admin:  ${CORREO}
  Contraseña:   $(cat "$ADMIN_PASS_FILE" 2>/dev/null || echo '(la que ya tenía)')
  Base de datos: ${DB_NAME} / usuario ${DB_USER} / clave en ${DB_PASS_FILE}

  GUARDE ESTOS DATOS y cambie la contraseña al entrar (Perfil).
  ANTES DE ENTRAR cree la primera empresa (sin ninguna, el panel da 404):
    cd ${APP_DIR} && sudo -u ${APP_USER} php artisan erp:crear-empresa
  Respaldo FUERA del servidor (hágalo antes de la primera venta):
    bash ${APP_DIR}/scripts/configurar-respaldo.sh
==============================================================================
FIN
