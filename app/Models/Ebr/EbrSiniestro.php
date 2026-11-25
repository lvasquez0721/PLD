<?php

namespace App\Models\Ebr;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EbrSiniestro extends Model
{
    protected $table = 'ebr_siniestros';

    protected $fillable = [
        'ejercicio_id', 'no_siniestro', 'no_poliza', 'no_cliente', 'fecha_pago',
        'monto_pagado', 'moneda', 'tipo_cambio', 'num_operaciones_salida',
        'estado', 'producto', 'grupo_producto', 'canal', 'row_hash',
        'tipo_persona', 'edad', 'antiguedad_relacion_anios', 'antiguedad_empresa_anios',
        'ocupacion_giro', 'actividad_nivel_riesgo', 'actividad_agrupada', 'categoria_pld',
        'lista_riesgo', 'agente', 'pais_nacionalidad', 'estado_operacion',
    ];

    protected $casts = [
        'fecha_pago' => 'date',
        'monto_pagado' => 'float',
        'tipo_cambio' => 'float',
        'num_operaciones_salida' => 'integer',
        'edad' => 'float',
        'antiguedad_relacion_anios' => 'float',
        'antiguedad_empresa_anios' => 'float',
        'actividad_nivel_riesgo' => 'integer',
        'lista_riesgo' => 'integer',
    ];

    public function ejercicio(): BelongsTo
    {
        return $this->belongsTo(EbrEjercicio::class, 'ejercicio_id');
    }
}
