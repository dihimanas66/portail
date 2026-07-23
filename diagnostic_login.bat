@echo off
setlocal enabledelayedexpansion

REM ==========================================
REM  DIAGNOSTIC login.php
REM  - verifie s'il y a un BOM UTF-8 au debut du fichier
REM  - verifie la syntaxe PHP (erreurs/warnings caches)
REM  - envoie une vraie requete POST et affiche la reponse BRUTE
REM    (comme le fait le navigateur, mais sans parser le JSON,
REM     donc on voit EXACTEMENT ce que login.php renvoie)
REM ==========================================

set "PORTAIL_DIR=D:\xampp\htdocs\portail"
set "PHP_EXE=D:\xampp\php\php.exe"
set "POWERSHELL_EXE=C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe"
set "CURL_EXE=C:\Windows\System32\curl.exe"

echo ==========================================
echo  1) Verification du BOM UTF-8 dans login.php
echo ==========================================

if not exist "%PORTAIL_DIR%\login.php" (
    echo [ERREUR] Fichier introuvable : %PORTAIL_DIR%\login.php
    goto :end
)

"%POWERSHELL_EXE%" -NoProfile -Command ^
    "$bytes = [System.IO.File]::ReadAllBytes('%PORTAIL_DIR%\login.php'); " ^
    "if ($bytes.Length -ge 3 -and $bytes[0] -eq 0xEF -and $bytes[1] -eq 0xBB -and $bytes[2] -eq 0xBF) { " ^
    "  Write-Host '[TROUVE] Le fichier login.php a un BOM UTF-8 au debut !' -ForegroundColor Red; " ^
    "  Write-Host '         -> Ceci casse le JSON.parse() cote navigateur.' -ForegroundColor Red " ^
    "} else { " ^
    "  Write-Host '[OK] Pas de BOM detecte dans login.php.' -ForegroundColor Green " ^
    "}"

echo.
echo ==========================================
echo  2) Verification de la syntaxe PHP (erreurs/warnings)
echo ==========================================

if exist "%PHP_EXE%" (
    "%PHP_EXE%" -l "%PORTAIL_DIR%\login.php"
) else (
    echo [ATTENTION] php.exe introuvable a %PHP_EXE%
    echo             Modifie la variable PHP_EXE en haut de ce script si besoin.
)

echo.
echo ==========================================
echo  3) Test reel : requete POST vers login.php
echo     (reponse BRUTE, avant tout JSON.parse)
echo ==========================================

if not exist "%CURL_EXE%" (
    echo [ATTENTION] curl.exe introuvable a %CURL_EXE%
    echo             Windows 10/11 l'inclut normalement par defaut.
    goto :end
)

echo Envoi de : nom=allal@gmail.com ^& mdp=test123
echo.
echo --- REPONSE BRUTE (headers + body) ---
"%CURL_EXE%" -i -s -X POST "http://localhost/portail/login.php" ^
    --data-urlencode "nom=allal@gmail.com" ^
    --data-urlencode "mdp=test123"
echo.
echo --- FIN DE LA REPONSE ---
echo.
echo Si tu vois du texte AVANT le "{" (genre "Warning:", des
echo espaces, ou des caracteres bizarres), c'est la cause de
echo l'erreur "Erreur de connexion au serveur." dans le navigateur.

:end
echo.
pause
