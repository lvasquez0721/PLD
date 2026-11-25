<?php

namespace App\Services\Sit;

use App\Exceptions\Sit\SitBatchException;
use App\Models\Sit\SitLote;
use App\Models\Sit\SitLoteRegistro;
use App\Services\Sit\Contratos\ProcesadorEntidad;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

class ProcesadorLote
{
    public function __construct(private readonly ReferenciaExternaService $referencias) {}

    /**
     * Procesa un lote completo y devuelve la estructura de respuesta estándar.
     */
    public function procesar(string $entidad, array $payload, Request $request, ProcesadorEntidad $handler): array
    {
        $registros = $this->validarSobre($entidad, $payload);
        $batchId = trim((string) $payload['batch_id']);
        $modo = (string) ($payload['modo'] ?? $this->modoPorDefecto($entidad));
        $this->validarModo($entidad, $modo);

        $hash = $this->referencias->hashPayload($payload);
        $inicio = microtime(true);

        [$lote, $replay] = $this->obtenerOCrearLote($entidad, $batchId, $modo, $hash, $request);

        if ($replay) {
            return $this->respuestaReplay($lote);
        }

        $lote->update([
            'archivo_payload' => $this->guardarPayload($entidad, $batchId, (int) $lote->intento, $payload),
        ]);

        $contexto = [
            'entidad' => $entidad,
            'modo' => $modo,
            'lote' => $lote,
            'generar_alertas' => (bool) ($payload['generar_alertas'] ?? config('sit_sync.generar_alertas_default', false)),
            'evaluar_riesgo' => (bool) ($payload['evaluar_riesgo'] ?? config('sit_sync.evaluar_riesgo_default', false)),
            'emitir_reporte' => (bool) ($payload['emitir_reporte'] ?? config('sit_sync.emitir_reporte_default', false)),
            'aplicar_reglas_cancelacion' => (bool) ($payload['aplicar_reglas_cancelacion'] ?? config('sit_sync.aplicar_reglas_cancelacion_default', false)),
        ];

        $contadores = [
            'recibidos' => count($registros),
            'procesados' => 0,
            'insertados' => 0,
            'actualizados' => 0,
            'omitidos' => 0,
            'fallidos' => 0,
        ];

        $errores = [];
        $warnings = [];
        $resultados = [];
        $chunkSize = max(1, (int) config('sit_sync.chunk_size', 200));
        $base = 0;

        try {
            $handler->prepararLote($registros, $contexto);

            foreach (array_chunk($registros, $chunkSize) as $chunk) {
                DB::beginTransaction();

                try {
                    $registrosLote = [];

                    foreach ($chunk as $i => $registro) {
                        $indice = $base + $i + 1;

                        DB::beginTransaction();

                        try {
                            $resultado = $handler->procesarRegistro($registro, $indice, $contexto);
                            $resultado = $this->normalizarResultado($resultado);

                            $registrosLote[] = $this->filaRegistro($lote, $indice, $registro, $resultado);
                            $this->acumular($contadores, $resultado, $registro, $indice, $errores, $warnings);

                            $resultados[] = ['indice' => $indice] + $resultado;

                            DB::commit();
                        } catch (SitBatchException $e) {
                            DB::rollBack();

                            $resultado = [
                                'accion' => 'error',
                                'id_local' => null,
                                'errores' => [[
                                    'field' => null,
                                    'message' => $e->getMessage(),
                                    'code' => $e->codigo,
                                ]],
                                'warnings' => [],
                                'datos' => null,
                            ];

                            $registrosLote[] = $this->filaRegistro($lote, $indice, $registro, $resultado);
                            $this->acumular($contadores, $resultado, $registro, $indice, $errores, $warnings);
                            $resultados[] = ['indice' => $indice] + $resultado;
                        } catch (Throwable $e) {
                            DB::rollBack();

                            Log::error('[SIT sync] Error al procesar registro', [
                                'entidad' => $entidad,
                                'batch_id' => $batchId,
                                'indice' => $indice,
                                'id_externo' => $registro['id_externo'] ?? null,
                                'error' => $e->getMessage(),
                            ]);

                            $resultado = [
                                'accion' => 'error',
                                'id_local' => null,
                                'errores' => [[
                                    'field' => null,
                                    'message' => 'No fue posible procesar el registro.',
                                    'code' => 'ERROR_REGISTRO',
                                ]],
                                'warnings' => [],
                                'datos' => null,
                            ];

                            $registrosLote[] = $this->filaRegistro($lote, $indice, $registro, $resultado);
                            $this->acumular($contadores, $resultado, $registro, $indice, $errores, $warnings);
                            $resultados[] = ['indice' => $indice] + $resultado;
                        }
                    }

                    $handler->finalizarChunk($contexto);

                    if ($registrosLote !== []) {
                        SitLoteRegistro::insert($registrosLote);
                    }

                    DB::commit();
                } catch (Throwable $e) {
                    DB::rollBack();

                    Log::error('[SIT sync] Error al confirmar bloque del lote', [
                        'entidad' => $entidad,
                        'batch_id' => $batchId,
                        'error' => $e->getMessage(),
                    ]);

                    throw new SitBatchException(
                        'No fue posible confirmar el bloque de registros del lote.',
                        'ERROR_LOTE',
                        500
                    );
                }

                $base += count($chunk);
            }

            $finalizacion = $handler->finalizarLote($contexto, $resultados);

            foreach (($finalizacion['warnings'] ?? []) as $warning) {
                $warnings[] = ['record_id' => null, 'indice' => null] + $warning;
            }
            foreach (($finalizacion['errors'] ?? []) as $error) {
                $warnings[] = ['record_id' => null, 'indice' => null] + $error;
            }
        } catch (Throwable $e) {
            $lote->update([
                'estado' => 'fallido',
                'finalizado_at' => now(),
                'tiempo_ms' => round((microtime(true) - $inicio) * 1000, 2),
                'resumen' => [
                    'contadores' => $contadores,
                    'errores' => count($errores),
                    'warnings' => count($warnings),
                ],
                'errores_resumen' => $this->resumenErrores($errores),
            ]);

            throw $e;
        }

        $estado = $this->estadoFinal($contadores);
        $tiempoMs = round((microtime(true) - $inicio) * 1000, 2);

        $lote->update([
            'estado' => $estado,
            'recibidos' => $contadores['recibidos'],
            'procesados' => $contadores['procesados'],
            'insertados' => $contadores['insertados'],
            'actualizados' => $contadores['actualizados'],
            'omitidos' => $contadores['omitidos'],
            'fallidos' => $contadores['fallidos'],
            'finalizado_at' => now(),
            'tiempo_ms' => $tiempoMs,
            'resumen' => [
                'contadores' => $contadores,
                'errores' => count($errores),
                'warnings' => count($warnings),
            ],
            'errores_resumen' => $this->resumenErrores($errores),
        ]);

        return $this->respuestaFinal($lote, $contadores, $errores, $warnings, $tiempoMs);
    }

    private function guardarPayload(string $entidad, string $batchId, int $intento, array $payload): string
    {
        $segmento = preg_replace('/[^A-Za-z0-9._-]/', '_', $batchId) ?: 'lote';
        $ruta = 'sit-lotes/'.$entidad.'/'.$segmento.'/'.$intento.'.json';

        Storage::disk('local')->put(
            $ruta,
            json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)
        );

        return $ruta;
    }

    private function validarSobre(string $entidad, array $payload): array
    {
        $batchId = trim((string) ($payload['batch_id'] ?? ''));

        if ($batchId === '') {
            throw new SitBatchException('El campo batch_id es obligatorio.', 'BATCH_ID_REQUERIDO', 422);
        }

        if (mb_strlen($batchId) > 64) {
            throw new SitBatchException('El batch_id no debe exceder 64 caracteres.', 'FORMATO_INVALIDO', 422);
        }

        $registros = $payload['registros'] ?? null;

        if (! is_array($registros) || $registros === []) {
            throw new SitBatchException('El campo registros debe ser un arreglo con al menos un elemento.', 'REGISTROS_VACIOS', 422);
        }

        if (! array_is_list($registros)) {
            throw new SitBatchException('El campo registros debe ser un arreglo indexado.', 'FORMATO_INVALIDO', 422);
        }

        $maximo = (int) config('sit_sync.max_registros', 1000);

        if (count($registros) > $maximo) {
            throw new SitBatchException(
                "El lote excede el máximo permitido de {$maximo} registros.",
                'LIMITE_REGISTROS',
                422
            );
        }

        return $registros;
    }

    private function validarModo(string $entidad, string $modo): void
    {
        $permitidos = match ($entidad) {
            'clientes' => ['upsert', 'insert_only'],
            'alertas' => ['upsert', 'insert_only'],
            default => ['insert_only'],
        };

        if (! in_array($modo, $permitidos, true)) {
            throw new SitBatchException(
                "El modo '{$modo}' no es válido para {$entidad}.",
                'MODO_INVALIDO',
                422
            );
        }
    }

    private function modoPorDefecto(string $entidad): string
    {
        return match ($entidad) {
            'clientes', 'alertas' => 'upsert',
            default => 'insert_only',
        };
    }

    /**
     * @return array{0:SitLote,1:bool}
     */
    private function obtenerOCrearLote(string $entidad, string $batchId, string $modo, string $hash, Request $request): array
    {
        $intentos = 0;

        while (true) {
            try {
                return DB::transaction(function () use ($entidad, $batchId, $modo, $hash, $request) {
                    $ultimo = SitLote::query()
                        ->where('batch_id', $batchId)
                        ->orderByDesc('intento')
                        ->lockForUpdate()
                        ->first();

                    if ($ultimo) {
                        $mismoHash = hash_equals((string) $ultimo->payload_hash, $hash);

                        if (in_array($ultimo->estado, ['completado', 'parcial'], true) && $mismoHash) {
                            return [$ultimo, true];
                        }

                        if (in_array($ultimo->estado, ['completado', 'parcial'], true) && ! $mismoHash) {
                            throw new SitBatchException(
                                'El batch_id ya fue utilizado con un payload distinto.',
                                'BATCH_ID_CONFLICTO',
                                409
                            );
                        }

                        if ($ultimo->estado === 'procesando') {
                            $limite = now()->subMinutes((int) config('sit_sync.lote_stale_minutes', 30));

                            if ($ultimo->iniciado_at && $ultimo->iniciado_at->gt($limite)) {
                                throw new SitBatchException(
                                    'El lote se encuentra en proceso. Intenta nuevamente más tarde.',
                                    'LOTE_EN_PROCESO',
                                    409
                                );
                            }

                            $ultimo->update([
                                'estado' => 'interrumpido',
                                'finalizado_at' => now(),
                            ]);
                        }
                    }

                    $intento = ((int) ($ultimo?->intento ?? 0)) + 1;

                    $lote = SitLote::create([
                        'batch_id' => $batchId,
                        'intento' => $intento,
                        'entidad' => $entidad,
                        'estado' => 'procesando',
                        'modo' => $modo,
                        'payload_hash' => $hash,
                        'recibidos' => 0,
                        'usuario_id' => $request->user()?->id,
                        'ip' => $request->ip(),
                        'user_agent' => mb_substr((string) $request->header('User-Agent'), 0, 4000),
                        'iniciado_at' => now(),
                    ]);

                    return [$lote, false];
                });
            } catch (SitBatchException $e) {
                throw $e;
            } catch (QueryException $e) {
                $intentos++;

                if ($intentos >= 3 || ! str_contains($e->getMessage(), 'Duplicate entry')) {
                    throw $e;
                }

                usleep(200000);
            }
        }
    }

    private function normalizarResultado(array $resultado): array
    {
        return [
            'accion' => in_array($resultado['accion'] ?? null, ['insertado', 'actualizado', 'omitido', 'error'], true)
                ? $resultado['accion']
                : 'error',
            'id_local' => isset($resultado['id_local']) ? (int) $resultado['id_local'] : null,
            'errores' => is_array($resultado['errores'] ?? null) ? $resultado['errores'] : [],
            'warnings' => is_array($resultado['warnings'] ?? null) ? $resultado['warnings'] : [],
            'datos' => is_array($resultado['datos'] ?? null) ? $resultado['datos'] : null,
        ];
    }

    private function filaRegistro(SitLote $lote, int $indice, array $registro, array $resultado): array
    {
        $ahora = now();

        return [
            'lote_id' => $lote->id,
            'indice' => $indice,
            'id_externo' => isset($registro['id_externo']) ? mb_substr((string) $registro['id_externo'], 0, 255) : null,
            'id_local' => $resultado['id_local'],
            'accion' => $resultado['accion'],
            'payload_hash' => $this->referencias->hashRegistro($registro),
            'errores' => $resultado['errores'] ? json_encode($resultado['errores'], JSON_UNESCAPED_UNICODE) : null,
            'warnings' => $resultado['warnings'] ? json_encode($resultado['warnings'], JSON_UNESCAPED_UNICODE) : null,
            'datos' => in_array($resultado['accion'], ['error', 'omitido'], true) ? json_encode($registro, JSON_UNESCAPED_UNICODE) : null,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ];
    }

    private function acumular(
        array &$contadores,
        array $resultado,
        array $registro,
        int $indice,
        array &$errores,
        array &$warnings
    ): void {
        $recordId = $registro['id_externo'] ?? '#'.$indice;

        if ($resultado['accion'] === 'error') {
            $contadores['fallidos']++;

            foreach ($resultado['errores'] as $error) {
                $errores[] = ['record_id' => $recordId, 'indice' => $indice] + $error;
            }

            return;
        }

        $contadores['procesados']++;

        match ($resultado['accion']) {
            'insertado' => $contadores['insertados']++,
            'actualizado' => $contadores['actualizados']++,
            'omitido' => $contadores['omitidos']++,
        };

        foreach ($resultado['warnings'] as $warning) {
            $warnings[] = ['record_id' => $recordId, 'indice' => $indice] + $warning;
        }
    }

    private function estadoFinal(array $contadores): string
    {
        if ($contadores['fallidos'] === 0) {
            return 'completado';
        }

        return $contadores['procesados'] > 0 ? 'parcial' : 'fallido';
    }

    private function resumenErrores(array $errores): array
    {
        $agrupado = [];

        foreach ($errores as $error) {
            $key = ($error['code'] ?? 'ERROR').'|'.($error['field'] ?? '');

            if (! isset($agrupado[$key])) {
                $agrupado[$key] = [
                    'code' => $error['code'] ?? 'ERROR',
                    'field' => $error['field'] ?? null,
                    'count' => 0,
                ];
            }

            $agrupado[$key]['count']++;
        }

        return array_values($agrupado);
    }

    private function respuestaFinal(SitLote $lote, array $contadores, array $errores, array $warnings, float $tiempoMs): array
    {
        $httpStatus = match (true) {
            $contadores['fallidos'] > 0 && $contadores['procesados'] === 0 => 422,
            $contadores['fallidos'] > 0 => 207,
            ($contadores['insertados'] + $contadores['actualizados']) === 0 && $contadores['omitidos'] > 0 => 200,
            default => 201,
        };

        $success = $contadores['fallidos'] === 0;

        $message = match (true) {
            $success && $contadores['insertados'] === 0 && $contadores['actualizados'] === 0 && $contadores['omitidos'] > 0 => 'Los registros ya existían; no se realizaron cambios.',
            $success => 'Carga procesada correctamente.',
            $httpStatus === 422 => 'No fue posible procesar la carga.',
            default => 'La carga se procesó parcialmente.',
        };

        return [
            'success' => $success,
            'message' => $message,
            'data' => [
                'received' => $contadores['recibidos'],
                'processed' => $contadores['procesados'],
                'inserted' => $contadores['insertados'],
                'updated' => $contadores['actualizados'],
                'omitted' => $contadores['omitidos'],
                'failed' => $contadores['fallidos'],
            ],
            'errors' => array_slice($errores, 0, 500),
            'warnings' => array_slice($warnings, 0, 500),
            'meta' => [
                'batch_id' => $lote->batch_id,
                'lote_id' => $lote->id,
                'status' => $lote->estado,
                'processing_time' => round($tiempoMs / 1000, 2),
                'replay' => false,
                'errors_truncated' => count($errores) > 500,
                'status_url' => '/api/sit/lotes/'.$lote->batch_id,
            ],
            'http_status' => $httpStatus,
        ];
    }

    private function respuestaReplay(SitLote $lote): array
    {
        $errores = [];
        $warnings = [];

        $registros = SitLoteRegistro::query()
            ->where('lote_id', $lote->id)
            ->orderBy('indice')
            ->get();

        foreach ($registros as $registro) {
            $recordId = $registro->id_externo ?? '#'.$registro->indice;

            foreach (($registro->errores ?? []) as $error) {
                $errores[] = ['record_id' => $recordId, 'indice' => $registro->indice] + $error;
            }

            foreach (($registro->warnings ?? []) as $warning) {
                $warnings[] = ['record_id' => $recordId, 'indice' => $registro->indice] + $warning;
            }
        }

        return [
            'success' => $lote->fallidos === 0,
            'message' => 'El lote ya fue procesado previamente.',
            'data' => [
                'received' => (int) $lote->recibidos,
                'processed' => (int) $lote->procesados,
                'inserted' => (int) $lote->insertados,
                'updated' => (int) $lote->actualizados,
                'omitted' => (int) $lote->omitidos,
                'failed' => (int) $lote->fallidos,
            ],
            'errors' => array_slice($errores, 0, 500),
            'warnings' => array_slice($warnings, 0, 500),
            'meta' => [
                'batch_id' => $lote->batch_id,
                'lote_id' => $lote->id,
                'status' => $lote->estado,
                'processing_time' => 0,
                'replay' => true,
                'errors_truncated' => count($errores) > 500,
                'status_url' => '/api/sit/lotes/'.$lote->batch_id,
            ],
            'http_status' => 200,
        ];
    }
}
