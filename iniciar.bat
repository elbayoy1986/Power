@echo off
rem Power POS en esta computadora. Doble clic para abrirlo.
rem "iniciar.bat red" (o iniciar-en-red.bat) permite entrar tambien desde celulares del mismo WiFi.
title Power POS
cd /d "%~dp0"

set "PHP="
if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP if exist "D:\xampp\php\php.exe" set "PHP=D:\xampp\php\php.exe"
if not defined PHP for /d %%d in ("C:\laragon\bin\php\php-8*") do set "PHP=%%d\php.exe"
if not defined PHP for %%p in (php.exe) do if not "%%~$PATH:p"=="" set "PHP=%%~$PATH:p"
if defined PHP goto conphp

echo.
echo   No encontre PHP en esta computadora.
echo   Instale XAMPP (gratis) y vuelva a abrir este archivo. Abriendo la pagina de descarga...
echo.
start "" https://www.apachefriends.org/es/download.html
pause
exit /b 1

:conphp
tasklist /fi "imagename eq mysqld.exe" 2>nul | find /i "mysqld.exe" >nul
if not errorlevel 1 goto preparar
for %%x in (C D) do if exist "%%x:\xampp\mysql_start.bat" start "MySQL de Power POS" /min /d "%%x:\xampp" cmd /c mysql_start.bat

:preparar
"%PHP%" "%~dp0local\preparar.php" %1
if errorlevel 1 goto fallo

set "DIRECCION=127.0.0.1"
if /i "%~1"=="red" set "DIRECCION=0.0.0.0"
start "" /min cmd /c "timeout /t 2 /nobreak >nul & start http://127.0.0.1:8080"
"%PHP%" -S %DIRECCION%:8080 -t "%~dp0public"
echo.
echo   Power POS se detuvo. Si dice "Address already in use", ya esta abierto en otra ventana.
:fallo
pause
