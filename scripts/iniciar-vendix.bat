@echo off
chcp 65001 >nul
title Vendix - iniciando
REM ==========================================================================
REM  Vendix: levanta el sistema en tu PC (Windows + WSL + Docker Desktop).
REM  Doble clic y listo: baja los cambios de GitHub si hay, actualiza
REM  dependencias, base de datos y permisos, compila y abre el navegador.
REM
REM  Ajusta estas dos lineas si tu carpeta o tu distro de WSL son otras:
REM ==========================================================================
set "CARPETA=~/vendix"
set "DISTRO=Ubuntu"
set "URL=http://localhost:8088/admin"

echo.
echo  ==== VENDIX ====
echo.

REM 1) Docker Desktop tiene que estar corriendo (Sail usa Docker).
docker info >nul 2>&1
if not errorlevel 1 goto docker_ok
echo  Abriendo Docker Desktop...
start "" "C:\Program Files\Docker\Docker\Docker Desktop.exe"
echo  Esperando a que Docker arranque (puede tardar un minuto)...
:esperar_docker
timeout /t 5 /nobreak >nul
docker info >nul 2>&1
if errorlevel 1 goto esperar_docker
:docker_ok
echo  [OK] Docker listo.

REM 2) Todo lo demas corre dentro de WSL.
wsl -d %DISTRO% -- bash -lc "set -e; cd %CARPETA%; S=./vendor/bin/sail; echo; echo '>> Buscando cambios en GitHub...'; git fetch -q origin; LOCAL=$(git rev-parse HEAD); REMOTO=$(git rev-parse @{u}); if [ \"$LOCAL\" != \"$REMOTO\" ]; then if [ -n \"$(git status --porcelain --untracked-files=no)\" ]; then echo '!! Tienes cambios sin guardar en la carpeta: no hago pull para no perderlos.'; CAMBIOS=0; else git pull -q --ff-only && echo '[OK] Codigo actualizado.' && git log --oneline $LOCAL..HEAD; CAMBIOS=1; fi; else echo '[OK] Ya tienes la ultima version.'; CAMBIOS=0; fi; [ -d vendor ] || { echo '!! Falta la carpeta vendor: haz la instalacion inicial primero.'; exit 1; }; echo; echo '>> Levantando contenedores...'; $S up -d; echo '>> Esperando la base de datos...'; for i in $(seq 1 30); do $S artisan migrate:status >/dev/null 2>&1 && break; sleep 2; done; if [ $CAMBIOS = 1 ]; then echo '>> Instalando dependencias...'; $S composer install -q --no-interaction; $S npm install --silent; fi; echo '>> Actualizando base de datos y permisos...'; $S artisan migrate --force; $S artisan erp:sincronizar-permisos; if [ $CAMBIOS = 1 ] || [ ! -f public/build/manifest.json ]; then echo '>> Compilando pantallas...'; $S npm run build >/dev/null; fi; $S artisan optimize:clear >/dev/null; echo; echo '[OK] Vendix esta corriendo.'"
if errorlevel 1 (
    echo.
    echo  !! Algo fallo. Lee el mensaje de arriba y mandamelo si no lo entiendes.
    pause
    exit /b 1
)

echo.
echo  Abriendo %URL%
start "" "%URL%"
echo.
echo  Para apagarlo: cierra esta ventana y corre "detener-vendix.bat"
echo  ^(o en WSL: ./vendor/bin/sail down^).
timeout /t 8 >nul
