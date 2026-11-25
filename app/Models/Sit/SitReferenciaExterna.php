<?php

namespace App\Models\Sit;

use Illuminate\Database\Eloquent\Model;

class SitReferenciaExterna extends Model
{
    protected $table = 'sit_referencias_externas';

    protected $fillable = [
        'entidad',
        'id_externo',
        'id_local',
        'hash_payload',
        'ultimo_lote_id',
    ];

    protected $casts = [
        'id_local' => 'integer',
        'ultimo_lote_id' => 'integer',
    ];
}
