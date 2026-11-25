<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Sistema origen
    |--------------------------------------------------------------------------
    |
    | ID de catSistemas que identifica a SIT. En la base actual SIT = 1.
    |
    */
    'idsistema' => (int) env('SIT_SYNC_IDSISTEMA', 1),

    /*
    |--------------------------------------------------------------------------
    | Autenticación
    |--------------------------------------------------------------------------
    */
    'ability' => env('SIT_SYNC_ABILITY', 'sit:sync'),

    /*
    |--------------------------------------------------------------------------
    | Límites de procesamiento
    |--------------------------------------------------------------------------
    */
    'max_registros' => (int) env('SIT_SYNC_MAX_REGISTROS', 1000),
    'chunk_size' => (int) env('SIT_SYNC_CHUNK_SIZE', 200),
    'rate_limit' => (int) env('SIT_SYNC_RATE_LIMIT', 30),
    'max_payload_bytes' => (int) env('SIT_SYNC_MAX_PAYLOAD_BYTES', 10 * 1024 * 1024),

    /*
    |--------------------------------------------------------------------------
    | Seguridad
    |--------------------------------------------------------------------------
    |
    | Lista separada por comas. Vacía = sin restricción de IP.
    |
    */
    'allowed_ips' => array_values(array_filter(array_map('trim', explode(',', (string) env('SIT_SYNC_ALLOWED_IPS', ''))))),

    /*
    |--------------------------------------------------------------------------
    | Lotes
    |--------------------------------------------------------------------------
    */
    'lote_stale_minutes' => (int) env('SIT_SYNC_LOTE_STALE_MINUTES', 30),
    'retencion_dias' => (int) env('SIT_SYNC_RETENCION_DIAS', 90),

    /*
    |--------------------------------------------------------------------------
    | Alertas
    |--------------------------------------------------------------------------
    |
    | Si validar_patrones es true, solo se aceptan los patrones listados.
    | Por defecto se acepta cualquier patrón no vacío para no bloquear
    | patrones nuevos acordados fuera del catálogo.
    |
    */
    'validar_patrones' => (bool) env('SIT_SYNC_VALIDAR_PATRONES', false),

    'patrones_alerta' => [
        'Fraccionado',
        'Acumulado Efectivo',
        'Monto',
        'PPE',
        'Monto Inusual',
        'Cancelacion',
        'Personas Bloqueadas',
        'Actividad vulnerable',
        'Zona geografica',
        'Nuevo',
    ],

    'estatus_alerta' => [
        'Generado',
        'Analizado',
        'Cerrado',
        'Por reportar',
        'Enviado',
        'Reportado',
        'Detectado',
    ],

    /*
    |--------------------------------------------------------------------------
    | Valores por defecto de los flags del sobre
    |--------------------------------------------------------------------------
    */
    'generar_alertas_default' => (bool) env('SIT_SYNC_GENERAR_ALERTAS_DEFAULT', false),
    'evaluar_riesgo_default' => (bool) env('SIT_SYNC_EVALUAR_RIESGO_DEFAULT', false),
    'emitir_reporte_default' => (bool) env('SIT_SYNC_EMITIR_REPORTE_DEFAULT', false),
    'aplicar_reglas_cancelacion_default' => (bool) env('SIT_SYNC_APLICAR_CANCELACION_DEFAULT', false),

];
