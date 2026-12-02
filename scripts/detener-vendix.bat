@echo off
chcp 65001 >nul
title Vendix - deteniendo
set "CARPETA=/home/kelvi/vendix"
set "DISTRO=Ubuntu"
echo  Apagando Vendix...
wsl -d %DISTRO% --cd "%CARPETA%" -- ./vendor/bin/sail down
echo  [OK] Apagado. Tus datos quedan guardados.
timeout /t 4 >nul
