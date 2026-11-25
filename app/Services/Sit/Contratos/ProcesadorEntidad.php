<?php

namespace App\Services\Sit\Contratos;

interface ProcesadorEntidad
{
    /**
     * Permite precargar catálogos o referencias antes de procesar los registros.
     */
    public function prepararLote(array $registros, array $contexto): void;

    /**
     * Procesa un registro individual.
     *
     * @return array{accion:string,id_local:?int,errores:array,warnings:array,datos:?array}
     */
    public function procesarRegistro(array $registro, int $indice, array $contexto): array;

    /**
     * Se ejecuta al finalizar cada bloque, dentro de su transacción.
     */
    public function finalizarChunk(array $contexto): void;

    /**
     * Se ejecuta una sola vez al finalizar el lote.
     *
     * @return array{warnings:array,errors:array}
     */
    public function finalizarLote(array $contexto, array $resultados): array;
}
