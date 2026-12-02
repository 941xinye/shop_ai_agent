@echo off
setlocal
cd /d "%~dp0.."

powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0start-feishu.ps1" %*
set EXIT_CODE=%ERRORLEVEL%

if "%~1"=="" pause
exit /b %EXIT_CODE%
