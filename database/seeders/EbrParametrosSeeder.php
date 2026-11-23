<?php

namespace Database\Seeders;

use App\Models\Ebr\EbrParametro;
use App\Services\Ebr\ParametrosEbr;
use Illuminate\Database\Seeder;

class EbrParametrosSeeder extends Seeder
{
    public function run(): void
    {
        $servicio = app(ParametrosEbr::class);
        $version = (string) (config('ebr.version_metodologia') ?? '2025').'.1';

        $parametro = EbrParametro::firstOrCreate(
            ['version' => $version],
            [
                'nombre' => "Metodología EBR {$version}",
                'activo' => true,
                'vigente_desde' => now()->toDateString(),
                'valores' => $servicio->desdeConfig(),
                'notas' => 'Valores iniciales de la metodología 2025. Editables a partir de esta versión.',
            ]
        );

        if (! $parametro->activo) {
            $parametro->update(['activo' => true]);
        }

        EbrParametro::query()
            ->whereKeyNot($parametro->id)
            ->update(['activo' => false]);
    }
}
