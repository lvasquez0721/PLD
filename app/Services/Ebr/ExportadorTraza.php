<?php

namespace App\Services\Ebr;

use App\Models\Ebr\EbrEjercicio;

class ExportadorTraza
{
    /**
     * Escribe un CSV por categoría y regresa las rutas relativas para guardar en ebr_trazas.archivos.
     *
     * @return array<string, array{ruta: string, registros: int}>
     */
    public function guardar(EbrEjercicio $ejercicio, array $detalles, string $hash): array
    {
        $relativa = "ebr/{$ejercicio->anio}/traza/{$hash}";
        $directorio = storage_path("app/private/{$relativa}");

        if (! is_dir($directorio) && ! mkdir($directorio, 0775, true) && ! is_dir($directorio)) {
            return [];
        }

        $archivos = [];

        foreach ($detalles as $categoria => $detalle) {
            $columnas = $detalle['columnas'] ?? [];
            $filas = $detalle['filas'] ?? [];
            $ruta = "{$directorio}/{$categoria}.csv";
            $handle = fopen($ruta, 'wb');

            if ($handle === false) {
                continue;
            }

            // BOM para que Excel abra correctamente los acentos.
            fwrite($handle, "\xEF\xBB\xBF");

            if ($columnas !== []) {
                fputcsv($handle, $this->aplanar($columnas));
            }

            foreach ($filas as $fila) {
                fputcsv($handle, $this->aplanar($fila));
            }

            fclose($handle);

            $archivos[$categoria] = [
                'ruta' => "{$relativa}/{$categoria}.csv",
                'registros' => count($filas),
            ];
        }

        return $archivos;
    }

    private function aplanar(array $fila): array
    {
        return array_map(function ($valor) {
            if (is_array($valor) || is_object($valor)) {
                return json_encode($valor, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }

            if (is_bool($valor)) {
                return $valor ? 'Sí' : 'No';
            }

            return $valor;
        }, $fila);
    }
}
