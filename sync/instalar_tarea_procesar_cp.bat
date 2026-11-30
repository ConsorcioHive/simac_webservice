@echo off
REM sync\instalar_tarea_procesar_cp.bat
REM Instala la tarea que sube el control de parametros cada 5 minutos.
REM Ejecutar como Administrador EN EL SERVIDOR LOCAL DE LA CLINICA.
REM Si el webservice no esta en C:\xampp\htdocs\simac_webservice, ajusta WS.
setlocal

set WS=C:\xampp\htdocs\simac_webservice
set VBS=%WS%\sync\procesar_cp_oculto.vbs

if not exist "%VBS%" (
  echo ERROR: no existe "%VBS%"
  exit /b 1
)

schtasks /create /tn "SIMAC_ProcesarCP" /tr "wscript.exe %VBS%" /sc minute /mo 5 /ru SYSTEM /rl HIGHEST /f
if errorlevel 1 (
  echo.
  echo ERROR: no se pudo crear la tarea. Ejecuta este archivo como Administrador.
  exit /b 1
)

echo.
echo Tarea "SIMAC_ProcesarCP" registrada: cada 5 minutos, como SYSTEM.
schtasks /query /tn "SIMAC_ProcesarCP" /v /fo LIST
endlocal
