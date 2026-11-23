<?php

namespace App\Models\Ebr;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EbrTraza extends Model
{
    use HasFactory;

    protected $table = 'ebr_trazas';

    protected $fillable = [
        'ejercicio_id',
        'categoria',
        'parametros_version_id',
        'hash_calculo',
        'contenido',
        'archivos',
        'creado_por',
    ];

    protected $casts = [
        'contenido' => 'array',
        'archivos' => 'array',
    ];

    public function ejercicio(): BelongsTo
    {
        return $this->belongsTo(EbrEjercicio::class, 'ejercicio_id');
    }

    public function parametrosVersion(): BelongsTo
    {
        return $this->belongsTo(EbrParametro::class, 'parametros_version_id');
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }
}
