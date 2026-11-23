<?php

namespace App\Services\Ebr;

use App\Models\Ebr\EbrEjercicio;

class TrazaEbr
{
    private array $categorias = [];

    private array $detalles = [];

    public function __construct(
        private EbrEjercicio $ejercicio,
        private array $parametros,
    ) {}

    public function categoria(string $clave, string $titulo, array $resultado = []): void
    {
        if (! isset($this->categorias[$clave])) {
            $this->categorias[$clave] = [
                'clave' => $clave,
                'titulo' => $titulo,
                'resultado' => $resultado,
                'pasos' => [],
            ];
        } elseif ($resultado !== []) {
            $this->categorias[$clave]['resultado'] = $resultado;
        }
    }

    public function paso(string $categoria, array $paso): void
    {
        if (! isset($this->categorias[$categoria])) {
            $this->categoria($categoria, ParametrosEbr::CATEGORIAS[$categoria] ?? $categoria);
        }

        $orden = $paso['orden'] ?? (count($this->categorias[$categoria]['pasos']) + 1) * 10;

        $this->categorias[$categoria]['pasos'][] = array_merge([
            'orden' => $orden,
            'tipo' => 'calculo',
            'titulo' => '',
            'descripcion' => '',
            'fuente' => [],
            'entrada' => [],
            'formula' => null,
            'calculo' => [],
            'salida' => [],
            'parametros' => [],
            'muestra' => [],
        ], $paso);
    }

    /**
     * Guarda el detalle completo para el CSV. En la traza solo se expone la muestra.
     */
    public function detalle(string $categoria, array $columnas, array $filas): void
    {
        $this->detalles[$categoria] = [
            'columnas' => array_values($columnas),
            'filas' => array_values($filas),
        ];

        if (! isset($this->categorias[$categoria])) {
            $this->categoria($categoria, ParametrosEbr::CATEGORIAS[$categoria] ?? $categoria);
        }
    }

    public function detalles(): array
    {
        return $this->detalles;
    }

    public function parametros(): array
    {
        return $this->parametros;
    }

    public function toArray(?string $hash = null): array
    {
        $categorias = [];

        foreach ($this->categorias as $clave => $categoria) {
            $detalle = $this->detalles[$clave] ?? null;
            $categoria['detalle'] = [
                'disponible' => $detalle !== null,
                'total_registros' => $detalle ? count($detalle['filas']) : 0,
                'columnas' => $detalle['columnas'] ?? [],
                'muestra' => $detalle ? array_slice($detalle['filas'], 0, 25) : [],
            ];

            usort($categoria['pasos'], fn (array $a, array $b) => $a['orden'] <=> $b['orden']);
            $categorias[] = $categoria;
        }

        return [
            'meta' => [
                'ejercicio_id' => $this->ejercicio->id,
                'anio' => $this->ejercicio->anio,
                'fecha_calculo' => $this->ejercicio->calculado_at?->format('Y-m-d H:i:s'),
                'hash_calculo' => $hash,
                'parametros_version' => $this->ejercicio->parametrosVersion?->version
                    ?? $this->parametros['version_metodologia']
                    ?? null,
            ],
            'categorias' => $categorias,
        ];
    }
}
