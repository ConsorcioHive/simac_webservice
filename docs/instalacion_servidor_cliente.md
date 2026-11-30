# Instalación de SIMAC Webservice en el servidor local de la clínica

Guía para dejar el webservice funcionando en el servidor Windows de la clínica
(XAMPP), conectado a la nube `https://simacweb.app`.

---

## 1. Qué se lleva al servidor

Paquete generado en desarrollo:

```text
dist\simac_webservice_<fecha_hora>.zip
```

Incluye:

- Código completo (`app`, `assets`, `config`, `database`, `partial`, `public`, `sync`).
- `vendor/` (dependencias PHP, para funcionar sin internet).
- `instalador/` (instalador de BD, empresa, admin y tareas).
- `instalador/LEEME.txt` y esta guía.

No incluye (a propósito):

- `.git`, `docs`, `documentacion`, `_tools`, `dist`.
- `storage/logs`, `storage/sync`, `storage/maintenance` (runtime).
- `public/uploads` (datos/fotos de la clínica; se crean al instalar).
- `instalador/instalacion.json` (credenciales; se crea en el servidor).

---

## 2. Requisitos del servidor

- Windows con **XAMPP** instalado.
- **Apache** y **MySQL/MariaDB** funcionando.
- **PHP 8.1 o superior** (XAMPP actual).
- Carpeta del proyecto en `C:\xampp\htdocs\simac_webservice`.
- Salida a internet hacia `https://simacweb.app` (para subir/bajar).
- Ejecutar el instalador **como Administrador** (para registrar tareas).

### 2.1 Acceso remoto con AnyDesk

La conexión al servidor local de la clínica se hace por **AnyDesk**:

1. Pedir al contacto de la clínica el **ID de AnyDesk** del servidor.
2. Conectarse y abrir **XAMPP** (Apache + MySQL).
3. Copiar/extraer el paquete y ejecutar `instalador\instalar.bat` como Administrador.
4. Verificar el login y las tareas.
5. Al terminar, cerrar la sesión de AnyDesk. No dejar accesos guardados ni la
   sesión desatendida habilitada sin autorización de la clínica.

---

## 3. Pasos de instalación

### 3.1 Copiar el paquete

1. Copiar el ZIP al servidor.
2. Extraerlo en:

```text
C:\xampp\htdocs\
```

Debe quedar:

```text
C:\xampp\htdocs\simac_webservice\index.php
C:\xampp\htdocs\simac_webservice\instalador\instalar.bat
```

> Si se instala en otra ruta, ajustar `destino` en `instalacion.json`.

### 3.2 Configurar el instalador

En el servidor, copiar:

```text
instalador\config.ejemplo.json  ->  instalador\instalacion.json
```

Editar `instalador\instalacion.json`:

```json
{
  "destino": "C:\\xampp\\htdocs\\simac_webservice",
  "url_local": "http://localhost/simac_webservice",
  "db": {
    "host": "127.0.0.1",
    "port": 3306,
    "name": "simacweb_local",
    "user": "root",
    "pass": ""
  },
  "empresa": {
    "company_code": "1013",
    "nombre": "Centro Clínico la Isabelica, C.A.",
    "rif": "J075081293",
    "direccion_fiscal": "...",
    "telefono": "...",
    "email": "...",
    "simac_cloud_url": "https://simacweb.app",
    "simac_api_token": "tok_simac_1013_demo",
    "ruta_control_parametros": "public/uploads/empresas/1013/archivos/control_parametros",
    "modulo_control_parametros": "estandar"
  },
  "admin": {
    "login": "admin",
    "email": "admin@clinica.local",
    "password": "UNA_CLAVE_SEGURA"
  },
  "tareas": {
    "subir_cp_cada_5_min": true,
    "traer_lotes_cada_2_min": true
  }
}
```

Puntos importantes:

- `simac_api_token`: token de la clínica (el mismo que tiene la nube en
  `control_parametros_sync_tokens`). Para 1013 hoy es `tok_simac_1013_demo`.
- `ruta_control_parametros`: carpeta donde el ERP/SAINT deja los JSON
  (`existencias.json`, `productos.json`, etc.). Si se deja vacío, se usa
  `public/uploads/empresas/<code>/archivos/control_parametros`.
- `admin.password`: cambiarla al primer login si se deja la de ejemplo.
- `tareas.*`: permiten activar/desactivar la subida cada 5 min y la bajada de
  lotes de egreso cada 2 min.

### 3.3 Iniciar servicios

Abrir el panel de XAMPP y arrancar **Apache** y **MySQL**.

### 3.4 Ejecutar el instalador

Clic derecho en:

```text
C:\xampp\htdocs\simac_webservice\instalador\instalar.bat
```

→ **Ejecutar como administrador**.

Qué hace el instalador:

1. Escribe `config/database.php` con los datos de conexión.
2. Crea la base de datos si no existe.
3. Carga `database/schema.sql` + `database/seed.sql`.
4. Aplica `database/migrations/*.sql` una sola vez (`schema_migrations`).
5. Configura la fila única de `empresas` (company_code, nombre, RIF, cloud URL,
   token y ruta de control de parámetros).
6. Configura el usuario administrador.
7. Crea `storage/` y `public/uploads/empresas/<code>/archivos/control_parametros`.
8. Registra las tareas de Windows (si se ejecutó como administrador).
9. Verifica que el webservice responda por HTTP.

Es **idempotente**: se puede volver a ejecutar para actualizar configuración o
aplicar migraciones nuevas. No borra los JSON ni los datos de sincronización.

### 3.5 Verificar

Abrir:

```text
http://localhost/simac_webservice/
```

Iniciar sesión con el admin configurado y cambiar la clave si quedó la de
ejemplo.

---

## 4. Imágenes de la clínica (logo, carátula y tarjeta)

El paquete trae un logo de ejemplo. Para dejarlo con la identidad correcta:

1. Entrar al menú **Empresa** (`index.php?page=empresas_form`).
2. Subir:
   - **Logo** de la clínica.
   - **Carátula** (imagen de portada del login).
   - **Tarjeta de presentación** (business card).
3. Guardar.

Esos archivos quedan en:

```text
public/uploads/empresas/<company_code>/
  logo.*
  caratula_documento.*
  business_card.*
```

> Importante: reemplazar las imágenes de ejemplo por las reales de la clínica.
> El login usa la **carátula** como fondo lateral y el **logo** en el formulario.

---

## 5. Tareas de Windows

El instalador registra (si se ejecutó como Administrador):

| Tarea | Frecuencia | Función |
|-------|------------|---------|
| `SIMAC_ProcesarCP` | cada 5 min | Detecta cambios en los JSON y los sube a la nube |
| `SIMAC_TraerLotes` | cada 2 min | Baja lotes de egreso pendientes para el ERP |

Verificar:

```bat
schtasks /query /tn "SIMAC_ProcesarCP" /v /fo LIST
schtasks /query /tn "SIMAC_TraerLotes" /v /fo LIST
```

Ejecutar una vez manualmente:

```bat
schtasks /run /tn "SIMAC_ProcesarCP"
```

Eliminar/desactivar:

```bat
schtasks /delete /tn "SIMAC_ProcesarCP" /f
schtasks /delete /tn "SIMAC_TraerLotes" /f
```

> En la máquina de desarrollo, la tarea `SIMAC_ProcesarCP` debe quedar
> **deshabilitada**. Solo debe correr en el servidor de la clínica, para que la
> subida salga únicamente desde la instalación de La Isabelica.

---

## 6. Flujo de subida (ERP → webservice → nube)

1. El ERP/SAINT deja o actualiza los JSON en `ruta_control_parametros`
   (`existencias.json`, `productos.json`, `servicios.json`, etc.).
2. Cada 5 minutos, `SIMAC_ProcesarCP` ejecuta `sync/procesar_cp.php`:
   - Calcula el **hash** de los JSON presentes.
   - Si no cambió desde la última subida exitosa → no hace nada.
   - Si cambió → sube el paquete a `control_parametros_sync_recibir`.
   - Lee la respuesta de la nube (`respuesta_<token>.json`).
3. La nube procesa el paquete con su cron y reemplaza las tablas del tipo
   correspondiente en PostgreSQL.
4. El resultado queda en:
   - Local: `storage/logs/procesar_cp.log`
   - Local: `index.php?page=sync_log`
   - Nube: Control de Parámetros → Historial de Sincronización.

### 6.1 Ruta que debe usar el ERP

El ERP debe dejar los JSON en:

```text
C:\xampp\htdocs\simac_webservice\public\uploads\empresas\1013\archivos\control_parametros\
```

Es el valor de `empresas.ruta_control_parametros`. Si se configura una ruta
absoluta distinta (recomendado para separar del código), el ERP escribe ahí.
Archivos: `existencias.json`, `productos.json`, etc., en UTF-8, array JSON, claves
PascalCase y **escritura atómica** (temporal + renombrar).

Prueba manual:

```bat
php C:\xampp\htdocs\simac_webservice\sync\subir_archivos.php
php C:\xampp\htdocs\simac_webservice\sync\leer_respuesta.php
php C:\xampp\htdocs\simac_webservice\sync\procesar_cp.php
```

---

## 7. Flujo de bajada (nube → webservice → ERP)

**No hay bajada de existencias.** La única bajada es de **lotes de egreso**:

- `SIMAC_TraerLotes` ejecuta `sync/traer_lotes.php` cada 2 minutos.
- Consulta los lotes pendientes en la nube y descarga JSON + adjuntos a:

```text
public/uploads/empresas/<company_code>/archivos/lotes_egresos/<codigo_lote>/
```

- Los deja en estado **disponible**.
- El ERP los consume por la API local `/api/v1/lotes` (con `X-API-Key`) y confirma
  con `POST /api/v1/lotes/<codigo>/consumir`.

Documentación de esa API: `docs/api_v1.md`.

---

## 8. Actualizaciones posteriores

1. Detener tareas si es necesario.
2. Reemplazar el código por la nueva versión (respetando `config/`,
   `public/uploads/` y `storage/`).
3. Ejecutar de nuevo:

```bat
instalador\instalar.bat
```

El instalador vuelve a aplicar migraciones pendientes y actualiza la
configuración sin borrar datos.

---

## 9. Problemas frecuentes

| Síntoma | Causa / solución |
|---------|------------------|
| `No se encontró php.exe` | XAMPP no está en `C:\xampp` o PHP no está instalado. |
| `MySQL no responde en 127.0.0.1:3306` | MySQL detenido. Iniciarlo desde XAMPP. |
| `Access denied` al crear tareas | Ejecutar `instalar.bat` como Administrador. |
| La subida dice "Sin cambios" | El hash de los JSON no cambió; es lo esperado. |
| La nube rechaza el paquete | Revisar token, `company_code` y el historial de sync. |
| `El archivo declarado X no llegó` | El ERP movió/borró el archivo durante la subida; se reintenta en el próximo tick. |
| El login no muestra logo/carátula | Subirlos en **Empresa** (ver sección 4). |

---

## 10. Seguridad y respaldos

- `instalador/instalacion.json` contiene credenciales: **no** commitear ni
  compartir. Ya está en `.gitignore`.
- El token de la clínica vive en `empresas.simac_api_token` (MySQL local).
- Restringir el acceso al servidor a la red local de la clínica.
- Respaldar periódicamente la base `simacweb_local` y la carpeta
  `public/uploads/empresas/<code>/`.
