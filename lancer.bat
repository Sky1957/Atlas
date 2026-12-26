@echo off
setlocal EnableDelayedExpansion
chcp 65001 >nul
title Atlas - serveur local
cd /d "%~dp0"

set "PORT=8080"
set "PHP="

rem 1) PHP dans le PATH
for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP set "PHP=%%P"

rem 2) Emplacements courants (XAMPP, Laragon, WAMP, C:\php)
if not defined PHP if exist "C:\php\php.exe" set "PHP=C:\php\php.exe"
if not defined PHP if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP for /d %%D in ("C:\laragon\bin\php\*") do if exist "%%D\php.exe" set "PHP=%%D\php.exe"
if not defined PHP for /d %%D in ("C:\wamp64\bin\php\*") do if exist "%%D\php.exe" set "PHP=%%D\php.exe"

if not defined PHP (
  echo.
  echo  PHP est introuvable sur ce PC.
  echo.
  echo  Pour l'installer, ouvre un terminal et tape :
  echo      winget install PHP.PHP.8.3
  echo  puis ferme ce terminal et relance lancer.bat.
  echo.
  echo  Autre option : installer XAMPP ^(https://www.apachefriends.org^).
  echo.
  pause
  exit /b 1
)

for %%F in ("%PHP%") do set "PHPDIR=%%~dpF"
echo  PHP trouve : %PHP%

rem Active SQLite et mbstring meme sans php.ini configure
set "EXT="
"%PHP%" -m 2>nul | findstr /i /x "pdo_sqlite" >nul || set "EXT=!EXT! -d extension=pdo_sqlite"
"%PHP%" -m 2>nul | findstr /i /x "mbstring" >nul || set "EXT=!EXT! -d extension=mbstring"
"%PHP%" -m 2>nul | findstr /i /x "fileinfo" >nul || set "EXT=!EXT! -d extension=fileinfo"
rem Necessaires aux mises a jour depuis GitHub
"%PHP%" -m 2>nul | findstr /i /x "openssl" >nul || set "EXT=!EXT! -d extension=openssl"
"%PHP%" -m 2>nul | findstr /i /x "curl" >nul || set "EXT=!EXT! -d extension=curl"
"%PHP%" -m 2>nul | findstr /i /x "zip" >nul || set "EXT=!EXT! -d extension=zip"
if defined EXT set "EXT=-d extension_dir="%PHPDIR%ext"!EXT!"

if not exist "data" mkdir "data"

echo.
echo  Atlas tourne sur http://127.0.0.1:%PORT%
echo  Premiere fois : la page d'installation s'ouvre (choisis SQLite).
echo  Pour arreter le serveur : ferme cette fenetre ou fais Ctrl+C.
echo.
rem La derniere ligne reste d'un seul bloc : une mise a jour peut remplacer ce fichier pendant qu'il tourne.
start "" "http://127.0.0.1:%PORT%/"
"%PHP%" %EXT% -d upload_max_filesize=10M -d post_max_size=12M -S 127.0.0.1:%PORT% router.php & echo. & echo  Le serveur s'est arrete. Si le port %PORT% est deja pris, change PORT en haut de lancer.bat. & pause & exit /b
