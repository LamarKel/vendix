@echo off
chcp 65001 >nul
title Vendix - deteniendo
set "CARPETA=~/vendix"
set "DISTRO=Ubuntu"
echo  Apagando Vendix...
wsl -d %DISTRO% -- bash -lc "cd %CARPETA% && ./vendor/bin/sail down"
echo  [OK] Apagado. Tus datos quedan guardados.
timeout /t 4 >nul
