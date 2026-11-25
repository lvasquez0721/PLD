<?php

namespace App\Services\Sit\Concerns;

use Illuminate\Contracts\Validation\Validator;

trait ValidaRegistros
{
    /**
     * @return array<int, array{field:?string,message:string,code:string}>
     */
    protected function erroresDeValidacion(Validator $validator): array
    {
        $errores = [];

        foreach ($validator->errors()->messages() as $field => $messages) {
            $mensaje = $messages[0] ?? 'Valor inválido.';
            $normalizado = mb_strtolower($mensaje);

            $code = (str_contains($normalizado, 'obligatorio')
                || str_contains($normalizado, 'required')
                || str_contains($normalizado, 'no puede ser nulo'))
                ? 'CAMPO_REQUERIDO'
                : 'FORMATO_INVALIDO';

            $errores[] = [
                'field' => $field,
                'message' => $mensaje,
                'code' => $code,
            ];
        }

        return $errores;
    }

    protected function errorCampo(string $field, string $message, string $code = 'FORMATO_INVALIDO'): array
    {
        return [
            'field' => $field,
            'message' => $message,
            'code' => $code,
        ];
    }

    /**
     * @return array{accion:string,id_local:?int,errores:array,warnings:array,datos:?array}
     */
    protected function resultadoError(array $errores, ?array $datos = null): array
    {
        return [
            'accion' => 'error',
            'id_local' => null,
            'errores' => $errores,
            'warnings' => [],
            'datos' => $datos,
        ];
    }

    /**
     * @return array{accion:string,id_local:?int,errores:array,warnings:array,datos:?array}
     */
    protected function resultadoOk(string $accion, ?int $idLocal = null, array $warnings = [], ?array $datos = null): array
    {
        return [
            'accion' => $accion,
            'id_local' => $idLocal,
            'errores' => [],
            'warnings' => $warnings,
            'datos' => $datos,
        ];
    }
}
