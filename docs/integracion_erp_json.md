# Integración ERP → SIMAC Webservice (JSON de control de parámetros)

El ERP de la clínica **no sube directamente a la nube**. Deja archivos JSON en una
carpeta del servidor local; el webservice los detecta y los sube a `simacweb.app`.

---

## 1. Ruta donde el ERP debe dejar los JSON

La carpeta se toma de `empresas.ruta_control_parametros` (MySQL local,
`simacweb_local`).

**Valor actual de la instalación 1013:**

```text
public/uploads/empresas/1013/archivos/control_parametros
```

**Ruta absoluta por defecto en el servidor de la clínica:**

```text
C:\xampp\htdocs\simac_webservice\public\uploads\empresas\1013\archivos\control_parametros\
```

Fórmula si el webservice se instala en otra carpeta:

```text
<CARPETA_DEL_WEBSERVICE>\public\uploads\empresas\<COMPANY_CODE>\archivos\control_parametros\
```

### Ruta dedicada (recomendada para el ERP)

Se puede configurar una carpeta absoluta separada del código, por ejemplo:

```text
C:\SIMAC\control_parametros\
```

y guardarla en `empresas.ruta_control_parametros`:

- en `instalador\instalacion.json` (`empresa.ruta_control_parametros`), o
- en el menú **Empresa** del webservice.

Si la ruta es absoluta (`C:\...`, `\\servidor\recurso\...` o `/...`), el webservice
la usa tal cual. Si es relativa, la resuelve contra la raíz del webservice.

> La carpeta debe existir y el usuario que ejecuta la tarea del webservice
> (`SYSTEM`) debe poder leerla. El usuario del ERP debe poder escribir en ella.

---

## 2. Nombres de archivo que reconoce el webservice

Los nombres deben ser **exactos** (minúsculas):

| Archivo | Contenido | Obligatorio |
|---------|-----------|-------------|
| `existencias.json` | Stock por producto/ubicación | Sí, si se quiere actualizar stock |
| `productos.json` | Catálogo de productos | Recomendado junto con existencias |
| `servicios.json` | Catálogo de servicios | No |
| `clientes.json` | Clientes / aseguradoras | No |
| `convenios.json` | Convenios | No |
| `medicos.json` | Médicos | No |
| `almacenes.json` | Almacenes / ubicaciones | No |
| `estado.json` / `resumenvta.json` | Resumen de ventas del dashboard | No |

Cada archivo es independiente: se puede dejar solo `existencias.json`.

---

## 3. Reglas de formato

- Codificación **UTF-8 sin BOM**.
- Un **array JSON** de objetos (`[ { ... }, { ... } ]`).
- Claves en **PascalCase**, tal como vienen del ERP actual (`CodProd`, `Existen`, …).
- Números como números (no strings): `"Existen": 16.000`, no `"16"`.
- Es **reemplazo completo**, no incremental: el archivo debe traer **todas** las
  existencias vigentes. No enviar solo las que cambiaron.
- **Escritura atómica** (muy importante): escribir primero un temporal y luego
  renombrarlo, para que el webservice no lea un archivo a medio escribir:

```text
existencias.json.tmp  ->  renombrar  ->  existencias.json
```

---

## 4. Ejemplo `existencias.json`

```json
[
  {
    "CodProd": "MED0147",
    "CodUbic": "02",
    "PuestoI": null,
    "Existen": 1.000,
    "ExUnidad": 0.000,
    "CantPed": 0.000,
    "UnidPed": 0.000,
    "CantCom": 0.000,
    "UnidCom": 0.000
  },
  {
    "CodProd": "MAT0002",
    "CodUbic": "02",
    "PuestoI": "ST D 7",
    "Existen": 16.000,
    "ExUnidad": 0.000,
    "CantPed": 0.000,
    "UnidPed": -28.000,
    "CantCom": 0.000,
    "UnidCom": 0.000
  }
]
```

Claves que consume la nube: `CodProd`, `CodUbic`, `PuestoI`, `Existen`,
`ExUnidad`, `CantPed`, `UnidPed`, `CantCom`, `UnidCom`.

---

## 5. Ejemplo `productos.json`

Usar como referencia el `productos.json` actual del servidor. Las claves que
consume la nube son las del catálogo (`CodInst`, `Instancia`, `CodProd`,
`Descrip`, `Descrip2`, `Descrip3`, `Marca`, `Unidad`, `CantEmpaq`, `Precio1..3`,
`PrecioI1..3`, `CostAct`, `CostAnt`, `CostPro`, `CostoDv`, `Existen`, `ExUnidad`,
`ExistenCon`, `ExUnidadCon`, `Compro`, `Pedido`, `Minimo`, `Maximo`, `Tara`,
`DEsComp`, `DEsComi`, `DEsSeri`, `DEsVence`, `EdoABP`, `EsPublish`, `EsImport`,
`EsExento`, `EsEnser`, `EsOferta`, `EsPesa`, `EsEmpaque`, `ExDecimal`,
`DiasEntr`, `FechaUV`, `FechaUC`, `Activo`, `PrecioU`, `PrecioU2`, `PrecioU3`,
`Peso`, `Volumen`, `EsReten`, `DiasTole`, `FechaAct`).

---

## 6. Cómo se dispara la subida

No hay un endpoint HTTP para subir; el ERP solo escribe archivos. El webservice:

1. Cada 5 minutos (`SIMAC_ProcesarCP`) calcula el hash de los JSON presentes.
2. Si no cambió → no hace nada.
3. Si cambió → sube el paquete a `https://simacweb.app` y lee la respuesta.

También se puede disparar manualmente:

```bat
php C:\xampp\htdocs\simac_webservice\sync\procesar_cp.php
```

o desde la UI: `index.php?page=sync`.

---

## 7. Verificación

- Log: `C:\xampp\htdocs\simac_webservice\storage\logs\procesar_cp.log`
- Historial local: `index.php?page=sync_log`
- Historial nube: Control de Parámetros → Historial de Sincronización
- Prueba rápida: `php sync\subir_archivos.php` (dice “sin cambios” o sube).

---

## 8. Errores comunes

| Síntoma | Causa |
|---------|-------|
| “Sin cambios” aunque el ERP escribió | El contenido no cambió, o el ERP escribe en otra carpeta. |
| La nube no actualiza stock | Claves en camelCase (`codProd`) o archivo incompleto. |
| JSON inválido / rechazado | Archivo escrito a medias (usar escritura atómica). |
| Se sube todo cada vez | Es el comportamiento actual: si cambia un archivo se envía el paquete completo. |
| No se detecta | Nombre distinto (`Existencias.json`, `stock.json`) o ruta mal configurada. |
