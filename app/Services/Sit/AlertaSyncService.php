<?php

namespace App\Services\Sit;

use App\Models\CatFormaPagos;
use App\Models\Clientes\TbClientes;
use App\Models\TbAlertas;
use App\Models\TbOperaciones;
use App\Models\TbOperacionesPagos;
use App\Models\TbPagosAlertas;
use App\Services\PLD\ReporteRegulatorioService;
use App\Services\Sit\Concerns\ValidaRegistros;
use App\Services\Sit\Contratos\ProcesadorEntidad;
use Carbon\Carbon;
use Illuminate\Support\Facades\Validator;
use Throwable;

class AlertaSyncService implements ProcesadorEntidad
{
    use ValidaRegistros;

    public function __construct(
        private readonly CatalogoResolver $catalogos,
        private readonly ReferenciaExternaService $referencias
    ) {}

    public function prepararLote(array $registros, array $contexto): void
    {
        //
    }

    public function procesarRegistro(array $registro, int $indice, array $contexto): array
    {
        $validator = Validator::make($registro, $this->reglas());

        if ($validator->fails()) {
            return $this->resultadoError($this->erroresDeValidacion($validator), $registro);
        }

        $idExterno = trim((string) $registro['id_externo']);
        $patron = trim((string) $registro['Patron']);
        $estatus = trim((string) $registro['Estatus']);

        if (config('sit_sync.validar_patrones', false)
            && ! in_array($patron, config('sit_sync.patrones_alerta', []), true)) {
            return $this->resultadoError([
                $this->errorCampo('Patron', 'El patrón de alerta no está permitido.', 'CATALOGO_INEXISTENTE'),
            ], $registro);
        }

        if (! in_array($estatus, config('sit_sync.estatus_alerta', []), true)) {
            return $this->resultadoError([
                $this->errorCampo('Estatus', 'El estatus de la alerta no está permitido.', 'CATALOGO_INEXISTENTE'),
            ], $registro);
        }

        $cliente = $this->resolverCliente($registro);
        if (isset($cliente['error'])) {
            return $this->resultadoError([$cliente['error']], $registro);
        }

        /** @var TbClientes $cliente */
        $cliente = $cliente['cliente'];

        $operacion = $this->resolverOperacion($registro);
        if (isset($operacion['error'])) {
            return $this->resultadoError([$operacion['error']], $registro);
        }

        /** @var TbOperaciones|null $operacion */
        $operacion = $operacion['operacion'];

        $pagos = $this->resolverPagos($registro, $operacion);
        if (isset($pagos['error'])) {
            return $this->resultadoError([$pagos['error']], $registro);
        }
        $pagos = $pagos['pagos'];

        $idMoneda = null;
        if (isset($registro['IDMoneda']) && trim((string) $registro['IDMoneda']) !== '') {
            $idMoneda = $this->catalogos->moneda($registro['IDMoneda']);
            if ($idMoneda === null) {
                return $this->resultadoError([$this->errorCampo('IDMoneda', 'La moneda no existe en catMonedas.', 'CATALOGO_INEXISTENTE')], $registro);
            }
        } elseif ($operacion) {
            $idMoneda = $operacion->IDMoneda;
        }

        $instrumento = $this->resolverInstrumento($registro['InstrumentoMonetario'] ?? null);
        if (isset($instrumento['error'])) {
            return $this->resultadoError([$instrumento['error']], $registro);
        }
        $instrumento = $instrumento['instrumento'];

        $referencia = $this->referencias->buscar('alertas', $idExterno);
        $existente = $referencia !== null ? TbAlertas::find($referencia) : null;

        if (! $existente) {
            $existente = $this->buscarAlertaNatural($cliente, $patron, $operacion);
        }

        if ($existente) {
            return $this->actualizarExistente($existente, $registro, $cliente, $operacion, $pagos, $patron, $estatus, $idExterno, $idMoneda, $instrumento, $contexto);
        }

        $atributos = $this->construirAtributos($registro, $cliente, $operacion, $patron, $estatus, $idMoneda, $instrumento);
        $alerta = TbAlertas::create($atributos);

        $this->sincronizarPagosAlerta($alerta, $pagos);
        $this->referencias->registrar('alertas', $idExterno, (int) $alerta->IDRegistroAlerta, $this->referencias->hashRegistro($registro), $contexto['lote']->id ?? null);

        $warnings = $this->emitirReporteSiCorresponde($alerta, $estatus, (bool) ($contexto['emitir_reporte'] ?? false));

        return $this->resultadoOk('insertado', (int) $alerta->IDRegistroAlerta, $warnings);
    }

    public function finalizarChunk(array $contexto): void
    {
        //
    }

    public function finalizarLote(array $contexto, array $resultados): array
    {
        return ['warnings' => [], 'errors' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglas(): array
    {
        return [
            'id_externo' => 'required|string|max:255',
            'Patron' => 'required|string|max:255',
            'Estatus' => 'required|string|max:50',
            'cliente_id_externo' => 'required_without:IDCliente|nullable|string|max:255',
            'IDCliente' => 'required_without:cliente_id_externo|nullable|integer',
            'operacion_id_externo' => 'nullable|string|max:255',
            'IDOperacion' => 'nullable|integer',
            'Folio' => 'nullable|string|max:255',
            'Cliente' => 'nullable|string|max:255',
            'Poliza' => 'nullable|string|max:255',
            'FechaDeteccion' => 'nullable|date',
            'HoraDeteccion' => 'nullable|string|max:20',
            'FechaOperacion' => 'nullable|date',
            'HoraOperacion' => 'nullable|string|max:20',
            'MontoOperacion' => 'nullable|numeric',
            'InstrumentoMonetario' => 'nullable|string|max:255',
            'RFCAgente' => 'nullable|string|max:255',
            'Agente' => 'nullable|string|max:255',
            'Descripcion' => 'required|string|max:255',
            'Razones' => 'required|string',
            'Evidencias' => 'nullable',
            'IDReporteOP' => 'nullable|integer',
            'IDMoneda' => 'nullable|string|max:10',
            'pagos' => 'nullable|array',
            'pagos.*.pago_id_externo' => 'nullable|string|max:255',
            'pagos.*.IDOperacionPago' => 'nullable|integer',
            'pagos.*.InstrumentoMonetario' => 'nullable|string|max:255',
        ];
    }

    /**
     * @return array{cliente:TbClientes}|array{error:array}
     */
    private function resolverCliente(array $registro): array
    {
        $idLocal = isset($registro['IDCliente']) && $registro['IDCliente'] !== '' ? (int) $registro['IDCliente'] : null;
        $idExterno = trim((string) ($registro['cliente_id_externo'] ?? ''));

        if ($idExterno !== '') {
            $mapeo = $this->referencias->clientesPorIdExterno((int) config('sit_sync.idsistema', 1), $idExterno);

            if ($mapeo['ambiguo']) {
                return ['error' => $this->errorCampo('cliente_id_externo', 'El identificador externo del cliente apunta a más de un cliente de PLD.', 'REFERENCIA_AMBIGUA')];
            }

            if (empty($mapeo['ids'])) {
                return ['error' => $this->errorCampo('cliente_id_externo', 'El cliente no existe en PLD. Sincronice primero los clientes.', 'REFERENCIA_INEXISTENTE')];
            }

            $cliente = TbClientes::find($mapeo['ids'][0]);

            if (! $cliente) {
                return ['error' => $this->errorCampo('cliente_id_externo', 'El cliente mapeado ya no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
            }

            if ($idLocal !== null && $idLocal !== (int) $cliente->IDCliente) {
                return ['error' => $this->errorCampo('IDCliente', 'El IDCliente no coincide con el cliente_id_externo indicado.', 'REFERENCIA_INCONSISTENTE')];
            }

            return ['cliente' => $cliente];
        }

        $cliente = $idLocal !== null ? TbClientes::find($idLocal) : null;

        if (! $cliente) {
            return ['error' => $this->errorCampo('IDCliente', 'El cliente no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
        }

        return ['cliente' => $cliente];
    }

    /**
     * @return array{operacion:?TbOperaciones}|array{error:array}
     */
    private function resolverOperacion(array $registro): array
    {
        $idLocal = isset($registro['IDOperacion']) && $registro['IDOperacion'] !== '' ? (int) $registro['IDOperacion'] : null;
        $idExterno = trim((string) ($registro['operacion_id_externo'] ?? ''));

        if ($idExterno !== '') {
            $referencia = $this->referencias->buscar('operaciones', $idExterno);

            if ($referencia === null) {
                return ['error' => $this->errorCampo('operacion_id_externo', 'La operación no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
            }

            $operacion = TbOperaciones::find($referencia);

            if (! $operacion) {
                return ['error' => $this->errorCampo('operacion_id_externo', 'La operación mapeada ya no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
            }

            if ($idLocal !== null && $idLocal !== (int) $operacion->IDOperacion) {
                return ['error' => $this->errorCampo('IDOperacion', 'El IDOperacion no coincide con la operación externa indicada.', 'REFERENCIA_INCONSISTENTE')];
            }

            return ['operacion' => $operacion];
        }

        if ($idLocal !== null) {
            $operacion = TbOperaciones::find($idLocal);

            if (! $operacion) {
                return ['error' => $this->errorCampo('IDOperacion', 'La operación no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
            }

            return ['operacion' => $operacion];
        }

        return ['operacion' => null];
    }

    /**
     * @return array{pagos:array}|array{error:array}
     */
    private function resolverPagos(array $registro, ?TbOperaciones $operacion): array
    {
        $resultado = [];

        foreach (($registro['pagos'] ?? []) as $indice => $pago) {
            $idLocal = isset($pago['IDOperacionPago']) && $pago['IDOperacionPago'] !== '' ? (int) $pago['IDOperacionPago'] : null;
            $idExterno = trim((string) ($pago['pago_id_externo'] ?? ''));

            if ($idExterno !== '') {
                $referencia = $this->referencias->buscar('pagos', $idExterno);

                if ($referencia === null) {
                    return ['error' => $this->errorCampo("pagos.{$indice}.pago_id_externo", 'El pago no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
                }

                $modelo = TbOperacionesPagos::find($referencia);

                if (! $modelo) {
                    return ['error' => $this->errorCampo("pagos.{$indice}.pago_id_externo", 'El pago mapeado ya no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
                }

                if ($idLocal !== null && $idLocal !== (int) $modelo->IDOperacionPago) {
                    return ['error' => $this->errorCampo("pagos.{$indice}.IDOperacionPago", 'El IDOperacionPago no coincide con el pago externo indicado.', 'REFERENCIA_INCONSISTENTE')];
                }
            } else {
                $modelo = $idLocal !== null ? TbOperacionesPagos::find($idLocal) : null;

                if (! $modelo) {
                    return ['error' => $this->errorCampo("pagos.{$indice}.IDOperacionPago", 'El pago no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
                }
            }

            if ($operacion && (int) $modelo->IDOperacion !== (int) $operacion->IDOperacion) {
                return ['error' => $this->errorCampo("pagos.{$indice}.IDOperacionPago", 'El pago no pertenece a la operación de la alerta.', 'REFERENCIA_INCONSISTENTE')];
            }

            $instrumento = $this->resolverInstrumento($pago['InstrumentoMonetario'] ?? null);
            if (isset($instrumento['error'])) {
                return ['error' => $this->errorCampo("pagos.{$indice}.InstrumentoMonetario", $instrumento['error']['message'], 'CATALOGO_INEXISTENTE')];
            }

            $resultado[] = [
                'modelo' => $modelo,
                'instrumento' => $instrumento['instrumento'],
            ];
        }

        return ['pagos' => $resultado];
    }

    /**
     * @return array{instrumento:?string}|array{error:array}
     */
    private function resolverInstrumento($valor): array
    {
        if ($valor === null || trim((string) $valor) === '') {
            return ['instrumento' => null];
        }

        $texto = trim((string) $valor);

        if (is_numeric($texto)) {
            $nombre = $this->catalogos->nombreFormaPago((int) $texto);

            if ($nombre === null) {
                return ['error' => $this->errorCampo('InstrumentoMonetario', 'La forma de pago no existe en catFormaPagos.', 'CATALOGO_INEXISTENTE')];
            }

            return ['instrumento' => $nombre];
        }

        return ['instrumento' => $texto];
    }

    private function buscarAlertaNatural(TbClientes $cliente, string $patron, ?TbOperaciones $operacion): ?TbAlertas
    {
        if (strcasecmp($patron, 'Actividad vulnerable') === 0) {
            $clave = TbAlertas::claveActividadVulnerable($cliente);

            return TbAlertas::query()
                ->where('ActividadVulnerableUnica', $clave)
                ->orderBy('IDRegistroAlerta')
                ->first();
        }

        $query = TbAlertas::query()
            ->where('Patron', $patron)
            ->where('IDCliente', $cliente->IDCliente);

        if ($operacion) {
            $query->where('IDOperacion', $operacion->IDOperacion);
        } else {
            $query->whereNull('IDOperacion');
        }

        return $query->orderBy('IDRegistroAlerta')->first();
    }

    private function construirAtributos(
        array $registro,
        TbClientes $cliente,
        ?TbOperaciones $operacion,
        string $patron,
        string $estatus,
        ?string $idMoneda,
        ?string $instrumento
    ): array {
        $fechaDeteccion = $this->fecha($registro['FechaDeteccion'] ?? null)
            ?? ($operacion?->FechaEmision ? (string) $operacion->FechaEmision : now()->toDateString());

        $fechaOperacion = $this->fecha($registro['FechaOperacion'] ?? null)
            ?? ($operacion?->FechaEmision ? (string) $operacion->FechaEmision : null);

        $atributos = [
            'Folio' => $this->limpiar($registro['Folio'] ?? null),
            'Patron' => $patron,
            'IDCliente' => $cliente->IDCliente,
            'IDOperacion' => $operacion?->IDOperacion,
            'Cliente' => $this->limpiar($registro['Cliente'] ?? null) ?? TbAlertas::nombreParaCliente($cliente),
            'Poliza' => $this->limpiar($registro['Poliza'] ?? null) ?? $operacion?->FolioPoliza,
            'FechaDeteccion' => $fechaDeteccion,
            'HoraDeteccion' => $this->hora($registro['HoraDeteccion'] ?? null) ?? now()->format('H:i:s'),
            'FechaOperacion' => $fechaOperacion,
            'HoraOperacion' => $this->hora($registro['HoraOperacion'] ?? null) ?? now()->format('H:i:s'),
            'MontoOperacion' => array_key_exists('MontoOperacion', $registro)
                ? (float) $registro['MontoOperacion']
                : ($operacion?->PrimaTotal),
            'InstrumentoMonetario' => $instrumento,
            'RFCAgente' => $this->limpiar($registro['RFCAgente'] ?? null) ?? $operacion?->RFCAgente,
            'Agente' => $this->limpiar($registro['Agente'] ?? null) ?? $this->nombreAgente($operacion),
            'Estatus' => $estatus,
            'Descripcion' => trim((string) $registro['Descripcion']),
            'Razones' => trim((string) $registro['Razones']),
            'Evidencias' => $this->normalizarEvidencias($registro['Evidencias'] ?? null),
            'IDReporteOP' => isset($registro['IDReporteOP']) && $registro['IDReporteOP'] !== '' ? (int) $registro['IDReporteOP'] : null,
            'IDMoneda' => $idMoneda,
        ];

        if (strcasecmp($patron, 'Actividad vulnerable') === 0) {
            $atributos['ActividadVulnerableUnica'] = TbAlertas::claveActividadVulnerable($cliente);
        }

        return $atributos;
    }

    private function actualizarExistente(
        TbAlertas $alerta,
        array $registro,
        TbClientes $cliente,
        ?TbOperaciones $operacion,
        array $pagos,
        string $patron,
        string $estatus,
        string $idExterno,
        ?string $idMoneda,
        ?string $instrumento,
        array $contexto
    ): array {
        if (strcasecmp((string) $alerta->Patron, $patron) !== 0) {
            return $this->resultadoError([
                $this->errorCampo('Patron', 'El patrón de una alerta existente no puede cambiar.', 'ALERTA_INMUTABLE'),
            ], $registro);
        }

        $esActividadVulnerable = strcasecmp($patron, 'Actividad vulnerable') === 0;

        if (! $esActividadVulnerable && (int) $alerta->IDCliente !== (int) $cliente->IDCliente) {
            return $this->resultadoError([
                $this->errorCampo('cliente_id_externo', 'El cliente de una alerta existente no puede cambiar.', 'ALERTA_INMUTABLE'),
            ], $registro);
        }

        $idOperacionAlerta = $alerta->IDOperacion === null ? null : (int) $alerta->IDOperacion;
        $idOperacionNueva = $operacion?->IDOperacion === null ? null : (int) $operacion->IDOperacion;

        if ($idOperacionAlerta !== $idOperacionNueva) {
            return $this->resultadoError([
                $this->errorCampo('operacion_id_externo', 'La operación de una alerta existente no puede cambiar.', 'ALERTA_INMUTABLE'),
            ], $registro);
        }

        $this->referencias->registrar('alertas', $idExterno, (int) $alerta->IDRegistroAlerta, $this->referencias->hashRegistro($registro), $contexto['lote']->id ?? null);

        if (($contexto['modo'] ?? 'upsert') === 'insert_only') {
            return $this->resultadoOk('omitido', (int) $alerta->IDRegistroAlerta, [[
                'field' => 'id_externo',
                'message' => 'La alerta ya existe; se omitió el registro.',
                'code' => 'DUPLICADO_OMITIDO',
            ]]);
        }

        $actualizables = [
            'Estatus' => $estatus,
            'Descripcion' => trim((string) $registro['Descripcion']),
            'Razones' => trim((string) $registro['Razones']),
        ];

        if (array_key_exists('Folio', $registro)) {
            $actualizables['Folio'] = $this->limpiar($registro['Folio']);
        }
        if (array_key_exists('Cliente', $registro)) {
            $actualizables['Cliente'] = $this->limpiar($registro['Cliente']);
        }
        if (array_key_exists('Poliza', $registro)) {
            $actualizables['Poliza'] = $this->limpiar($registro['Poliza']);
        }
        if (array_key_exists('FechaDeteccion', $registro)) {
            $actualizables['FechaDeteccion'] = $this->fecha($registro['FechaDeteccion']);
        }
        if (array_key_exists('HoraDeteccion', $registro)) {
            $actualizables['HoraDeteccion'] = $this->hora($registro['HoraDeteccion']);
        }
        if (array_key_exists('FechaOperacion', $registro)) {
            $actualizables['FechaOperacion'] = $this->fecha($registro['FechaOperacion']);
        }
        if (array_key_exists('HoraOperacion', $registro)) {
            $actualizables['HoraOperacion'] = $this->hora($registro['HoraOperacion']);
        }
        if (array_key_exists('MontoOperacion', $registro)) {
            $actualizables['MontoOperacion'] = (float) $registro['MontoOperacion'];
        }
        if (array_key_exists('InstrumentoMonetario', $registro)) {
            $actualizables['InstrumentoMonetario'] = $instrumento;
        }
        if (array_key_exists('RFCAgente', $registro)) {
            $actualizables['RFCAgente'] = $this->limpiar($registro['RFCAgente']);
        }
        if (array_key_exists('Agente', $registro)) {
            $actualizables['Agente'] = $this->limpiar($registro['Agente']);
        }
        if (array_key_exists('Evidencias', $registro)) {
            $actualizables['Evidencias'] = $this->normalizarEvidencias($registro['Evidencias']);
        }
        if (array_key_exists('IDReporteOP', $registro)) {
            $actualizables['IDReporteOP'] = $registro['IDReporteOP'] !== null && $registro['IDReporteOP'] !== ''
                ? (int) $registro['IDReporteOP']
                : null;
        }
        if (array_key_exists('IDMoneda', $registro)) {
            $actualizables['IDMoneda'] = $idMoneda;
        }

        $alerta->fill($actualizables);
        $alerta->save();

        $this->sincronizarPagosAlerta($alerta, $pagos);
        $warnings = $this->emitirReporteSiCorresponde($alerta, $estatus, (bool) ($contexto['emitir_reporte'] ?? false));

        return $this->resultadoOk('actualizado', (int) $alerta->IDRegistroAlerta, $warnings);
    }

    private function sincronizarPagosAlerta(TbAlertas $alerta, array $pagos): void
    {
        foreach ($pagos as $pago) {
            /** @var TbOperacionesPagos $modelo */
            $modelo = $pago['modelo'];
            $instrumento = $pago['instrumento']
                ?? CatFormaPagos::where('IDFormaPago', $modelo->IDFormaPago)->value('FormaPago')
                ?? $alerta->InstrumentoMonetario
                ?? 'Por definir';

            TbPagosAlertas::firstOrCreate(
                [
                    'IDRegistroAlerta' => $alerta->IDRegistroAlerta,
                    'IDOperacionPago' => $modelo->IDOperacionPago,
                ],
                [
                    'InstrumentoMonetario' => $instrumento,
                ]
            );
        }
    }

    /**
     * @return array<int, array{field:string,message:string,code:string}>
     */
    private function emitirReporteSiCorresponde(TbAlertas $alerta, string $estatus, bool $emitir): array
    {
        if (! $emitir || ! in_array($estatus, ['Por reportar', 'Enviado', 'Reportado'], true)) {
            return [];
        }

        try {
            app(ReporteRegulatorioService::class)->emitirDesdeAlerta($alerta, $estatus);
        } catch (Throwable $e) {
            \Log::error('[SIT sync] No se pudo emitir el reporte regulatorio de la alerta', [
                'IDRegistroAlerta' => $alerta->IDRegistroAlerta,
                'error' => $e->getMessage(),
            ]);

            return [[
                'field' => 'Estatus',
                'message' => 'La alerta se guardó, pero no fue posible emitir el reporte regulatorio.',
                'code' => 'REPORTE_REGULATORIO_ERROR',
            ]];
        }

        return [];
    }

    private function nombreAgente(?TbOperaciones $operacion): ?string
    {
        if (! $operacion) {
            return null;
        }

        $nombre = trim(($operacion->NombreAgente ?? '').' '.($operacion->APaternoAgente ?? '').' '.($operacion->AMaternoAgente ?? ''));

        return $nombre === '' ? null : $nombre;
    }

    private function normalizarEvidencias($evidencias): ?string
    {
        if ($evidencias === null) {
            return null;
        }

        if (is_array($evidencias)) {
            return json_encode($evidencias, JSON_UNESCAPED_UNICODE);
        }

        return (string) $evidencias;
    }

    private function fecha($valor): ?string
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $valor)->toDateString();
        } catch (Throwable $e) {
            return null;
        }
    }

    private function hora($valor): ?string
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $valor)->format('H:i:s');
        } catch (Throwable $e) {
            return null;
        }
    }

    private function limpiar($valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }
}
