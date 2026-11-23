<?php

namespace App\Http\Controllers\Ebr;

use App\Http\Controllers\Controller;
use App\Models\Ebr\EbrParametro;
use App\Services\Ebr\ParametrosEbr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;

class EbrParametrosController extends Controller
{
    public function index()
    {
        $parametrosEbr = app(ParametrosEbr::class);
        $activo = $parametrosEbr->activo();

        $versiones = EbrParametro::query()
            ->with('creadoPor:id,nombre')
            ->withCount('ejercicios')
            ->orderByDesc('activo')
            ->orderByDesc('vigente_desde')
            ->orderByDesc('id')
            ->get()
            ->map(fn (EbrParametro $parametro) => [
                'id' => $parametro->id,
                'version' => $parametro->version,
                'nombre' => $parametro->nombre,
                'activo' => $parametro->activo,
                'vigente_desde' => $parametro->vigente_desde?->format('Y-m-d'),
                'notas' => $parametro->notas,
                'valores' => $parametro->valores,
                'ejercicios_count' => $parametro->ejercicios_count,
                'creado_por_nombre' => $parametro->creadoPor?->nombre,
                'created_at' => $parametro->created_at?->format('Y-m-d H:i'),
            ]);

        return Inertia::render('Ebr/Parametros', [
            'versiones' => $versiones,
            'activo' => [
                'id' => $activo->id,
                'version' => $activo->version,
                'nombre' => $activo->nombre,
                'valores' => $activo->valores,
            ],
            'parametrosDefault' => $parametrosEbr->desdeConfig(),
            'nivelesEfectividad' => $activo->valores['niveles_efectividad'] ?? config('ebr.niveles_efectividad'),
            'puedeEditar' => $this->puedeEditar(),
        ]);
    }

    public function store(Request $request)
    {
        $this->autorizarEdicion();

        $data = $request->validate([
            'version' => ['required', 'string', 'max:40', 'unique:ebr_parametros,version'],
            'nombre' => ['required', 'string', 'max:120'],
            'vigente_desde' => ['nullable', 'date'],
            'notas' => ['nullable', 'string', 'max:2000'],
            'activo' => ['boolean'],
            'valores' => ['required', 'array'],
        ]);

        $parametrosEbr = app(ParametrosEbr::class);
        $errores = $parametrosEbr->validar($data['valores']);

        if ($errores !== []) {
            return back()->withErrors(['valores' => $errores])->withInput();
        }

        $advertencias = $parametrosEbr->advertencias($data['valores']);

        DB::transaction(function () use ($data, $request) {
            if ((bool) ($data['activo'] ?? false)) {
                EbrParametro::query()->update(['activo' => false]);
            }

            EbrParametro::create([
                'version' => $data['version'],
                'nombre' => $data['nombre'],
                'activo' => (bool) ($data['activo'] ?? false),
                'vigente_desde' => $data['vigente_desde'] ?? now()->toDateString(),
                'notas' => $data['notas'] ?? null,
                'valores' => $data['valores'],
                'creado_por' => $request->user()?->id,
            ]);
        });

        return back()->with('toast', [
            'type' => $advertencias === [] ? 'success' : 'warning',
            'message' => $advertencias === []
                ? 'Versión de parámetros creada.'
                : 'Versión creada con advertencias: '.implode(' ', $advertencias),
        ]);
    }

    public function update(Request $request, EbrParametro $parametro)
    {
        $this->autorizarEdicion();

        if ($parametro->ejercicios()->exists()) {
            return back()->with('toast', [
                'type' => 'error',
                'message' => 'Esta versión ya está en uso por un ejercicio. Crea una versión nueva para conservar la trazabilidad.',
            ]);
        }

        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:120'],
            'vigente_desde' => ['nullable', 'date'],
            'notas' => ['nullable', 'string', 'max:2000'],
            'valores' => ['required', 'array'],
        ]);

        $errores = app(ParametrosEbr::class)->validar($data['valores']);

        if ($errores !== []) {
            return back()->withErrors(['valores' => $errores])->withInput();
        }

        $parametro->update([
            'nombre' => $data['nombre'],
            'vigente_desde' => $data['vigente_desde'] ?? $parametro->vigente_desde,
            'notas' => $data['notas'] ?? null,
            'valores' => $data['valores'],
        ]);

        return back()->with('toast', ['type' => 'success', 'message' => 'Versión de parámetros actualizada.']);
    }

    public function activar(EbrParametro $parametro)
    {
        $this->autorizarEdicion();

        DB::transaction(function () use ($parametro) {
            EbrParametro::query()->update(['activo' => false]);
            $parametro->update(['activo' => true]);
        });

        return back()->with('toast', ['type' => 'success', 'message' => "Versión {$parametro->version} activada. Los nuevos ejercicios la usarán."]);
    }

    private function puedeEditar(): bool
    {
        $user = auth()->user();

        return $user && $user->hasAnyRole(['Administrador', 'Oficial de cumplimiento']);
    }

    private function autorizarEdicion(): void
    {
        abort_unless($this->puedeEditar(), 403, 'No tienes permiso para modificar los parámetros del EBR.');
    }
}
