@echo off
REM sync\quitar_tarea_procesar_cp.bat
REM Elimina la tarea de subida cada 5 minutos.
REM Ejecutar como Administrador.
setlocal
schtasks /delete /tn "SIMAC_ProcesarCP" /f
endlocal
