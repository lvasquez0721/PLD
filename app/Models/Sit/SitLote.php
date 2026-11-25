<?php

namespace App\Models\Sit;

use Illuminate\Database\Eloquent\Model;

class SitLote extends Model
{
    protected $table = 'sit_lotes';

    protected $fillable = [
        'batch_id',
        'intento',
        'entidad',
        'estado',
        'modo',
        'payload_hash',
        'recibidos',
        'procesados',
        'insertados',
        'actualizados',
        'omitidos',
        'fallidos',
        'errores_resumen',
        'resumen',
        'archivo_payload',
        'usuario_id',
        'ip',
        'user_agent',
        'iniciado_at',
        'finalizado_at',
        'tiempo_ms',
    ];

    protected $casts = [
        'intento' => 'integer',
        'recibidos' => 'integer',
        'procesados' => 'integer',
        'insertados' => 'integer',
        'actualizados' => 'integer',
        'omitidos' => 'integer',
        'fallidos' => 'integer',
        'errores_resumen' => 'array',
        'resumen' => 'array',
        'iniciado_at' => 'datetime',
        'finalizado_at' => 'datetime',
        'tiempo_ms' => 'float',
    ];

    public function registros()
    {
        return $this->hasMany(SitLoteRegistro::class, 'lote_id');
    }
}
