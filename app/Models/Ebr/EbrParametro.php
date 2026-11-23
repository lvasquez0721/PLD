<?php

namespace App\Models\Ebr;

use App\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class EbrParametro extends Model
{
    use HasFactory;

    protected $table = 'ebr_parametros';

    protected $fillable = [
        'version',
        'nombre',
        'activo',
        'vigente_desde',
        'valores',
        'notas',
        'creado_por',
    ];

    protected $casts = [
        'activo' => 'boolean',
        'vigente_desde' => 'date',
        'valores' => 'array',
    ];

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function ejercicios(): HasMany
    {
        return $this->hasMany(EbrEjercicio::class, 'parametros_version_id');
    }

    public function scopeActivos($query)
    {
        return $query->where('activo', true);
    }
}
