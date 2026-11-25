<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureSitSyncAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user) {
            return $this->error('Token de autenticación ausente o inválido.', 'AUTENTICACION_REQUERIDA', 401);
        }

        $token = $user->currentAccessToken();

        // Solo se aceptan tokens de API. Las sesiones web no deben consumir
        // endpoints de escritura masiva, salvo en el entorno de pruebas.
        if ($token instanceof \Laravel\Sanctum\TransientToken && ! app()->environment('testing')) {
            return $this->error('Se requiere un token de API para sincronizar información con SIT.', 'SIN_PERMISO', 403);
        }

        if (! $token || ! $token->can((string) config('sit_sync.ability', 'sit:sync'))) {
            return $this->error('El token no tiene permiso para sincronizar información con SIT.', 'SIN_PERMISO', 403);
        }

        $ipsPermitidas = config('sit_sync.allowed_ips', []);

        if (! empty($ipsPermitidas) && ! in_array($request->ip(), $ipsPermitidas, true)) {
            return $this->error('La dirección IP no está autorizada para consumir esta API.', 'SIN_PERMISO', 403);
        }

        if ($request->isMethod('POST')) {
            $contentType = strtolower((string) $request->header('Content-Type', ''));

            if (! str_contains($contentType, 'application/json')) {
                return $this->error('El contenido debe enviarse como application/json.', 'CONTENT_TYPE_INVALIDO', 415);
            }

            $maximo = (int) config('sit_sync.max_payload_bytes', 10 * 1024 * 1024);
            $longitud = (int) ($request->server('CONTENT_LENGTH') ?? 0);

            if ($longitud > $maximo || strlen((string) $request->getContent()) > $maximo) {
                return $this->error('El tamaño de la solicitud excede el límite permitido.', 'PAYLOAD_EXCEDIDO', 413);
            }
        }

        return $next($request);
    }

    private function error(string $message, string $code, int $status): Response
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
            'errors' => [[
                'record_id' => null,
                'field' => null,
                'message' => $message,
                'code' => $code,
            ]],
            'warnings' => [],
            'meta' => [
                'batch_id' => null,
                'lote_id' => null,
                'status' => 'fallido',
                'processing_time' => 0,
                'replay' => false,
                'errors_truncated' => false,
            ],
        ], $status);
    }
}
