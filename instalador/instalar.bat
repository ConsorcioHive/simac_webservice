@echo off
REM instalador\instalar.bat
REM Doble clic (ideal: clic derecho -> Ejecutar como administrador).
setlocal
powershell.exe -NoProfile -ExecutionPolicy Bypass -File "%~dp0instalar.ps1" %*
if errorlevel 1 pause
endlocal
