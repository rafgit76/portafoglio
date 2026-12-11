@echo off
powershell.exe -NoProfile -ExecutionPolicy RemoteSigned -File "%~dp0Fineco-Importa.ps1"
set "IMPORT_EXIT=%ERRORLEVEL%"
pause
exit /b %IMPORT_EXIT%
