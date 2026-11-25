<?php

namespace App\Http\Controllers\Ebr;

use App\Http\Controllers\Controller;
use App\Models\Ebr\EbrEjercicio;
use App\Models\Ebr\EbrTraza;
use App\Services\Ebr\CalculadoraEbr;
use App\Services\Ebr\DatosLocalesEbr;
use App\Services\Ebr\ExportadorTraza;
use App\Services\Ebr\ParametrosEbr;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class EbrController extends Controller
{
    public function index(Request $request)
    {
        $ejercicios = EbrEjercicio::query()
            ->withCount(['polizas', 'siniestros', 'alertas', 'importaciones'])
            ->orderByDesc('anio')
            ->get()
            ->map(fn (EbrEjercicio $e) => [
                'id' => $e->id,
                'anio' => $e->anio,
                'nombre' => $e->nombre,
                'fecha_inicio' => $e->fecha_inicio?->format('Y-m-d'),
                'fecha_fin' => $e->fecha_fin?->format('Y-m-d'),
                'estado' => $e->estado,
                'fuente_datos' => $e->fuente_datos ?? 'insumos',
                'totales' => $e->totales,
                'polizas_count' => $e->polizas()->where('excluida', false)->distinct()->count('no_poliza'),
                'operaciones_count' => $e->polizas()->where('excluida', false)->count(),
                'siniestros_count' => $e->siniestros_count,
                'alertas_count' => $e->alertas_count,
                'importaciones_count' => $e->importaciones_count,
                'calculado_at' => $e->calculado_at?->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Ebr/Index', [
            'ejercicios' => $ejercicios,
            'puedeEditar' => $this->puedeEditar(),
            'anioSugerido' => max((int) date('Y'), (int) (EbrEjercicio::max('anio') ?? date('Y'))),
            'toast' => session('toast'),
        ]);
    }

    public function store(Request $request)
    {
        $this->autorizarEdicion();

        $data = $request->validate([
            'anio' => ['required', 'integer', 'min:2000', 'max:2100', 'unique:ebr_ejercicios,anio'],
            'fecha_inicio' => ['required', 'date'],
            'fecha_fin' => ['required', 'date', 'after_or_equal:fecha_inicio'],
            'fuente_datos' => ['nullable', 'in:insumos,local'],
            'observaciones' => ['nullable', 'string'],
        ]);

        $fuenteDatos = $data['fuente_datos'] ?? 'insumos';

        $inicio = Carbon::parse($data['fecha_inicio'])->startOfDay();
        $fin = Carbon::parse($data['fecha_fin'])->startOfDay();

        if ($inicio->year !== (int) $data['anio'] || $fin->year !== (int) $data['anio']) {
            return back()->withErrors(['anio' => 'Las fechas del periodo deben corresponder al año del ejercicio.'])->withInput();
        }

        if (! $inicio->isSameDay(Carbon::create((int) $data['anio'], 1, 1)->startOfDay())
            || ! $fin->isSameDay(Carbon::create((int) $data['anio'], 12, 31)->startOfDay())) {
            return back()->withErrors([
                'fecha_inicio' => 'El periodo del ejercicio debe cubrir doce meses, del 1 de enero al 31 de diciembre.',
            ])->withInput();
        }

        $parametrosEbr = app(ParametrosEbr::class);
        $version = $parametrosEbr->activo();
        $parametros = $version->valores;
        $mitigantes = $this->mitigantesConEfecto($parametros['mitigantes'] ?? [], $parametros['niveles_efectividad'] ?? null);

        $ejercicio = EbrEjercicio::create([
            'anio' => $data['anio'],
            'nombre' => "EBR {$data['anio']}",
            'fecha_inicio' => $data['fecha_inicio'],
            'fecha_fin' => $data['fecha_fin'],
            'estado' => 'borrador',
            'fuente_datos' => $fuenteDatos,
            'version_metodologia' => config('ebr.version_metodologia'),
            'parametros_version_id' => $version->id,
            'parametros' => $parametros,
            'mitigantes' => $mitigantes,
            'observaciones' => $data['observaciones'] ?? null,
            'importado_por' => $request->user()?->id,
        ]);

        return redirect()->route('ebr.show', $ejercicio)->with('toast', [
            'type' => 'success',
            'message' => $fuenteDatos === 'local'
                ? "Ejercicio EBR {$ejercicio->anio} creado. Carga los clientes y alertas desde la base local e importa el CSV de siniestros."
                : "Ejercicio EBR {$ejercicio->anio} creado. Descarga las plantillas e importa los insumos.",
        ]);
    }

    public function show(EbrEjercicio $ejercicio)
    {
        $ejercicio->loadCount(['polizas', 'siniestros', 'alertas'])
            ->load(['importadoPor:id,nombre', 'calculadoPor:id,nombre']);
        $polizasDistintas = $ejercicio->polizas()->where('excluida', false)->distinct()->count('no_poliza');

        $parametrosEbr = app(ParametrosEbr::class);
        $parametrosEjercicio = $ejercicio->parametros ?: $parametrosEbr->resolver($ejercicio);
        $config = ParametrosEbr::fusionarConfig(config('ebr'), $parametrosEjercicio);
        $fuenteDatos = $ejercicio->fuente_datos ?? 'insumos';
        $datosLocales = $fuenteDatos === 'local'
            ? app(DatosLocalesEbr::class)->resumen($ejercicio)
            : null;
        $metodologia = [
            'version' => $config['version_metodologia'],
            'escala' => $config['escala'],
            'institucion' => $config['institucion'],
            'productos' => $config['productos'],
            'clientes' => $config['clientes'],
            'geografia' => $config['geografia'],
            'canales' => $config['canales'],
            'transacciones' => $config['transacciones'],
        ];

        $importaciones = $ejercicio->importaciones()->latest()->limit(12)->get()->map(fn ($i) => [
            'id' => $i->id,
            'tipo' => $i->tipo,
            'origen' => $i->origen ?? 'insumos',
            'nombre_archivo' => $i->nombre_archivo,
            'estado' => $i->estado,
            'total_filas' => $i->total_filas,
            'filas_validas' => $i->filas_validas,
            'filas_error' => $i->filas_error,
            'resumen' => $i->resumen,
            'created_at' => $i->created_at?->format('Y-m-d H:i'),
        ]);

        return Inertia::render('Ebr/Show', [
            'ejercicio' => [
                'id' => $ejercicio->id,
                'anio' => $ejercicio->anio,
                'nombre' => $ejercicio->nombre,
                'fecha_inicio' => $ejercicio->fecha_inicio?->format('Y-m-d'),
                'fecha_fin' => $ejercicio->fecha_fin?->format('Y-m-d'),
                'estado' => $ejercicio->estado,
                'fuente_datos' => $fuenteDatos,
                'version_metodologia' => $ejercicio->version_metodologia,
                'mitigantes' => $ejercicio->mitigantes ?? $parametrosEjercicio['mitigantes'] ?? config('ebr.mitigantes'),
                'parametros' => $parametrosEjercicio,
                'parametros_version' => $ejercicio->parametrosVersion ? [
                    'id' => $ejercicio->parametrosVersion->id,
                    'version' => $ejercicio->parametrosVersion->version,
                    'nombre' => $ejercicio->parametrosVersion->nombre,
                ] : null,
                'hash_calculo' => $ejercicio->hash_calculo,
                'requiere_recalculo' => (bool) $ejercicio->requiere_recalculo,
                'resultados' => $ejercicio->resultados,
                'totales' => $ejercicio->totales,
                'comparativo' => $ejercicio->comparativo,
                'advertencias' => $ejercicio->advertencias ?? [],
                'observaciones' => $ejercicio->observaciones,
                'created_at' => $ejercicio->created_at?->format('Y-m-d H:i'),
                'calculado_at' => $ejercicio->calculado_at?->format('Y-m-d H:i'),
                'cerrado_at' => $ejercicio->cerrado_at?->format('Y-m-d H:i'),
                'importado_por_nombre' => $ejercicio->importadoPor?->nombre,
                'calculado_por_nombre' => $ejercicio->calculadoPor?->nombre,
                'polizas_count' => $polizasDistintas,
                'operaciones_count' => $ejercicio->polizas()->where('excluida', false)->count(),
                'siniestros_count' => $ejercicio->siniestros_count,
                'alertas_count' => $ejercicio->alertas_count,
            ],
            'metodologia' => $metodologia,
            'importaciones' => $importaciones,
            'plantillas' => [
                'clientes' => config('ebr.csv.clientes'),
                'siniestros' => config('ebr.csv.siniestros'),
                'alertas' => config('ebr.csv.alertas'),
            ],
            'mitigantesDefault' => $parametrosEjercicio['mitigantes'] ?? config('ebr.mitigantes'),
            'nivelesEfectividad' => $parametrosEjercicio['niveles_efectividad'] ?? config('ebr.niveles_efectividad'),
            'parametrosDefault' => $parametrosEbr->desdeConfig(),
            'trazas' => $ejercicio->trazas()
                ->select('id', 'categoria', 'hash_calculo', 'created_at')
                ->orderByDesc('id')
                ->get()
                ->unique('categoria')
                ->map(fn (EbrTraza $traza) => [
                    'categoria' => $traza->categoria,
                    'hash_calculo' => $traza->hash_calculo,
                    'created_at' => $traza->created_at?->format('Y-m-d H:i:s'),
                ])
                ->values(),
            'puedeEditar' => $this->puedeEditar(),
            'datosLocales' => $datosLocales,
            'resumenLocal' => session('resumen_local'),
            'importacionReciente' => session('importacion_reciente'),
            'erroresImportacion' => session('errores_importacion', []),
            'toast' => session('toast'),
        ]);
    }

    public function actualizarObservaciones(Request $request, EbrEjercicio $ejercicio)
    {
        $this->autorizarEdicion();
        if ($ejercicio->estado === 'cerrado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'El ejercicio está cerrado. Reábrelo para modificar observaciones.']);
        }

        $data = $request->validate([
            'observaciones' => ['nullable', 'string', 'max:5000'],
        ]);

        $ejercicio->update(['observaciones' => $data['observaciones'] ?? null]);

        return back()->with('toast', ['type' => 'success', 'message' => 'Observaciones actualizadas.']);
    }

    public function actualizarMitigantes(Request $request, EbrEjercicio $ejercicio)
    {
        $this->autorizarEdicion();
        if ($ejercicio->estado === 'cerrado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'El ejercicio está cerrado. Reábrelo para modificar mitigantes.']);
        }

        $catalogo = collect(config('ebr.mitigantes'))->keyBy('id');

        $data = $request->validate([
            'mitigantes' => ['required', 'array', 'size:'.$catalogo->count()],
            'mitigantes.*.id' => ['required', 'integer'],
            'mitigantes.*.scope' => ['nullable', 'string'],
            'mitigantes.*.max' => ['required', 'numeric', 'between:0,1'],
            'mitigantes.*.nombre' => ['nullable', 'string'],
            'mitigantes.*.nivel' => ['required', 'in:Informal,Estandarizado,Monitoreado,Optimizado'],
        ]);

        $recibidos = collect($data['mitigantes'])->map(function (array $m) {
            $m['id'] = (int) $m['id'];

            return $m;
        });

        $idsRecibidos = $recibidos->pluck('id');

        if ($idsRecibidos->duplicates()->isNotEmpty()) {
            return back()->withErrors(['mitigantes' => 'No se permiten mitigantes duplicados.'])->withInput();
        }

        if ($idsRecibidos->diff($catalogo->keys())->isNotEmpty()
            || $catalogo->keys()->diff($idsRecibidos)->isNotEmpty()) {
            return back()->withErrors(['mitigantes' => 'La lista de mitigantes no corresponde al catálogo de la metodología.'])->withInput();
        }

        foreach ($recibidos as $recibido) {
            $base = $catalogo->get($recibido['id']);

            if (isset($recibido['scope']) && $recibido['scope'] !== $base['scope']) {
                return back()->withErrors(['mitigantes' => 'El alcance de los mitigantes está definido por la metodología y no puede modificarse.'])->withInput();
            }

            if (isset($recibido['nombre']) && $recibido['nombre'] !== $base['nombre']) {
                return back()->withErrors(['mitigantes' => 'El nombre de los mitigantes está definido por la metodología y no puede modificarse.'])->withInput();
            }
        }

        $parametros = $ejercicio->parametros ?: app(ParametrosEbr::class)->resolver($ejercicio);
        $actualizados = $this->mitigantesConEfecto($recibidos->all(), $parametros['niveles_efectividad'] ?? null);
        $parametros['mitigantes'] = $actualizados;

        $ejercicio->update([
            'parametros' => $parametros,
            'mitigantes' => $actualizados,
            'requiere_recalculo' => $ejercicio->resultados !== null,
        ]);

        return back()->with('toast', [
            'type' => 'success',
            'message' => 'Mitigantes actualizados. Recalcula el ejercicio para aplicar los cambios.',
        ]);
    }

    public function actualizarParametros(Request $request, EbrEjercicio $ejercicio)
    {
        $this->autorizarEdicion();
        if ($ejercicio->estado === 'cerrado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'El ejercicio está cerrado. Reábrelo para modificar los parámetros.']);
        }

        $data = $request->validate([
            'parametros' => ['required', 'array'],
        ]);

        $parametrosEbr = app(ParametrosEbr::class);
        $errores = $parametrosEbr->validar($data['parametros']);

        if ($errores !== []) {
            return back()->withErrors(['parametros' => $errores])->withInput();
        }

        $advertencias = $parametrosEbr->advertencias($data['parametros']);
        $mitigantes = $this->mitigantesConEfecto(
            $data['parametros']['mitigantes'] ?? [],
            $data['parametros']['niveles_efectividad'] ?? null
        );

        $ejercicio->update([
            'parametros' => $data['parametros'],
            'mitigantes' => $mitigantes,
            'requiere_recalculo' => $ejercicio->resultados !== null,
        ]);

        return back()->with('toast', [
            'type' => $advertencias === [] ? 'success' : 'warning',
            'message' => $advertencias === []
                ? 'Parámetros actualizados. Recalcula el ejercicio para aplicar los cambios.'
                : 'Parámetros guardados con advertencias: '.implode(' ', $advertencias),
        ]);
    }

    public function cambiarFuente(Request $request, EbrEjercicio $ejercicio)
    {
        $this->autorizarEdicion();

        if ($ejercicio->estado === 'cerrado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'El ejercicio está cerrado. Reábrelo para cambiar la fuente de datos.']);
        }

        $data = $request->validate([
            'fuente_datos' => ['required', 'in:insumos,local'],
        ]);

        if ($data['fuente_datos'] === ($ejercicio->fuente_datos ?? 'insumos')) {
            return back();
        }

        $ejercicio->update([
            'fuente_datos' => $data['fuente_datos'],
            'requiere_recalculo' => $ejercicio->resultados !== null,
        ]);

        return back()->with('toast', [
            'type' => 'success',
            'message' => $data['fuente_datos'] === 'local'
                ? 'Fuente de datos cambiada a base local. Carga clientes y alertas desde la base e importa el CSV de siniestros.'
                : 'Fuente de datos cambiada a insumos CSV. Importa los tres archivos para reemplazar los datos actuales.',
        ]);
    }

    public function calcular(EbrEjercicio $ejercicio, CalculadoraEbr $calculadora)
    {
        $this->autorizarEdicion();

        if ($ejercicio->estado === 'cerrado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'El ejercicio está cerrado. Reábrelo para recalcular.']);
        }

        $fuenteDatos = $ejercicio->fuente_datos ?? 'insumos';
        $clientesImportados = $ejercicio->importaciones()
            ->where('tipo', 'clientes')
            ->where('origen', $fuenteDatos)
            ->where('estado', 'importado')
            ->exists();

        if (! $clientesImportados) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => $fuenteDatos === 'local'
                    ? 'Carga los clientes y alertas desde la base local antes de calcular el EBR.'
                    : 'Importa y confirma la base de clientes/pólizas antes de calcular el EBR.',
            ]);
        }

        if ($ejercicio->polizas()->where('excluida', false)->count() === 0) {
            return back()->with('toast', ['type' => 'error', 'message' => 'No hay pólizas con FechaEmision dentro del periodo del ejercicio.']);
        }

        $anterior = EbrEjercicio::query()
            ->where('anio', '<', $ejercicio->anio)
            ->whereIn('estado', ['calculado', 'cerrado'])
            ->orderByDesc('anio')
            ->first();

        $parametrosEbr = app(ParametrosEbr::class);
        $parametros = $ejercicio->parametros ?: $parametrosEbr->resolver($ejercicio);
        $versionId = $ejercicio->parametros_version_id ?: $parametrosEbr->activo()->id;

        $resultado = $calculadora->calcular($ejercicio, $anterior ? [
            'anio' => $anterior->anio,
            'resultados' => $anterior->resultados,
        ] : null, $parametros);

        $hash = $parametrosEbr->huella($parametros, [
            'resumen_datos' => $resultado['resultados']['resumen_datos'] ?? [],
            'insumos' => [
                'polizas' => $ejercicio->polizas()->where('excluida', false)->count(),
                'siniestros' => $ejercicio->siniestros()->count(),
                'alertas' => $ejercicio->alertas()->count(),
                'datos_hash' => hash('sha256', implode('|', [
                    $ejercicio->polizas()->orderBy('id')->get()->toJson(),
                    $ejercicio->siniestros()->orderBy('id')->get()->toJson(),
                    $ejercicio->alertas()->orderBy('id')->get()->toJson(),
                ])),
            ],
        ]);

        $archivos = app(ExportadorTraza::class)->guardar(
            $ejercicio,
            $resultado['detalles'] ?? [],
            $hash
        );

        $categorias = $resultado['traza']['categorias'] ?? [];
        $metaTraza = $resultado['traza']['meta'] ?? [];

        DB::transaction(function () use ($ejercicio, $resultado, $parametros, $versionId, $hash, $categorias, $metaTraza, $archivos) {
            $ejercicio->update([
                'parametros_version_id' => $versionId,
                'parametros' => $parametros,
                'hash_calculo' => $hash,
                'requiere_recalculo' => false,
                'resultados' => $resultado['resultados'],
                'totales' => $resultado['totales'],
                'comparativo' => $resultado['resultados']['comparativo'] ?? null,
                'advertencias' => $resultado['advertencias'],
                'estado' => 'calculado',
                'calculado_por' => auth()->id(),
                'calculado_at' => now(),
            ]);

            foreach ($categorias as $categoria) {
                $clave = $categoria['clave'] ?? null;
                if (! $clave) {
                    continue;
                }

                EbrTraza::updateOrCreate(
                    [
                        'ejercicio_id' => $ejercicio->id,
                        'categoria' => $clave,
                        'hash_calculo' => $hash,
                    ],
                    [
                        'parametros_version_id' => $versionId,
                        'contenido' => array_merge($categoria, ['meta' => $metaTraza]),
                        'archivos' => isset($archivos[$clave]) ? ['detalle' => $archivos[$clave]] : null,
                        'creado_por' => auth()->id(),
                    ]
                );
            }
        });

        return redirect()->route('ebr.show', $ejercicio)->with('toast', [
            'type' => 'success',
            'message' => "EBR {$ejercicio->anio} calculado. Riesgo residual final: ".number_format($resultado['totales']['residual_final'], 2).' ('.$resultado['totales']['nivel'].').',
        ]);
    }

    public function cerrar(EbrEjercicio $ejercicio)
    {
        $this->autorizarEdicion();

        if ($ejercicio->estado !== 'calculado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'Solo se puede cerrar un ejercicio calculado.']);
        }

        $ejercicio->update(['estado' => 'cerrado', 'cerrado_at' => now()]);

        return back()->with('toast', ['type' => 'success', 'message' => 'Ejercicio EBR cerrado.']);
    }

    public function reabrir(EbrEjercicio $ejercicio)
    {
        $this->autorizarEdicion();

        if ($ejercicio->estado !== 'cerrado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'Solo se puede reabrir un ejercicio cerrado.']);
        }

        $ejercicio->update(['estado' => 'calculado', 'cerrado_at' => null]);

        return back()->with('toast', ['type' => 'warning', 'message' => 'Ejercicio reabierto en estado calculado. Puedes corregir insumos o mitigantes y recalcular.']);
    }

    public function destroy(EbrEjercicio $ejercicio)
    {
        $this->autorizarEdicion();

        if ($ejercicio->estado === 'cerrado') {
            return back()->with('toast', ['type' => 'error', 'message' => 'No se puede eliminar un ejercicio cerrado.']);
        }

        $ejercicio->delete();

        return redirect()->route('ebr.index')->with('toast', ['type' => 'success', 'message' => 'Ejercicio EBR eliminado.']);
    }

    private function mitigantesConEfecto(array $mitigantes, ?array $niveles = null): array
    {
        $niveles = $niveles ?? config('ebr.niveles_efectividad');
        $catalogo = collect(config('ebr.mitigantes'))->keyBy('id');

        return collect($mitigantes)->map(function (array $mitigante) use ($niveles, $catalogo) {
            $id = (int) ($mitigante['id'] ?? 0);
            $base = $catalogo->get($id) ?? $mitigante;
            $nivel = $mitigante['nivel'] ?? $base['nivel'] ?? 'Optimizado';
            $efectividad = (float) ($niveles[$nivel] ?? 1);
            $max = (float) ($mitigante['max'] ?? $base['max'] ?? 0);

            return [
                'id' => $id,
                'nombre' => $base['nombre'] ?? $mitigante['nombre'] ?? '',
                'scope' => $base['scope'] ?? $mitigante['scope'] ?? '',
                'max' => $max,
                'nivel' => $nivel,
                'efectividad' => $efectividad,
                'efecto' => round($max * $efectividad, 6),
            ];
        })->values()->all();
    }

    private function puedeEditar(): bool
    {
        $user = auth()->user();

        return $user && $user->hasAnyRole(['Administrador', 'Oficial de cumplimiento']);
    }

    private function autorizarEdicion(): void
    {
        abort_unless($this->puedeEditar(), 403, 'No tienes permiso para modificar el EBR.');
    }
}
