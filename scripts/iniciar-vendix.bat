@echo off
chcp 65001 >nul
title Vendix - iniciando
REM ==========================================================================
REM  Vendix: levanta el sistema en tu PC (Windows + WSL + Docker Desktop).
REM  Doble clic y listo: baja los cambios de GitHub si hay, actualiza
REM  dependencias, base de datos y permisos, compila y abre el navegador.
REM
REM  Ajusta estas lineas si tu carpeta o tu distro de WSL son otras.
REM  CARPETA es la ruta DENTRO de Ubuntu (/home/usuario/vendix), NO \\wsl.localhost\...
REM ==========================================================================
set "CARPETA=/home/kelvi/vendix"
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
wsl -d %DISTRO% --cd "%CARPETA%" -- bash scripts/iniciar-vendix.sh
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
