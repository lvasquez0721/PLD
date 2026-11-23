<?php

namespace App\Http\Controllers\Ebr;

use App\Http\Controllers\Controller;
use App\Models\Ebr\EbrEjercicio;
use App\Services\Ebr\ParametrosEbr;
use Illuminate\Http\Request;
use Inertia\Inertia;

class EbrTrazaController extends Controller
{
    public function index(Request $request, EbrEjercicio $ejercicio)
    {
        $categoriasCatalogo = ParametrosEbr::CATEGORIAS;
        $categoriaActual = (string) $request->query('categoria', 'resumen');

        if (! array_key_exists($categoriaActual, $categoriasCatalogo)) {
            $categoriaActual = 'resumen';
        }

        $ultimas = $ejercicio->trazas()
            ->select('id', 'categoria', 'hash_calculo', 'created_at')
            ->orderByDesc('id')
            ->get()
            ->unique('categoria')
            ->keyBy('categoria');

        $categorias = [];
        foreach ($categoriasCatalogo as $clave => $titulo) {
            $traza = $ultimas->get($clave);
            $categorias[] = [
                'clave' => $clave,
                'titulo' => $titulo,
                'disponible' => $traza !== null,
                'hash_calculo' => $traza?->hash_calculo,
                'created_at' => $traza?->created_at?->format('Y-m-d H:i:s'),
            ];
        }

        $trazaActual = $ejercicio->trazas()
            ->where('categoria', $categoriaActual)
            ->orderByDesc('id')
            ->first();

        return Inertia::render('Ebr/Traza', [
            'ejercicio' => [
                'id' => $ejercicio->id,
                'anio' => $ejercicio->anio,
                'nombre' => $ejercicio->nombre,
                'estado' => $ejercicio->estado,
                'calculado_at' => $ejercicio->calculado_at?->format('Y-m-d H:i:s'),
                'hash_calculo' => $ejercicio->hash_calculo,
                'requiere_recalculo' => (bool) $ejercicio->requiere_recalculo,
                'parametros_version' => $ejercicio->parametrosVersion ? [
                    'version' => $ejercicio->parametrosVersion->version,
                    'nombre' => $ejercicio->parametrosVersion->nombre,
                ] : null,
            ],
            'categorias' => $categorias,
            'categoriaActual' => $categoriaActual,
            'traza' => $trazaActual?->contenido,
            'puedeEditar' => $this->puedeEditar(),
        ]);
    }

    public function detalle(EbrEjercicio $ejercicio, string $categoria)
    {
        abort_unless(array_key_exists($categoria, ParametrosEbr::CATEGORIAS), 404);

        $traza = $ejercicio->trazas()
            ->where('categoria', $categoria)
            ->orderByDesc('id')
            ->first();

        $archivos = $traza?->archivos ?? [];
        $ruta = $archivos['detalle']['ruta'] ?? null;
        abort_unless($ruta, 404, 'Esta categoría no tiene detalle descargable.');

        $rutaAbsoluta = storage_path('app/private/'.$ruta);
        abort_unless(is_file($rutaAbsoluta), 404, 'El archivo de detalle ya no está disponible.');

        return response()->download($rutaAbsoluta, "traza_{$categoria}_{$ejercicio->anio}.csv");
    }

    public function export(EbrEjercicio $ejercicio)
    {
        $trazas = $ejercicio->trazas()
            ->orderByDesc('id')
            ->get()
            ->unique('categoria')
            ->keyBy('categoria');

        $contenido = [
            'ejercicio' => [
                'id' => $ejercicio->id,
                'anio' => $ejercicio->anio,
                'hash_calculo' => $ejercicio->hash_calculo,
                'calculado_at' => $ejercicio->calculado_at?->format('Y-m-d H:i:s'),
            ],
            'categorias' => collect(ParametrosEbr::CATEGORIAS)->map(fn ($titulo, $clave) => [
                'categoria' => $clave,
                'titulo' => $titulo,
                'contenido' => $trazas->get($clave)?->contenido,
            ])->values(),
        ];

        return response()->streamDownload(function () use ($contenido) {
            echo json_encode($contenido, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }, "traza_ebr_{$ejercicio->anio}.json", ['Content-Type' => 'application/json']);
    }

    private function puedeEditar(): bool
    {
        $user = auth()->user();

        return $user && $user->hasAnyRole(['Administrador', 'Oficial de cumplimiento']);
    }
}
