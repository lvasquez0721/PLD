<?php

namespace App\Http\Controllers\Api\Sit;

use App\Models\Sit\SitLote;
use App\Models\Sit\SitLoteRegistro;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class SitLotesController extends SitController
{
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'entidad' => 'nullable|in:clientes,operaciones,pagos,alertas',
            'estado' => 'nullable|in:recibido,procesando,interrumpido,completado,parcial,fallido',
            'desde' => 'nullable|date',
            'hasta' => 'nullable|date',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $sub = SitLote::query()
            ->select('batch_id', DB::raw('MAX(intento) as max_intento'))
            ->groupBy('batch_id');

        $query = SitLote::query()
            ->joinSub($sub, 'ultimos', function ($join) {
                $join->on('sit_lotes.batch_id', '=', 'ultimos.batch_id')
                    ->on('sit_lotes.intento', '=', 'ultimos.max_intento');
            })
            ->select('sit_lotes.*');

        if ($request->filled('entidad')) {
            $query->where('sit_lotes.entidad', $request->input('entidad'));
        }
        if ($request->filled('estado')) {
            $query->where('sit_lotes.estado', $request->input('estado'));
        }
        if ($request->filled('desde')) {
            $query->whereDate('sit_lotes.created_at', '>=', $request->input('desde'));
        }
        if ($request->filled('hasta')) {
            $query->whereDate('sit_lotes.created_at', '<=', $request->input('hasta'));
        }

        $perPage = (int) $request->input('per_page', 50);
        $lotes = $query->orderByDesc('sit_lotes.created_at')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($lotes->items())->map(fn (SitLote $lote) => $this->resumenLote($lote))->values()->all(),
            'meta' => [
                'page' => $lotes->currentPage(),
                'per_page' => $lotes->perPage(),
                'total' => $lotes->total(),
            ],
        ]);
    }

    public function show(string $batchId): JsonResponse
    {
        $lotes = SitLote::query()
            ->where('batch_id', $batchId)
            ->orderByDesc('intento')
            ->get();

        if ($lotes->isEmpty()) {
            return $this->respuestaError('Lote no encontrado.', 'LOTE_NO_ENCONTRADO', 404);
        }

        $primero = $lotes->first();

        return response()->json([
            'success' => true,
            'data' => [
                'batch_id' => $primero->batch_id,
                'entidad' => $primero->entidad,
                'intentos' => $lotes->map(fn (SitLote $lote) => $this->detalleLote($lote))->values()->all(),
            ],
            'meta' => [
                'total_intentos' => $lotes->count(),
            ],
        ]);
    }

    public function registros(Request $request, string $batchId): JsonResponse
    {
        $request->validate([
            'accion' => 'nullable|in:insertado,actualizado,omitido,error',
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $lote = $this->ultimoLote($batchId);

        if (! $lote) {
            return $this->respuestaError('Lote no encontrado.', 'LOTE_NO_ENCONTRADO', 404);
        }

        $query = SitLoteRegistro::query()->where('lote_id', $lote->id);

        if ($request->filled('accion')) {
            $query->where('accion', $request->input('accion'));
        }

        $perPage = (int) $request->input('per_page', 50);
        $registros = $query->orderBy('indice')->paginate($perPage);

        return response()->json([
            'success' => true,
            'data' => collect($registros->items())->map(fn (SitLoteRegistro $registro) => [
                'indice' => $registro->indice,
                'id_externo' => $registro->id_externo,
                'id_local' => $registro->id_local,
                'accion' => $registro->accion,
                'payload_hash' => $registro->payload_hash,
                'errores' => $registro->errores ?? [],
                'warnings' => $registro->warnings ?? [],
            ])->values()->all(),
            'meta' => [
                'batch_id' => $batchId,
                'lote_id' => $lote->id,
                'intento' => $lote->intento,
                'page' => $registros->currentPage(),
                'per_page' => $registros->perPage(),
                'total' => $registros->total(),
            ],
        ]);
    }

    public function errores(Request $request, string $batchId): JsonResponse
    {
        $request->validate([
            'page' => 'nullable|integer|min:1',
            'per_page' => 'nullable|integer|min:1|max:100',
        ]);

        $lote = $this->ultimoLote($batchId);

        if (! $lote) {
            return $this->respuestaError('Lote no encontrado.', 'LOTE_NO_ENCONTRADO', 404);
        }

        $perPage = (int) $request->input('per_page', 100);
        $registros = SitLoteRegistro::query()
            ->where('lote_id', $lote->id)
            ->where('accion', 'error')
            ->orderBy('indice')
            ->paginate($perPage);

        $errores = [];

        foreach ($registros->items() as $registro) {
            $recordId = $registro->id_externo ?? '#'.$registro->indice;

            foreach (($registro->errores ?? []) as $error) {
                $errores[] = [
                    'indice' => $registro->indice,
                    'record_id' => $recordId,
                    'field' => $error['field'] ?? null,
                    'message' => $error['message'] ?? 'Error de procesamiento.',
                    'code' => $error['code'] ?? 'ERROR_REGISTRO',
                ];
            }
        }

        return response()->json([
            'success' => true,
            'data' => $errores,
            'meta' => [
                'batch_id' => $batchId,
                'lote_id' => $lote->id,
                'intento' => $lote->intento,
                'page' => $registros->currentPage(),
                'per_page' => $registros->perPage(),
                'total' => $registros->total(),
                'total_errores' => (int) $lote->fallidos,
            ],
        ]);
    }

    private function ultimoLote(string $batchId): ?SitLote
    {
        return SitLote::query()
            ->where('batch_id', $batchId)
            ->orderByDesc('intento')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    private function resumenLote(SitLote $lote): array
    {
        return [
            'batch_id' => $lote->batch_id,
            'entidad' => $lote->entidad,
            'intento' => $lote->intento,
            'estado' => $lote->estado,
            'modo' => $lote->modo,
            'recibidos' => $lote->recibidos,
            'procesados' => $lote->procesados,
            'insertados' => $lote->insertados,
            'actualizados' => $lote->actualizados,
            'omitidos' => $lote->omitidos,
            'fallidos' => $lote->fallidos,
            'iniciado_at' => $lote->iniciado_at?->format('Y-m-d H:i:s'),
            'finalizado_at' => $lote->finalizado_at?->format('Y-m-d H:i:s'),
            'tiempo_ms' => $lote->tiempo_ms,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function detalleLote(SitLote $lote): array
    {
        return $this->resumenLote($lote) + [
            'payload_hash' => $lote->payload_hash,
            'archivo_payload' => $lote->archivo_payload,
            'errores_resumen' => $lote->errores_resumen ?? [],
            'resumen' => $lote->resumen ?? [],
        ];
    }
}
