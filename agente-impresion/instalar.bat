@echo off
chcp 65001 >nul
title Instalar Vendix Impresora
REM Instala el agente de impresion de Vendix en esta PC (la de la caja):
REM  - lo copia a %LOCALAPPDATA%\VendixImpresora
REM  - lo pone a arrancar solo al prender la PC (carpeta Inicio)
REM  - lo abre ya (corre escondido, sin ventana)
REM No necesita permisos de administrador.

set "DESTINO=%LOCALAPPDATA%\VendixImpresora"
set "ORIGEN=%~dp0"

if not exist "%ORIGEN%VendixImpresora.exe" (
  echo  No encuentro VendixImpresora.exe junto a este instalador.
  pause & exit /b 1
)

echo.
echo  Escribe la direccion con la que este negocio abre Vendix
echo  (ejemplo: https://vendix.midominio.com  o  http://localhost:8088)
set /p "URL=  Direccion: "
if "%URL%"=="" set "URL=http://localhost:8088"

taskkill /im VendixImpresora.exe /f >nul 2>&1
if not exist "%DESTINO%" mkdir "%DESTINO%"
copy /y "%ORIGEN%VendixImpresora.exe" "%DESTINO%\" >nul

> "%DESTINO%\agente.json" (
  echo {
  echo   "puerto": 17777,
  echo   "origenes": ["%URL%"],
  echo   "impresora_por_defecto": ""
  echo }
)

powershell -NoProfile -Command "$s=(New-Object -ComObject WScript.Shell).CreateShortcut([Environment]::GetFolderPath('Startup')+'\Vendix Impresora.lnk');$s.TargetPath='%DESTINO%\VendixImpresora.exe';$s.WorkingDirectory='%DESTINO%';$s.Save()"

start "" "%DESTINO%\VendixImpresora.exe"
timeout /t 2 /nobreak >nul

echo.
echo  [OK] Instalado. Impresoras que ve el agente:
powershell -NoProfile -Command "try{(Invoke-RestMethod http://127.0.0.1:17777/estado).impresoras | %% { '   - ' + $_ }}catch{'   (no respondio: revisa el antivirus)'}"
echo.
echo  En Vendix: Configuracion ^> Impresoras ^> tipo "Agente local" y escribe el nombre
echo  exacto de la impresora de la lista de arriba (o dejalo vacio para la predeterminada).
pause
