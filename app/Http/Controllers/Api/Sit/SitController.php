<?php

namespace App\Http\Controllers\Api\Sit;

use App\Exceptions\Sit\SitBatchException;
use App\Http\Controllers\Controller;
use App\Services\Sit\Contratos\ProcesadorEntidad;
use App\Services\Sit\ProcesadorLote;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Throwable;

abstract class SitController extends Controller
{
    protected function procesar(string $entidad, Request $request, ProcesadorEntidad $handler): JsonResponse
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $payload = $request->all();

        $validator = Validator::make($payload, [
            'batch_id' => 'required|string|max:64',
            'modo' => 'nullable|in:upsert,insert_only',
            'generar_alertas' => 'nullable|boolean',
            'evaluar_riesgo' => 'nullable|boolean',
            'emitir_reporte' => 'nullable|boolean',
            'aplicar_reglas_cancelacion' => 'nullable|boolean',
            'registros' => 'required|array|min:1|max:'.(int) config('sit_sync.max_registros', 1000),
        ], [
            'batch_id.required' => 'El campo batch_id es obligatorio.',
            'batch_id.max' => 'El batch_id no debe exceder 64 caracteres.',
            'registros.required' => 'El campo registros es obligatorio.',
            'registros.array' => 'El campo registros debe ser un arreglo.',
            'registros.min' => 'El campo registros debe contener al menos un elemento.',
            'registros.max' => 'El lote excede el máximo permitido de '.(int) config('sit_sync.max_registros', 1000).' registros.',
            'modo.in' => 'El modo debe ser upsert o insert_only.',
        ]);

        if ($validator->fails()) {
            $errores = [];

            foreach ($validator->errors()->messages() as $field => $messages) {
                $mensaje = $messages[0] ?? 'Valor inválido.';
                $errores[] = [
                    'record_id' => null,
                    'field' => $field,
                    'message' => $mensaje,
                    'code' => str_contains(mb_strtolower($mensaje), 'obligatorio') ? 'CAMPO_REQUERIDO' : 'FORMATO_INVALIDO',
                ];
            }

            return $this->respuestaError(
                'La solicitud no cumple con el formato esperado.',
                'SOLICITUD_INVALIDA',
                422,
                $errores,
                ['batch_id' => $payload['batch_id'] ?? null]
            );
        }

        try {
            $resultado = app(ProcesadorLote::class)->procesar($entidad, $payload, $request, $handler);

            return $this->respuestaResultado($resultado);
        } catch (SitBatchException $e) {
            return $this->respuestaError($e->getMessage(), $e->codigo, $e->httpStatus, [], $e->meta);
        } catch (Throwable $e) {
            $errorId = (string) Str::uuid();

            Log::error('[SIT sync] Error inesperado al procesar lote', [
                'error_id' => $errorId,
                'entidad' => $entidad,
                'batch_id' => $payload['batch_id'] ?? null,
                'exception' => $e,
            ]);

            return $this->respuestaError(
                'Ocurrió un error interno al procesar la solicitud.',
                'ERROR_INTERNO',
                500,
                [],
                ['error_id' => $errorId]
            );
        }
    }

    protected function respuestaResultado(array $resultado): JsonResponse
    {
        $httpStatus = (int) ($resultado['http_status'] ?? 200);
        unset($resultado['http_status']);

        return response()->json($resultado, $httpStatus);
    }

    protected function respuestaError(string $message, string $code, int $httpStatus, array $errors = [], array $meta = []): JsonResponse
    {
        return response()->json([
            'success' => false,
            'message' => $message,
            'data' => [
                'received' => 0,
                'processed' => 0,
                'inserted' => 0,
                'updated' => 0,
                'omitted' => 0,
                'failed' => 0,
            ],
            'errors' => $errors ?: [[
                'record_id' => null,
                'field' => null,
                'message' => $message,
                'code' => $code,
            ]],
            'warnings' => [],
            'meta' => array_merge([
                'batch_id' => null,
                'lote_id' => null,
                'status' => 'fallido',
                'processing_time' => 0,
                'replay' => false,
                'errors_truncated' => false,
            ], $meta),
        ], $httpStatus);
    }
}
