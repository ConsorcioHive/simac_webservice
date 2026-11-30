@echo off
REM sync\procesar_cp.bat — Task Scheduler cada 5 minutos.
REM Detecta cambios en control de parametros, los sube a SIMAC cloud y lee la respuesta.
setlocal
set PHP=C:\xampp\php\php.exe
set SCRIPT=C:\xampp\htdocs\simac_webservice\sync\procesar_cp.php
set LOGDIR=C:\xampp\htdocs\simac_webservice\storage\logs
if not exist "%LOGDIR%" mkdir "%LOGDIR%"
"%PHP%" "%SCRIPT%" >> "%LOGDIR%\procesar_cp.log" 2>&1
endlocal
