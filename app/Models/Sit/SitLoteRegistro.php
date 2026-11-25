<?php

namespace App\Models\Sit;

use Illuminate\Database\Eloquent\Model;

class SitLoteRegistro extends Model
{
    protected $table = 'sit_lote_registros';

    protected $fillable = [
        'lote_id',
        'indice',
        'id_externo',
        'id_local',
        'accion',
        'payload_hash',
        'errores',
        'warnings',
        'datos',
    ];

    protected $casts = [
        'indice' => 'integer',
        'id_local' => 'integer',
        'errores' => 'array',
        'warnings' => 'array',
        'datos' => 'array',
    ];

    public function lote()
    {
        return $this->belongsTo(SitLote::class, 'lote_id');
    }
}
