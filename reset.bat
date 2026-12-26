@echo off
chcp 65001 >nul
title Atlas - reinitialiser le test
cd /d "%~dp0"

echo.
echo  Ce script efface la base de test locale d'Atlas :
echo    - tous les comptes, espaces, tableaux, listes et cartes
echo    - le choix de base de donnees (data\database.php) et le webhook Discord
echo  L'application elle-meme n'est pas touchee.
echo.
echo  Ferme d'abord la fenetre de lancer.bat (le serveur doit etre arrete).
echo.
set /p "OK=Tape OUI pour tout effacer : "
if /i not "%OK%"=="OUI" (
  echo  Annule, rien n'a ete efface.
  pause
  exit /b 0
)

for %%F in ("data\atlas.sqlite" "data\atlas.sqlite-wal" "data\atlas.sqlite-shm" "data\database.php" "data\php-errors.log" "data\discord-config.php") do (
  if exist %%F del /f /q %%F
)

if exist "data\atlas.sqlite" (
  echo.
  echo  Impossible d'effacer la base : le serveur tourne encore.
  echo  Ferme la fenetre de lancer.bat puis relance ce fichier.
  pause
  exit /b 1
)

echo.
echo  Base effacee. Relance lancer.bat : la page d'installation va s'ouvrir.
echo  Astuce : si une ancienne session reste affichee, recharge avec Ctrl+F5.
pause
