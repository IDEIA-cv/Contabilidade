@echo off
chcp 65001 >nul
title IDEIA Contabilidade
cd /d "%~dp0"
rem o lancador corre a partir de uma copia em dados\ para a pasta app\ poder ser trocada nas atualizacoes
if not exist "dados" mkdir "dados"
copy /y "app\tools\portable\launcher.php" "dados\.lancador.php" >nul 2>nul
set "LANCADOR=dados\.lancador.php"
if not exist "%LANCADOR%" set "LANCADOR=app\tools\portable\launcher.php"
if exist "php\windows\php.exe" (
  "php\windows\php.exe" -c "%~dp0php\windows\php.ini" -d extension_dir="%~dp0php\windows\ext" "%LANCADOR%" --app="%~dp0app"
) else (
  where php >nul 2>nul && php "%LANCADOR%" --app="%~dp0app" || echo   ERRO: falta a pasta php\windows. Descarregue de novo o pacote para Windows.
)
if errorlevel 1 pause
