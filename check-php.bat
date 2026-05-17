@echo off
powershell -NoProfile -ExecutionPolicy Bypass -File "%~dp0scripts\check-php.ps1"
exit /b %errorlevel%
