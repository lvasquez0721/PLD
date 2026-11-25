# API de Sincronización Masiva SIT → PLD

**Versión:** 1.0  
**Fecha:** 2026-11-24  
**Audiencia:** Equipo SIT, equipo PLD y Oficialía de Cumplimiento.

---

## 1. Objetivo

Permitir que el sistema SIT envíe a PLD cargas masivas de:

1. Clientes.
2. Operaciones.
3. Pagos.
4. Alertas.

La integración es segura, idempotente, trazable y compatible con las tablas, catálogos, relaciones y reglas de negocio existentes de PLD.

---

## 2. Alcance

- Cuatro endpoints de carga masiva (`POST`).
- Cuatro endpoints de consulta de lotes (`GET`).
- Autenticación con token Sanctum y habilidad `sit:sync`.
- Procesamiento síncrono por lotes de hasta **1,000 registros** por solicitud.
- Persistencia en las tablas actuales de PLD. No se crean tablas paralelas de clientes, operaciones, pagos ni alertas.
- Tablas nuevas únicamente para control de lotes, resultados por registro y correlación de identificadores externos.

**Fuera de alcance de esta versión:**

- Sincronización asíncrona mediante colas.
- Actualización de operaciones y pagos ya existentes.
- Envío de correos al oficial de cumplimiento por cargas masivas.
- Modificación de los algoritmos actuales de cálculo, listas, PPE o patrones de alertamiento.

---

## 3. Entornos y URL base

| Entorno | URL base |
|---|---|
| UAT | `https://uat-pld.tlalocseguros.com/api/sit` |
| Producción | `https://<host-produccion>/api/sit` |

Todos los endpoints reciben y devuelven `application/json; charset=UTF-8`.

---

## 4. Autenticación y seguridad

### 4.1 Token

Cada solicitud debe incluir:

```http
Authorization: Bearer <token>
Accept: application/json
Content-Type: application/json
```

El token debe tener la habilidad:

```text
sit:sync
```

Un token sin esa habilidad recibe `403`.

### 4.2 Obtención y rotación del token

El token se genera en PLD con un usuario dedicado para SIT:

```bash
php artisan sit:token <usuario> --name="SIT Producción"
```

Para rotar el token existente:

```bash
php artisan sit:token <usuario> --name="SIT Producción" --revoke
```

El comando:

- Verifica que el usuario exista.
- Revoca el token anterior si se usa `--revoke`.
- Genera un token con habilidad `sit:sync`.
- Muestra el token en texto plano **una sola vez**.

El token debe almacenarse en el gestor de secretos de SIT y rotarse periódicamente. No debe enviarse en URLs ni en logs.

### 4.3 Restricciones adicionales

| Control | Valor |
|---|---|
| Rate limit | 30 solicitudes por minuto por token/IP (configurable). |
| Registros por solicitud | 1,000 máximo (configurable). |
| Tamaño máximo del body | 10 MB (configurable). |
| IP allowlist | Opcional, configurable por PLD. |
| Métodos permitidos | Solo `POST` para cargas y `GET` para consultas. |

Las solicitudes que excedan el límite reciben `429` o `413` según corresponda.

### 4.4 Variables de entorno

| Variable | Valor por defecto | Descripción |
|---|---|---|
| `SIT_SYNC_IDSISTEMA` | `1` | ID de SIT en `catSistemas`. |
| `SIT_SYNC_ABILITY` | `sit:sync` | Habilidad requerida por el token. |
| `SIT_SYNC_MAX_REGISTROS` | `1000` | Máximo de registros por lote. |
| `SIT_SYNC_CHUNK_SIZE` | `200` | Registros procesados por bloque. |
| `SIT_SYNC_RATE_LIMIT` | `30` | Solicitudes por minuto. |
| `SIT_SYNC_MAX_PAYLOAD_BYTES` | `10485760` | Tamaño máximo del body (10 MB). |
| `SIT_SYNC_ALLOWED_IPS` | vacío | IPs permitidas, separadas por coma. Vacío = sin restricción. |
| `SIT_SYNC_LOTE_STALE_MINUTES` | `30` | Minutos para considerar abandonado un lote en proceso. |
| `SIT_SYNC_RETENCION_DIAS` | `90` | Retención recomendada de lotes y payloads. |
| `SIT_SYNC_GENERAR_ALERTAS_DEFAULT` | `false` | Valor por defecto del flag. |
| `SIT_SYNC_EVALUAR_RIESGO_DEFAULT` | `false` | Valor por defecto del flag. |
| `SIT_SYNC_EMITIR_REPORTE_DEFAULT` | `false` | Valor por defecto del flag. |
| `SIT_SYNC_APLICAR_CANCELACION_DEFAULT` | `false` | Valor por defecto del flag. |
| `SIT_SYNC_VALIDAR_PATRONES` | `false` | Si `true`, solo acepta patrones del catálogo. |

### 4.5 Manejo de errores seguro

PLD no devuelve:

- Consultas SQL.
- Trazas de excepción.
- Rutas internas del servidor.
- Credenciales o tokens.

En caso de error inesperado se devuelve un `error_id` para correlación con los logs internos.

---

## 5. Convenciones

| Dato | Formato |
|---|---|
| Fechas | `YYYY-MM-DD` |
| Horas | `HH:MM:SS` (24 horas) |
| Booleanos | `true` / `false` (también se aceptan `1` / `0`) |
| Montos | Decimal con punto, máximo 2 decimales |
| Tipo de cambio | Decimal con punto, hasta 6 decimales |
| IDs externos | String estable, máximo 255 caracteres, sin espacios |
| `batch_id` | String estable, máximo 64 caracteres, sin espacios |
| Codificación | UTF-8 |

**Importante:** los catálogos (`IDMoneda`, `IDFormaPago`, `IDTipoPago`, `IDNacionalidad`, `IDEstado`, `IDOcupacionGiro`, `IDTipoPersona`) son los de PLD, no los de SIT. SIT debe mapear sus códigos internos a los valores de PLD antes de enviar.

---

## 6. Sobre común de solicitud

```json
{
  "batch_id": "SIT-CLI-20261124-0001",
  "modo": "upsert",
  "generar_alertas": false,
  "evaluar_riesgo": false,
  "emitir_reporte": false,
  "registros": []
}
```

| Campo | Tipo | Obligatorio | Descripción |
|---|---|---|---|
| `batch_id` | string(64) | Sí | Identificador único del lote asignado por SIT. Permite idempotencia y consulta posterior. |
| `modo` | string | No | `upsert` o `insert_only`. Por defecto depende de la entidad. |
| `generar_alertas` | boolean | No | Si `true`, PLD ejecuta el análisis de alertas correspondiente. Por defecto `false`. |
| `evaluar_riesgo` | boolean | No | Solo clientes. Si `true`, recalcula listas, PPE y alto riesgo. Por defecto `false`. |
| `emitir_reporte` | boolean | No | Solo alertas. Si `true`, emite/actualiza el reporte regulatorio. Por defecto `false`. |
| `aplicar_reglas_cancelacion` | boolean | No | Solo operaciones. Si `true`, aplica espejo de prima y anulación de pagos base en cancelaciones. Por defecto `false`. |
| `registros` | array | Sí | Lista de registros. Mínimo 1, máximo 1,000. |

### 6.1 Modos por entidad

| Entidad | Modo por defecto | Modos permitidos |
|---|---|---|
| Clientes | `upsert` | `upsert`, `insert_only` |
| Operaciones | `insert_only` | `insert_only` |
| Pagos | `insert_only` | `insert_only` |
| Alertas | `upsert` | `upsert`, `insert_only` |

- **Clientes:** `upsert` permite actualizar datos maestros del mismo cliente.
- **Operaciones y pagos:** si el registro ya existe, se omite. Nunca se actualiza.
- **Alertas:** `upsert` permite actualizar el ciclo de vida (`Estatus`, `Descripcion`, `Razones`, `Evidencias`, montos y fechas), pero no `Patron`, `IDCliente` ni `IDOperacion`.

---

## 7. Respuesta estándar

### 7.1 Estructura

```json
{
  "success": true,
  "message": "Carga procesada correctamente.",
  "data": {
    "received": 1000,
    "processed": 995,
    "inserted": 900,
    "updated": 0,
    "omitted": 95,
    "failed": 5
  },
  "errors": [],
  "warnings": [],
  "meta": {
    "batch_id": "SIT-CLI-20261124-0001",
    "lote_id": 123,
    "status": "completado",
    "processing_time": 2.45,
    "replay": false,
    "errors_truncated": false,
    "status_url": "/api/sit/lotes/SIT-CLI-20261124-0001"
  }
}
```

### 7.2 Significado de los contadores

| Campo | Descripción |
|---|---|
| `received` | Registros recibidos en el lote. |
| `processed` | Registros procesados correctamente (insertados + actualizados + omitidos). |
| `inserted` | Registros nuevos insertados. |
| `updated` | Registros existentes actualizados (solo clientes y alertas). |
| `omitted` | Registros válidos que no se insertaron por ya existir o por idempotencia. |
| `failed` | Registros rechazados por validación o error de procesamiento. |

`processed = inserted + updated + omitted`.

### 7.3 Errores y advertencias

- `errors`: registros rechazados. El lote puede ser parcial.
- `warnings`: registros válidos pero omitidos, por ejemplo un duplicado con datos distintos en operaciones o pagos.

Cada elemento tiene:

```json
{
  "record_id": "SIT-O-000456",
  "field": "FolioPoliza",
  "message": "La operación ya existe; se omitió el registro.",
  "code": "DUPLICADO_OMITIDO"
}
```

### 7.4 Códigos HTTP

| Código | Cuándo |
|---|---|
| `201` | Todos los registros se insertaron/actualizaron correctamente. |
| `200` | Reenvío idempotente o todos los registros fueron omitidos. |
| `207` | Procesamiento parcial: algunos registros fallaron. |
| `400` | JSON malformado o contenido no interpretable. |
| `401` | Token ausente o inválido. |
| `403` | Token sin habilidad `sit:sync` o IP no permitida. |
| `409` | `batch_id` ya utilizado con un payload distinto, o lote en proceso. |
| `413` | Body o número de registros excedido. |
| `415` | `Content-Type` distinto de `application/json`. |
| `422` | Todos los registros son inválidos o el sobre es incorrecto. |
| `429` | Rate limit excedido. |
| `500` | Error interno. Reintentar con backoff. |

### 7.5 Ejemplo de respuesta parcial

```json
{
  "success": false,
  "message": "La carga se procesó parcialmente.",
  "data": {
    "received": 3,
    "processed": 1,
    "inserted": 1,
    "updated": 0,
    "omitted": 0,
    "failed": 2
  },
  "errors": [
    {
      "record_id": "SIT-C-000124",
      "field": "RFC",
      "message": "El RFC es obligatorio.",
      "code": "CAMPO_REQUERIDO"
    },
    {
      "record_id": "SIT-C-000125",
      "field": "domicilios.0.IDEstado",
      "message": "El estado no existe en catEstados.",
      "code": "CATALOGO_INEXISTENTE"
    }
  ],
  "warnings": [],
  "meta": {
    "batch_id": "SIT-CLI-20261124-0002",
    "lote_id": 124,
    "status": "parcial",
    "processing_time": 1.12,
    "replay": false,
    "errors_truncated": false,
    "status_url": "/api/sit/lotes/SIT-CLI-20261124-0002"
  }
}
```

---

## 8. Endpoints de carga

### 8.1 `POST /api/sit/clientes`

Registra o actualiza clientes en `tbClientes`, `tbClientesDomicilio` y `catIDClientesSistema`.

**Idempotencia:**

1. `catIDClientesSistema` con `IDSistema = 1` (SIT) y `NCliente = id_externo`.
2. Si no existe, búsqueda por `RFC`.
3. RFC genérico `XAXX010101000`: búsqueda por nombre + apellidos.

Si `id_externo` apunta a un cliente y el RFC a otro, se rechaza con `REFERENCIA_AMBIGUA`.

#### Body

```json
{
  "batch_id": "SIT-CLI-20261124-0001",
  "modo": "upsert",
  "evaluar_riesgo": false,
  "registros": [
    {
      "id_externo": "SIT-C-000123",
      "RFC": "PELJ900101AB1",
      "nombre": "JUAN",
      "apellidoPaterno": "PEREZ",
      "apellidoMaterno": "LOPEZ",
      "razonSocial": null,
      "IDTipoPersona": 1,
      "CURP": "PELJ900101HDFRRN01",
      "IDOcupacionGiro": 123,
      "fechaNacimiento": "1990-01-01",
      "fechaConstitucion": null,
      "folioMercantil": null,
      "IDNacionalidad": "MX",
      "IDEstadoNacimiento": 9,
      "Preguntas": null,
      "ingresosEstimados": 15000.00,
      "Activo": true,
      "domicilios": [
        {
          "calle": "AV. REFORMA",
          "noExterior": "123",
          "noInterior": null,
          "colonia": "CENTRO",
          "CP": "06000",
          "IDEstado": 9,
          "municipio": "CUAUHTEMOC",
          "localidad": "CIUDAD DE MEXICO",
          "telefono": "5555555555"
        }
      ]
    }
  ]
}
```

#### Campos del cliente

| Campo | Tipo | Obligatorio | Reglas |
|---|---|---|---|
| `id_externo` | string(255) | Sí | Único y estable. |
| `RFC` | string(20) | Sí | Se normaliza a mayúsculas. Inmutable en actualización. |
| `nombre` | string(255) | Condicional | Obligatorio para persona física (`IDTipoPersona = 1`). |
| `apellidoPaterno` | string(255) | No | Recomendado para persona física. |
| `apellidoMaterno` | string(255) | No | — |
| `razonSocial` | string(255) | Condicional | Obligatorio para persona moral (`IDTipoPersona = 2`). |
| `IDTipoPersona` | integer | Sí | `1` = Física, `2` = Moral. |
| `CURP` | string(18) | No | Se normaliza a mayúsculas. |
| `IDOcupacionGiro` | integer/string | No | ID de `catOcupacionesGiros` o `CVE_GIRO`. Se resuelve al ID. |
| `fechaNacimiento` | date | No | `YYYY-MM-DD`. |
| `fechaConstitucion` | date | No | `YYYY-MM-DD`. |
| `folioMercantil` | string(255) | No | — |
| `IDNacionalidad` | string | Sí | Debe existir en `catNacionalidad` (ej. `MX`). |
| `IDEstadoNacimiento` | integer/string | No | ID, clave de entidad o nombre de `catEstados`. |
| `Preguntas` | text | No | — |
| `ingresosEstimados` | decimal | No | Mayor o igual a 0. |
| `Activo` | boolean | No | Por defecto `true` en alta; se conserva si se omite en actualización. |
| `domicilios` | array | Sí | Mínimo 1. |

#### Campos del domicilio

| Campo | Tipo | Obligatorio | Reglas |
|---|---|---|---|
| `calle` | string(255) | Sí | — |
| `noExterior` | string(255) | No | — |
| `noInterior` | string(255) | No | — |
| `colonia` | string(255) | Sí | — |
| `CP` | string(10) | Sí | — |
| `IDEstado` | integer/string | Sí | ID, clave de entidad o nombre de `catEstados`. |
| `municipio` | string(255) | Sí | — |
| `localidad` | string(255) | No | — |
| `telefono` | string(20) | No | — |

#### Reglas de actualización

- Solo se actualiza el mismo cliente identificado por `id_externo` o RFC.
- Los campos omitidos conservan su valor actual.
- Si llega `domicilios`, se reemplazan los domicilios actuales y se registra el estado anterior en las tablas de log.
- `RFC` e `IDTipoPersona` no pueden cambiar para un cliente existente.
- `TipoPersona` se fija en `Cliente` y `ckAgente = 0`.
- Sin `evaluar_riesgo = true`, se conservan `CoincideEnListasNegras`, `EsPPEActivo` y `EsAltoRiesgo`.
- Con `evaluar_riesgo = true`, se ejecuta `RegistroPLDService` y pueden generarse alertas de nivel cliente.

#### Respuesta exitosa

```json
{
  "success": true,
  "message": "Carga procesada correctamente.",
  "data": {
    "received": 1,
    "processed": 1,
    "inserted": 1,
    "updated": 0,
    "omitted": 0,
    "failed": 0
  },
  "errors": [],
  "warnings": [],
  "meta": {
    "batch_id": "SIT-CLI-20261124-0001",
    "lote_id": 123,
    "status": "completado",
    "processing_time": 0.42,
    "replay": false,
    "errors_truncated": false,
    "status_url": "/api/sit/lotes/SIT-CLI-20261124-0001"
  }
}
```

---

### 8.2 `POST /api/sit/operaciones`

Registra operaciones en `tbOperaciones` y, opcionalmente, beneficiarios en `tbOperacionesBeneficiarios`.

**Idempotencia:** llave natural `(FolioPoliza, FolioEndoso)`. La base ya tiene el índice único `uniq_poliza_endoso_scoped`.

**Modo:** solo `insert_only`. Si la operación ya existe, se omite y se devuelve `warning` con código `DUPLICADO_OMITIDO`. No se actualiza.

#### Body

```json
{
  "batch_id": "SIT-OPS-20261124-0001",
  "modo": "insert_only",
  "generar_alertas": false,
  "registros": [
    {
      "id_externo": "SIT-O-000456",
      "cliente_id_externo": "SIT-C-000123",
      "FolioPoliza": "POL-0001-0001",
      "FolioEndoso": null,
      "FechaEmision": "2026-11-10",
      "PrimaTotal": 150000.00,
      "IDMoneda": "MXN",
      "FechaInicioVigencia": "2026-11-10",
      "FechaFinVigencia": "2027-11-10",
      "GastosEmision": 0.00,
      "IDFormaPago": 1,
      "IDTipoPago": 4,
      "RFCAgente": "HEAJ9005137N7",
      "CURPAgente": "HEAJ900513HMCLRRA7",
      "NombreAgente": "JUAN",
      "APaternoAgente": "HERNANDEZ",
      "AMaternoAgente": "AGUILAR",
      "RazonSocialAgente": null,
      "PagaTercero": false,
      "EsquemaDePago": "ANU01",
      "EsEndosoCancelacion": false,
      "tipoDocumento": "POLIZA",
      "beneficiarios": []
    }
  ]
}
```

#### Campos de la operación

| Campo | Tipo | Obligatorio | Reglas |
|---|---|---|---|
| `id_externo` | string(255) | Sí | Único y estable. |
| `cliente_id_externo` | string(255) | Sí | Debe existir o resolverse por `IDCliente`. |
| `IDCliente` | integer | No | Respaldo local. Si se envía junto con `cliente_id_externo`, deben coincidir. |
| `FolioPoliza` | string(40) | Sí | Se normaliza con `trim`. |
| `FolioEndoso` | string(40) | No | `null` o vacío = emisión. |
| `FechaEmision` | date | Sí | `YYYY-MM-DD`. |
| `PrimaTotal` | decimal(15,2) | Sí | — |
| `IDMoneda` | string | Sí | `MXN` o `USD` (catálogo actual). |
| `FechaInicioVigencia` | date | Sí | — |
| `FechaFinVigencia` | date | Sí | Debe ser mayor o igual a `FechaInicioVigencia`. |
| `GastosEmision` | decimal(15,2) | Sí | — |
| `IDFormaPago` | integer | No | Debe existir en `catFormaPagos`. |
| `IDTipoPago` | integer | No | Debe existir en `catTipoPagos`. |
| `RFCAgente` | string(14) | No | — |
| `CURPAgente` | string(18) | No | — |
| `NombreAgente` | string(100) | No | — |
| `APaternoAgente` | string(100) | No | — |
| `AMaternoAgente` | string(100) | No | — |
| `RazonSocialAgente` | string(255) | No | — |
| `PagaTercero` | boolean | Sí | — |
| `EsquemaDePago` | string(255) | No | — |
| `EsEndosoCancelacion` | boolean | Sí | — |
| `tipoDocumento` | string(50) | No | — |
| `beneficiarios` | array | No | Ver tabla siguiente. |

#### Campos del beneficiario

| Campo | Tipo | Obligatorio |
|---|---|---|
| `RFC` | string(13) | No |
| `CURP` | string(18) | No |
| `nombre` | string(100) | No |
| `apellidoPaterno` | string(100) | No |
| `apellidoMaterno` | string(100) | No |
| `razonSocial` | string(255) | No |
| `preferente` | boolean | No |
| `porcentajeParticipacion` | decimal(5,2) | No |

#### Reglas de cancelación

- `EsEndosoCancelacion = true` se guarda tal cual.
- La corrección espejo de la prima (`PrimaCancelacionService`) y la anulación de pagos base **solo** se ejecutan si `aplicar_reglas_cancelacion = true`.
- Por defecto, la operación se persiste exactamente como la envía SIT y no se alteran pagos existentes.

#### Alertas opcionales

- La carga de operaciones **no genera alertas nuevas** por sí misma. Los patrones de riesgo se evalúan cuando se cargan los pagos con `generar_alertas = true`, reutilizando `AnalisisPagosService`.
- Las alertas de cancelación y PPE de operaciones siguen siendo generadas exclusivamente por los flujos actuales de PLD (`/api/insertar/operacion` y `/api/insertar/operacion-pago`), para no duplicar ni alterar sus reglas.
- `aplicar_reglas_cancelacion = true` solo aplica el espejo de prima y la anulación de pagos base en operaciones de cancelación; no crea la alerta de cancelación.

---

### 8.3 `POST /api/sit/pagos`

Registra pagos en `tbOperacionesPagos`.

**Idempotencia:** `id_externo` en `sit_referencias_externas`. Si ya existe, se omite. No se actualiza.

#### Body

```json
{
  "batch_id": "SIT-PAG-20261124-0001",
  "modo": "insert_only",
  "generar_alertas": false,
  "registros": [
    {
      "id_externo": "SIT-P-000789",
      "operacion_id_externo": "SIT-O-000456",
      "IDOperacion": null,
      "cliente_id_externo": "SIT-C-000123",
      "IDCliente": null,
      "Monto": 150000.00,
      "IDMoneda": "MXN",
      "IDFormaPago": 1,
      "TipoCambio": 1.000000,
      "FechaPago": "2026-11-10",
      "PagaTercero": false,
      "AvisoDeCobro": null,
      "folioPoliza": "POL-0001-0001",
      "folioEndoso": null
    }
  ]
}
```

#### Campos del pago

| Campo | Tipo | Obligatorio | Reglas |
|---|---|---|---|
| `id_externo` | string(255) | Sí | Único y estable. |
| `operacion_id_externo` | string(255) | Sí | Debe existir o resolverse por `IDOperacion`. |
| `IDOperacion` | integer | No | Respaldo local. Si se envía junto con `operacion_id_externo`, deben coincidir. |
| `cliente_id_externo` | string(255) | Sí | Pagador. Debe existir. |
| `IDCliente` | integer | No | Respaldo local. |
| `Monto` | decimal(18,2) | Sí | Mayor a 0. |
| `IDMoneda` | string | Sí | `MXN` o `USD`. |
| `IDFormaPago` | integer | Sí | Debe existir en `catFormaPagos`. |
| `TipoCambio` | decimal(18,6) | Sí | Mayor o igual a 0.000001. |
| `FechaPago` | date | Sí | `YYYY-MM-DD`. |
| `PagaTercero` | boolean | Sí | — |
| `AvisoDeCobro` | string(255) | No | — |
| `folioPoliza` | string(50) | No | Si se envía, debe coincidir con la operación. |
| `folioEndoso` | string(50) | No | Si se envía, debe coincidir con la operación. |

#### Reglas de negocio

- El pagador puede ser distinto al titular de la operación si `PagaTercero = true`.
- La suma de pagos de una operación no puede exceder `abs(PrimaTotal)`.
- Si la operación ya está pagada en su totalidad, el pago se rechaza con `OPERACION_PAGADA`.
- Si el pago excede la prima, se rechaza con `PAGO_EXCEDE_PRIMA`.
- Los pagos se agrupan por operación. Si `generar_alertas = true`, el análisis de patrones se ejecuta **una vez por operación** al final del lote.
- Con `generar_alertas = true` se reutiliza `AnalisisPagosService` y se crean alertas, vínculos `tbPagosAlertas` y reportes regulatorios cuando corresponda.
- Sin `generar_alertas`, el pago solo se persiste y queda disponible para los procesos actuales de PLD.

---

### 8.4 `POST /api/sit/alertas`

Registra o actualiza alertas en `tbAlertas` y, opcionalmente, sus vínculos en `tbPagosAlertas`.

**Idempotencia:**

1. `id_externo` en `sit_referencias_externas`.
2. Si no existe, `(IDOperacion, Patron)`.
3. Si no existe, `(IDCliente, Patron, IDOperacion NULL)`.
4. `Actividad vulnerable`: `ActividadVulnerableUnica` por identidad (RFC/CURP/nombre).

#### Body

```json
{
  "batch_id": "SIT-ALE-20261124-0001",
  "modo": "upsert",
  "emitir_reporte": false,
  "registros": [
    {
      "id_externo": "SIT-A-000999",
      "Patron": "Fraccionado",
      "Estatus": "Generado",
      "cliente_id_externo": "SIT-C-000123",
      "operacion_id_externo": "SIT-O-000456",
      "Folio": null,
      "Cliente": null,
      "Poliza": null,
      "FechaDeteccion": "2026-11-10",
      "HoraDeteccion": "12:00:00",
      "FechaOperacion": "2026-11-10",
      "HoraOperacion": "12:00:00",
      "MontoOperacion": 150000.00,
      "InstrumentoMonetario": "Efectivo",
      "RFCAgente": null,
      "Agente": null,
      "Descripcion": "Pagos fraccionados detectados",
      "Razones": "Prima liquidada en 2 pagos.",
      "Evidencias": "",
      "IDMoneda": "MXN",
      "pagos": [
        {
          "pago_id_externo": "SIT-P-000789",
          "InstrumentoMonetario": "Efectivo"
        }
      ]
    }
  ]
}
```

#### Campos de la alerta

| Campo | Tipo | Obligatorio | Reglas |
|---|---|---|---|
| `id_externo` | string(255) | Sí | Único y estable. |
| `Patron` | string(255) | Sí | Patrón de alertamiento. Ver catálogo de patrones. |
| `Estatus` | string | Sí | Ver catálogo de estatus. |
| `cliente_id_externo` | string(255) | Sí | Debe existir. |
| `operacion_id_externo` | string(255) | No | Si viene, debe existir y corresponder al cliente. |
| `Folio` | string(255) | No | Folio de la alerta. |
| `Cliente` | string(255) | No | Si se omite, se toma de `tbClientes`. |
| `Poliza` | string(255) | No | Si se omite y hay operación, se toma `FolioPoliza`. |
| `FechaDeteccion` | date | No | Por defecto, fecha de la operación o fecha actual. |
| `HoraDeteccion` | time | No | Por defecto, hora actual. |
| `FechaOperacion` | date | No | Si se omite y hay operación, se toma `FechaEmision`. |
| `HoraOperacion` | time | No | — |
| `MontoOperacion` | decimal(18,2) | No | Si se omite y hay operación, se toma `PrimaTotal`. |
| `InstrumentoMonetario` | string(255) | No | Texto o ID de `catFormaPagos`; se resuelve a texto. |
| `RFCAgente` | string(255) | No | Si se omite y hay operación, se toma de la operación. |
| `Agente` | string(255) | No | Si se omite y hay operación, se arma con los datos del agente. |
| `Descripcion` | string(255) | Sí | — |
| `Razones` | text | Sí | — |
| `Evidencias` | text | No | Si se envía array, se guarda como JSON. |
| `IDReporteOP` | integer | No | — |
| `IDMoneda` | string(10) | No | `MXN` o `USD`. |
| `pagos` | array | No | Vínculos a `tbPagosAlertas`. |

#### Vínculos de pagos

| Campo | Tipo | Obligatorio | Reglas |
|---|---|---|---|
| `pago_id_externo` | string(255) | Sí | Debe existir y pertenecer a la operación de la alerta. |
| `IDOperacionPago` | integer | No | Respaldo local. |
| `InstrumentoMonetario` | string(255) | No | Si se omite, se toma de la forma de pago del pago. |

#### Reglas de actualización de alertas

- Se permite actualizar: `Estatus`, `Descripcion`, `Razones`, `Evidencias`, `MontoOperacion`, `FechaDeteccion`, `HoraDeteccion`, `FechaOperacion`, `HoraOperacion`, `InstrumentoMonetario`, `IDMoneda`.
- No se permite cambiar: `Patron`, `IDCliente`, `IDOperacion`.
- Para `Actividad vulnerable` se permite reutilizar la alerta existente por identidad, aunque el `IDCliente` sea un duplicado.
- Si `emitir_reporte = true` y el estatus es `Por reportar`, `Enviado` o `Reportado`, se emite/actualiza el reporte regulatorio con `ReporteRegulatorioService`.
- La emisión es idempotente por `IDRegistroAlerta`.

---

## 9. Endpoints de consulta

### 9.1 `GET /api/sit/lotes`

Lista lotes con filtros.

**Query params:**

| Parámetro | Tipo | Descripción |
|---|---|---|
| `entidad` | string | `clientes`, `operaciones`, `pagos`, `alertas`. |
| `estado` | string | `recibido`, `procesando`, `interrumpido`, `completado`, `parcial`, `fallido`. |
| `desde` | date | Fecha inicial de recepción. |
| `hasta` | date | Fecha final de recepción. |
| `page` | integer | Página. |
| `per_page` | integer | Registros por página, máximo 100. |

**Respuesta:**

```json
{
  "success": true,
  "data": [
    {
      "batch_id": "SIT-CLI-20261124-0001",
      "entidad": "clientes",
      "intento": 1,
      "estado": "completado",
      "recibidos": 1000,
      "procesados": 995,
      "insertados": 900,
      "actualizados": 95,
      "omitidos": 0,
      "fallidos": 5,
      "iniciado_at": "2026-11-24 10:00:00",
      "finalizado_at": "2026-11-24 10:00:02",
      "tiempo_ms": 2450
    }
  ],
  "meta": {
    "page": 1,
    "per_page": 50,
    "total": 1
  }
}
```

### 9.2 `GET /api/sit/lotes/{batch_id}`

Devuelve el detalle del lote y el historial de intentos.

```json
{
  "success": true,
  "data": {
    "batch_id": "SIT-CLI-20261124-0001",
    "entidad": "clientes",
    "intentos": [
      {
        "intento": 1,
        "estado": "parcial",
        "payload_hash": "f3a9...",
        "recibidos": 1000,
        "procesados": 995,
        "insertados": 900,
        "actualizados": 95,
        "omitidos": 0,
        "fallidos": 5,
        "iniciado_at": "2026-11-24 10:00:00",
        "finalizado_at": "2026-11-24 10:00:02",
        "tiempo_ms": 2450,
        "errores_resumen": [
          {
            "code": "CAMPO_REQUERIDO",
            "field": "RFC",
            "count": 3
          }
        ]
      }
    ]
  },
  "meta": {
    "total_intentos": 1
  }
}
```

### 9.3 `GET /api/sit/lotes/{batch_id}/registros`

Devuelve el resultado por registro.

**Query params:** `accion` (`insertado`, `actualizado`, `omitido`, `error`), `page`, `per_page`.

```json
{
  "success": true,
  "data": [
    {
      "indice": 1,
      "id_externo": "SIT-C-000123",
      "id_local": 7001,
      "accion": "insertado",
      "payload_hash": "a1b2...",
      "errores": [],
      "warnings": []
    }
  ],
  "meta": {
    "batch_id": "SIT-CLI-20261124-0001",
    "lote_id": 123,
    "intento": 1,
    "page": 1,
    "per_page": 50,
    "total": 1000
  }
}
```

### 9.4 `GET /api/sit/lotes/{batch_id}/errores`

Devuelve todos los errores del lote, paginados.

```json
{
  "success": true,
  "data": [
    {
      "indice": 12,
      "record_id": "SIT-C-000124",
      "field": "RFC",
      "message": "El RFC es obligatorio.",
      "code": "CAMPO_REQUERIDO"
    }
  ],
  "meta": {
    "batch_id": "SIT-CLI-20261124-0001",
    "lote_id": 123,
    "intento": 1,
    "page": 1,
    "per_page": 100,
    "total": 5,
    "total_errores": 5
  }
}
```

---

## 10. Catálogos y valores permitidos

### 10.1 Sistemas

| IDSistema | Sistema |
|---|---|
| 1 | SIT |
| 2 | Xpertys |

### 10.2 Tipo de persona

| IDTipoPersona | Valor |
|---|---|
| 1 | Física |
| 2 | Moral |

### 10.3 Monedas

| IDMoneda | Moneda |
|---|---|
| MXN | Peso mexicano |
| USD | Dólar estadounidense |

Si SIT requiere otra moneda, primero debe agregarse a `catMonedas`.

### 10.4 Formas de pago (ejemplos)

| IDFormaPago | FormaPago |
|---|---|
| 1 | Efectivo |
| 2 | Cheque nominativo |
| 3 | Transferencia electrónica de fondos |
| 4 | Tarjeta de crédito |
| 5 | Monedero electrónico |
| 6 | Dinero electrónico |
| 28 | Tarjeta de débito |
| 99 | Por definir |

El catálogo completo está en `catFormaPagos`.

### 10.5 Tipos de pago

| IDTipoPago | TipoPago |
|---|---|
| 1 | Mensual |
| 2 | Pagos parciales |
| 3 | Trimestral |
| 4 | Una sola exhibición |
| 5 | Fraccionado |

### 10.6 Nacionalidades

Se usa el catálogo `catNacionalidad` con claves ISO, por ejemplo:

| IDNacionalidad | Nacionalidad |
|---|---|
| MX | Mexicana |
| US | Estadounidense |
| CA | Canadiense |

### 10.7 Estados

`IDEstado` acepta:

- ID numérico de `catEstados` (ej. `9`).
- Clave de entidad (ej. `DF`).
- Nombre del estado (ej. `Ciudad de México`).

### 10.8 Ocupaciones

`IDOcupacionGiro` acepta:

- ID numérico de `catOcupacionesGiros`.
- `CVE_GIRO` del catálogo.
- Nombre de la ocupación (coincidencia normalizada).

### 10.9 Patrones de alerta

Valores usados actualmente por PLD:

| Patrón |
|---|
| `Fraccionado` |
| `Acumulado Efectivo` |
| `Monto` |
| `PPE` |
| `Monto Inusual` |
| `Cancelacion` |
| `Personas Bloqueadas` |
| `Actividad vulnerable` |
| `Zona geografica` |
| `Nuevo` |

Si SIT requiere un patrón nuevo, debe acordarse con PLD antes de enviarlo.

### 10.10 Estatus de alerta

| Estatus |
|---|
| `Generado` |
| `Analizado` |
| `Cerrado` |
| `Por reportar` |
| `Enviado` |
| `Reportado` |
| `Detectado` |

---

## 11. Idempotencia y reintentos

### 11.1 Idempotencia del lote

- `batch_id` identifica el lote.
- `intento` identifica el reenvío.
- `payload_hash` identifica el contenido.

Comportamiento:

| Caso | Respuesta |
|---|---|
| Mismo `batch_id`, mismo hash, lote terminado | `200`, `replay: true`, sin reprocesar. |
| Mismo `batch_id`, hash distinto | `409 BATCH_ID_CONFLICTO`. |
| Mismo `batch_id`, lote `fallido` o `interrumpido` | Se permite reintento con `intento + 1`. |
| Mismo `batch_id`, lote `parcial` | Se devuelve replay; para reintentar fallidos usar un nuevo `batch_id`. |
| Mismo `batch_id`, lote `procesando` reciente | `409 LOTE_EN_PROCESO`. |
| Mismo `batch_id`, lote `procesando` abandonado | Se marca como interrumpido y se permite reintento. |

### 11.2 Idempotencia por registro

| Entidad | Llave |
|---|---|
| Clientes | `catIDClientesSistema (IDSistema = 1, NCliente = id_externo)` o RFC. |
| Operaciones | `(FolioPoliza, FolioEndoso_norm)`. |
| Pagos | `sit_referencias_externas (entidad = pagos, id_externo)`. |
| Alertas | `sit_referencias_externas` y llaves naturales por patrón/operación/cliente. |

### 11.3 Matriz de reintentos

| Código | ¿Reintentar? | Acción |
|---|---|---|
| `201` / `200` | No | Lote aplicado. |
| `207` | Sí, solo registros fallidos | Enviar un nuevo lote con los registros corregidos. |
| `409` | No | Resolver conflicto de `batch_id` o esperar a que termine el lote. |
| `413` | No | Reducir tamaño o dividir el lote. |
| `415` | No | Enviar `Content-Type: application/json`. |
| `422` | No | Corregir datos y reenviar. |
| `429` | Sí | Backoff exponencial. |
| `500` | Sí | Backoff exponencial. La idempotencia evita duplicados. |

Recomendación: usar backoff exponencial de 1, 2, 4, 8 y 16 segundos, con máximo 5 intentos.

---

## 12. Dependencias y orden de carga

El orden recomendado es:

1. **Clientes** (`/api/sit/clientes`).
2. **Operaciones** (`/api/sit/operaciones`).
3. **Pagos** (`/api/sit/pagos`).
4. **Alertas** (`/api/sit/alertas`).

Reglas:

- Una operación requiere que su cliente exista.
- Un pago requiere que su operación y su cliente pagador existan.
- Una alerta requiere que su cliente exista; si referencia una operación o un pago, estos deben existir.
- Si una referencia no existe, el registro se rechaza con `REFERENCIA_INEXISTENTE`. Los demás registros del lote continúan.

---

## 13. Trazabilidad y auditoría

PLD registra:

| Medio | Contenido |
|---|---|
| `sit_lotes` | `batch_id`, entidad, estado, contadores, hash, IP, usuario, fechas, duración. |
| `sit_lote_registros` | Resultado por registro: índice, `id_externo`, `id_local`, acción, errores, warnings, hash. |
| `sit_referencias_externas` | Correlación `id_externo` → `id_local` para operaciones, pagos y alertas. |
| `catIDClientesSistema` | Correlación de clientes SIT → PLD. |
| `logApi` | Request/response HTTP (con truncado de payloads grandes). |
| Archivo de payload | JSON crudo del lote en `storage/app/private/sit-lotes/{entidad}/{batch_id}/{intento}.json`, con hash. |

Consultas disponibles:

- `GET /api/sit/lotes`
- `GET /api/sit/lotes/{batch_id}`
- `GET /api/sit/lotes/{batch_id}/registros`
- `GET /api/sit/lotes/{batch_id}/errores`

La retención de lotes y payloads es configurable (`SIT_SYNC_RETENCION_DIAS`, por defecto 90 días).

---

## 14. Códigos de error

| Código | HTTP | Descripción |
|---|---|---|
| `AUTENTICACION_REQUERIDA` | 401 | Token ausente o inválido. |
| `SIN_PERMISO` | 403 | Token sin habilidad `sit:sync` o IP no permitida. |
| `JSON_INVALIDO` | 400 | Body malformado. |
| `CONTENT_TYPE_INVALIDO` | 415 | `Content-Type` distinto de `application/json`. |
| `PAYLOAD_EXCEDIDO` | 413 | Body o número de registros excedido. |
| `SOLICITUD_INVALIDA` | 422 | Sobre de solicitud inválido. |
| `BATCH_ID_REQUERIDO` | 422 | Falta `batch_id`. |
| `BATCH_ID_CONFLICTO` | 409 | `batch_id` ya usado con otro payload. |
| `LOTE_EN_PROCESO` | 409 | El lote está siendo procesado. |
| `REGISTROS_VACIOS` | 422 | `registros` vacío. |
| `LIMITE_REGISTROS` | 422 | Más de 1,000 registros. |
| `MODO_INVALIDO` | 422 | Modo no permitido para la entidad. |
| `CAMPO_REQUERIDO` | 207/422 | Falta un campo obligatorio. |
| `FORMATO_INVALIDO` | 207/422 | Tipo o formato incorrecto. |
| `CATALOGO_INEXISTENTE` | 207/422 | Valor no existe en catálogo. |
| `REFERENCIA_INEXISTENTE` | 207/422 | Cliente, operación o pago no existe. |
| `REFERENCIA_AMBIGUA` | 207/422 | El identificador externo apunta a más de un registro. |
| `REFERENCIA_INCONSISTENTE` | 207/422 | Los IDs locales y externos no coinciden. |
| `DUPLICADO_OMITIDO` | 200/207 | Registro ya existente; se omitió. |
| `CLIENTE_INMUTABLE` | 207/422 | Se intentó cambiar RFC o tipo de persona. |
| `ALERTA_INMUTABLE` | 207/422 | Se intentó cambiar patrón, cliente u operación de una alerta. |
| `PAGO_EXCEDE_PRIMA` | 207/422 | La suma de pagos excede la prima. |
| `OPERACION_PAGADA` | 207/422 | La operación ya está pagada. |
| `ERROR_LOTE` | 500 | No fue posible confirmar el bloque del lote. |
| `ERROR_REGISTRO` | 207/422 | Error inesperado en un registro. |
| `ERROR_INTERNO` | 500 | Error inesperado. Incluye `error_id`. |

---

## 15. Ejemplos de reenvío idempotente

### Primer envío

```http
POST /api/sit/clientes
```

```json
{
  "batch_id": "SIT-CLI-20261124-0001",
  "registros": [
    {
      "id_externo": "SIT-C-000123",
      "RFC": "PELJ900101AB1",
      "nombre": "JUAN",
      "apellidoPaterno": "PEREZ",
      "apellidoMaterno": "LOPEZ",
      "IDTipoPersona": 1,
      "IDNacionalidad": "MX",
      "domicilios": [
        {
          "calle": "AV. REFORMA",
          "colonia": "CENTRO",
          "CP": "06000",
          "IDEstado": 9,
          "municipio": "CUAUHTEMOC"
        }
      ]
    }
  ]
}
```

Respuesta `201`:

```json
{
  "success": true,
  "message": "Carga procesada correctamente.",
  "data": {
    "received": 1,
    "processed": 1,
    "inserted": 1,
    "updated": 0,
    "omitted": 0,
    "failed": 0
  },
  "errors": [],
  "warnings": [],
  "meta": {
    "batch_id": "SIT-CLI-20261124-0001",
    "lote_id": 123,
    "status": "completado",
    "processing_time": 0.42,
    "replay": false,
    "errors_truncated": false,
    "status_url": "/api/sit/lotes/SIT-CLI-20261124-0001"
  }
}
```

### Reenvío del mismo lote

Misma solicitud, mismo `batch_id`, mismo payload.

Respuesta `200`:

```json
{
  "success": true,
  "message": "El lote ya fue procesado previamente.",
  "data": {
    "received": 1,
    "processed": 1,
    "inserted": 1,
    "updated": 0,
    "omitted": 0,
    "failed": 0
  },
  "errors": [],
  "warnings": [],
  "meta": {
    "batch_id": "SIT-CLI-20261124-0001",
    "lote_id": 123,
    "status": "completado",
    "processing_time": 0,
    "replay": true,
    "errors_truncated": false,
    "status_url": "/api/sit/lotes/SIT-CLI-20261124-0001"
  }
}
```

---

## 16. Buenas prácticas para SIT

1. Usar `id_externo` estable y único por entidad; no reutilizarlo para otro registro.
2. Enviar lotes de máximo 1,000 registros; para cargas históricas se recomiendan lotes de 200 a 500 para reducir tiempos de respuesta.
3. Respetar el orden clientes → operaciones → pagos → alertas.
4. Reutilizar el mismo `batch_id` solo para reintentos del mismo payload.
5. Si un lote queda `parcial`, corregir los registros fallidos y enviarlos en un nuevo lote.
6. No enviar IDs internos de PLD como identificador principal; usarlos solo como respaldo.
7. Mapear los catálogos de SIT a los catálogos de PLD antes de enviar.
8. Usar `generar_alertas = false` para cargas históricas y `true` solo para sincronización incremental que deba disparar el análisis de PLD.
9. Para alertas históricas, enviarlas por `/api/sit/alertas` con su estatus real.
10. Implementar backoff exponencial para `429` y `500`.
11. Registrar el `batch_id`, `lote_id` y `meta.status_url` de cada envío para trazabilidad.
12. No registrar tokens ni payloads con datos personales en logs de SIT sin controles de seguridad.

---

## 17. Glosario

| Término | Definición |
|---|---|
| Lote | Conjunto de registros enviados en una solicitud, identificado por `batch_id`. |
| Intento | Reenvío de un lote con el mismo `batch_id`. |
| `payload_hash` | Huella SHA-256 del contenido del lote. |
| `id_externo` | Identificador del registro en SIT. |
| `id_local` | Identificador interno de PLD. |
| `upsert` | Insertar si no existe; actualizar si existe. |
| `insert_only` | Insertar si no existe; omitir si existe. |
| PPE | Persona Políticamente Expuesta. |
| PLD | Prevención de Lavado de Dinero. |

---

## 18. Archivos implementados

**Migraciones:**

- `database/migrations/2026_11_24_000001_create_sit_lotes_table.php`
- `database/migrations/2026_11_24_000002_create_sit_lote_registros_table.php`
- `database/migrations/2026_11_24_000003_create_sit_referencias_externas_table.php`
- `database/migrations/2026_11_24_000004_add_sit_sync_indexes.php`

**Configuración:**

- `config/sit_sync.php`

**Controladores:**

- `app/Http/Controllers/Api/Sit/SitController.php`
- `app/Http/Controllers/Api/Sit/SitClientesController.php`
- `app/Http/Controllers/Api/Sit/SitOperacionesController.php`
- `app/Http/Controllers/Api/Sit/SitPagosController.php`
- `app/Http/Controllers/Api/Sit/SitAlertasController.php`
- `app/Http/Controllers/Api/Sit/SitLotesController.php`

**Servicios:**

- `app/Services/Sit/ProcesadorLote.php`
- `app/Services/Sit/ClienteSyncService.php`
- `app/Services/Sit/OperacionSyncService.php`
- `app/Services/Sit/PagoSyncService.php`
- `app/Services/Sit/AlertaSyncService.php`
- `app/Services/Sit/CatalogoResolver.php`
- `app/Services/Sit/ReferenciaExternaService.php`
- `app/Services/PLD/AlertaOperacionService.php` (fábrica compartida de alertas de operación)

**Modelos:**

- `app/Models/Sit/SitLote.php`
- `app/Models/Sit/SitLoteRegistro.php`
- `app/Models/Sit/SitReferenciaExterna.php`

**Seguridad y comandos:**

- `app/Http/Middleware/EnsureSitSyncAccess.php`
- `app/Console/Commands/CreateSitToken.php`
- `bootstrap/app.php` (alias `sit.sync`)
- `app/Providers/AppServiceProvider.php` (rate limiter)
- `routes/api.php` (grupo `/api/sit`)

**Pruebas:**

- `tests/Feature/SitSync/SitSyncTest.php`

**Documentación y colección:**

- `docs/sit-sync-api.md`
- `docs/postman/SIT-Sync.postman_collection.json`

**Modificado sin cambio de comportamiento:**

- `app/Http/Controllers/OperacionesController.php`: delega `crearAlerta` y `determinarEstatusAlerta` a `AlertaOperacionService`, conservando la lógica original.

---

## 19. Pruebas realizadas

| # | Caso | Resultado |
|---|---|---|
| 1 | Alta masiva de clientes nuevos | OK |
| 2 | Actualización de cliente existente sin duplicar | OK |
| 3 | Operación relacionada con cliente externo | OK |
| 4 | Pago relacionado con operación externa | OK |
| 5 | Alerta con vínculo `tbPagosAlertas` | OK |
| 6 | Duplicados de operación y pago omitidos | OK |
| 7 | Campos obligatorios faltantes / carga parcial | OK (`207`) |
| 8 | Referencias inexistentes | OK (`REFERENCIA_INEXISTENTE`) |
| 9 | Pago que excede la prima | OK (`PAGO_EXCEDE_PRIMA`) |
| 10 | Reenvío del mismo lote | OK (`replay: true`) |
| 11 | `batch_id` reutilizado con payload distinto | OK (`409`) |
| 12 | Actualización de estatus de alerta | OK |
| 13 | Solicitud sin token / sin habilidad | OK (`401` / `403`) |
| 14 | `Content-Type` distinto de JSON | OK (`415`) |
| 15 | Lote que excede el máximo configurado | OK (`422`) |
| 16 | Emisión de reporte regulatorio desde alerta | OK |
| 17 | Consulta de lotes, registros y errores | OK |
| 18 | Lote de 1,000 clientes | OK (aprox. 249 s en UAT) |

La suite existente de PLD se ejecutó para verificar que la extracción de `crearAlerta` no altera el comportamiento de los flujos actuales. Los dos fallos observados en `AlertasActualizarValidacionTest` son previos a esta integración y corresponden a una validación de `rol`/`IDCliente` que ya existía en `AlertasController`; no fueron introducidos por este cambio.

**Nota de rendimiento:** la carga de 1,000 clientes tarda aproximadamente 4 minutos contra UAT por la latencia de la base remota. Para producción se recomiendan lotes de 200 a 500 registros por solicitud. El endpoint ajusta `set_time_limit(0)` para evitar cortes por tiempo de ejecución, pero el tiempo de respuesta debe considerarse en el cliente SIT.

---

## 20. Control de cambios

| Versión | Fecha | Cambio |
|---|---|---|
| 1.0 | 2026-11-24 | Contrato e implementación inicial de integración SIT → PLD. |
