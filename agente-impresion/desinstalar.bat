@echo off
chcp 65001 >nul
taskkill /im VendixImpresora.exe /f >nul 2>&1
del "%APPDATA%\Microsoft\Windows\Start Menu\Programs\Startup\Vendix Impresora.lnk" >nul 2>&1
rmdir /s /q "%LOCALAPPDATA%\VendixImpresora" >nul 2>&1
echo  [OK] Vendix Impresora desinstalado.
pause
