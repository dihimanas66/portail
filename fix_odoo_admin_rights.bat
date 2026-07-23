@echo off
setlocal enabledelayedexpansion
chcp 65001 >nul
title Odoo - Attribution des droits Admin RH

REM ============================================
REM   CONFIG - adapte si besoin
REM ============================================
set "ODOO_URL=http://localhost:8069"
set "ODOO_DB=database1"
set "ADMIN_LOGIN=dihimanas51@gmail.com"
set "ADMIN_PASS=anasdihim992004A"

echo ============================================
echo   Attribution des droits RH / Conges / Depenses
echo   Compte cible : %ADMIN_LOGIN%
echo ============================================
echo.

set "TMPDIR=%TEMP%\odoo_fix_rights"
if not exist "%TMPDIR%" mkdir "%TMPDIR%"

REM ---- 1) Authentification ----
> "%TMPDIR%\auth.json" (
echo {"jsonrpc":"2.0","method":"call","params":{"service":"common","method":"authenticate","args":["%ODOO_DB%","%ADMIN_LOGIN%","%ADMIN_PASS%",[]]},"id":1}
)

curl -s -X POST -H "Content-Type: application/json" --data-binary "@%TMPDIR%\auth.json" "%ODOO_URL%/jsonrpc" > "%TMPDIR%\auth_resp.json"

for /f "usebackq delims=" %%U in (`powershell -NoProfile -Command "try { (Get-Content '%TMPDIR%\auth_resp.json' -Raw | ConvertFrom-Json).result } catch { '' }"`) do set "UID=%%U"

if "%UID%"=="" (
    echo [ERREUR] Authentification impossible. Verifiez ODOO_URL / ODOO_DB / identifiants.
    goto :manuel
)
if "%UID%"=="False" (
    echo [ERREUR] Identifiants refuses par Odoo.
    goto :manuel
)

echo [OK] Authentifie avec UID=%UID%
echo.

REM ---- 2) Recuperer les IDs reels des groupes via ir.model.data ----
echo Recherche des groupes de droits...
call :get_group_id hr group_hr_manager GRP_HR
call :get_group_id hr_holidays group_hr_holidays_manager GRP_LEAVE
call :get_group_id hr_expense group_hr_expense_manager GRP_EXPENSE

echo   - Employes (Manager)      : %GRP_HR%
echo   - Conges (Administrateur) : %GRP_LEAVE%
echo   - Notes de frais (Admin)  : %GRP_EXPENSE%
echo.

if "%GRP_HR%"=="" if "%GRP_LEAVE%"=="" if "%GRP_EXPENSE%"=="" (
    echo [ERREUR] Aucun groupe trouve. Modules RH/Conges/Notes de frais installes ?
    goto :manuel
)

REM ---- 3) Ecriture des groupes sur le compte ----
set "CMDS="
if not "%GRP_HR%"=="" set "CMDS=%CMDS%[4,%GRP_HR%],"
if not "%GRP_LEAVE%"=="" set "CMDS=%CMDS%[4,%GRP_LEAVE%],"
if not "%GRP_EXPENSE%"=="" set "CMDS=%CMDS%[4,%GRP_EXPENSE%],"

> "%TMPDIR%\write.json" (
echo {"jsonrpc":"2.0","method":"call","params":{"service":"object","method":"execute_kw","args":["%ODOO_DB%",%UID%,"%ADMIN_PASS%","res.users","write",[[%UID%],{"groups_id":[%CMDS%]}]]},"id":2}
)

curl -s -X POST -H "Content-Type: application/json" --data-binary "@%TMPDIR%\write.json" "%ODOO_URL%/jsonrpc" > "%TMPDIR%\write_resp.json"

powershell -NoProfile -Command "$r = Get-Content '%TMPDIR%\write_resp.json' -Raw | ConvertFrom-Json; if ($r.error) { Write-Host '[ERREUR ODOO]' $r.error.data.message; exit 1 } else { Write-Host '[OK] Droits attribues avec succes.' }"

if errorlevel 1 goto :manuel

echo.
echo Termine ! Reconnecte-toi (ou recharge admin.php) pour verifier
echo que les employes / conges / depenses apparaissent bien.
goto :end

:get_group_id
setlocal
set "MODULE=%~1"
set "XMLNAME=%~2"
> "%TMPDIR%\lookup.json" (
echo {"jsonrpc":"2.0","method":"call","params":{"service":"object","method":"execute_kw","args":["%ODOO_DB%",%UID%,"%ADMIN_PASS%","ir.model.data","search_read",[[["module","=","%MODULE%"],["name","=","%XMLNAME%"]]],{"fields":["res_id"],"limit":1}]},"id":3}
)
curl -s -X POST -H "Content-Type: application/json" --data-binary "@%TMPDIR%\lookup.json" "%ODOO_URL%/jsonrpc" > "%TMPDIR%\lookup_resp.json"
set "FOUND="
for /f "usebackq delims=" %%R in (`powershell -NoProfile -Command "try { (Get-Content '%TMPDIR%\lookup_resp.json' -Raw | ConvertFrom-Json).result[0].res_id } catch { '' }"`) do set "FOUND=%%R"
endlocal & set "%~3=%FOUND%"
goto :eof

:manuel
echo.
echo ============================================
echo   ECHEC AUTOMATIQUE - A faire manuellement :
echo   1) Connecte-toi a Odoo avec le VRAI compte
echo      administrateur (celui cree a l'installation),
echo      pas forcement %ADMIN_LOGIN% si celui-ci n'a
echo      pas encore les droits pour se les attribuer.
echo   2) Reglages -^> Utilisateurs -^> %ADMIN_LOGIN%
echo   3) Coche :
echo        Employes       = Administrateur
echo        Conges         = Administrateur
echo        Notes de frais = Administrateur (tous approbateurs)
echo   4) Sauvegarde, puis relance ce script pour verifier
echo      (ou recharge simplement admin.php).
echo ============================================
start "" "%ODOO_URL%/odoo/settings/users"

:end
echo.
pause
