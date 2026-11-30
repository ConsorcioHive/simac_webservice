' sync\procesar_cp_oculto.vbs — Ejecuta procesar_cp.bat sin ventana visible.
' Lo usa la tarea Windows SIMAC_ProcesarCP (cada 5 min).
Set sh = CreateObject("WScript.Shell")
sh.Run "cmd /c ""C:\xampp\htdocs\simac_webservice\sync\procesar_cp.bat""", 0, False
