#!/usr/bin/env bash
# Lo llama iniciar-vendix.bat desde Windows (también sirve directo en WSL):
# baja cambios de GitHub si hay, levanta Sail, migra, sincroniza permisos y compila.
set -e
cd "$(dirname "$0")/.."
S=./vendor/bin/sail

echo
echo '>> Buscando cambios en GitHub...'
CAMBIOS=0
git fetch -q origin
LOCAL=$(git rev-parse HEAD)
REMOTO=$(git rev-parse '@{u}')
if [ "$LOCAL" != "$REMOTO" ]; then
  if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
    echo '!! Tienes cambios sin guardar en la carpeta: no hago pull para no perderlos.'
  else
    git pull -q --ff-only
    echo '[OK] Codigo actualizado:'
    git log --oneline "$LOCAL..HEAD"
    CAMBIOS=1
  fi
else
  echo '[OK] Ya tienes la ultima version.'
fi

if [ ! -d vendor ]; then
  echo '!! Falta la carpeta vendor: haz la instalacion inicial primero.'
  exit 1
fi

echo
echo '>> Levantando contenedores...'
$S up -d

echo '>> Esperando la base de datos...'
for i in $(seq 1 30); do
  if $S artisan migrate:status >/dev/null 2>&1; then break; fi
  sleep 2
done

if [ "$CAMBIOS" = 1 ]; then
  echo '>> Instalando dependencias...'
  $S composer install -q --no-interaction
  $S npm install --silent
fi

echo '>> Actualizando base de datos y permisos...'
$S artisan migrate --force
$S artisan erp:sincronizar-permisos

if [ "$CAMBIOS" = 1 ] || [ ! -f public/build/manifest.json ]; then
  echo '>> Compilando pantallas...'
  $S npm run build >/dev/null
fi
$S artisan optimize:clear >/dev/null

echo
echo '[OK] Vendix esta corriendo.'
