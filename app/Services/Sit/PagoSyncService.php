<?php

namespace App\Services\Sit;

use App\Models\Clientes\TbClientes;
use App\Models\TbAlertas;
use App\Models\TbOperaciones;
use App\Models\TbOperacionesPagos;
use App\Services\PLD\AlertaOperacionService;
use App\Services\PLD\AnalisisPagosService;
use App\Services\Sit\Concerns\ValidaRegistros;
use App\Services\Sit\Contratos\ProcesadorEntidad;
use Illuminate\Support\Facades\Validator;
use Throwable;

class PagoSyncService implements ProcesadorEntidad
{
    use ValidaRegistros;

    /** @var array<int, float> */
    private array $sumasPorOperacion = [];

    /** @var array<int, int> */
    private array $clientesPorOperacion = [];

    /** @var array<int, true> */
    private array $operacionesConPagos = [];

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

        $operacion = $this->resolverOperacion($registro);
        if (isset($operacion['error'])) {
            return $this->resultadoError([$operacion['error']], $registro);
        }

        /** @var TbOperaciones $operacion */
        $operacion = $operacion['operacion'];

        $cliente = $this->resolverCliente($registro);
        if (isset($cliente['error'])) {
            return $this->resultadoError([$cliente['error']], $registro);
        }

        /** @var TbClientes $cliente */
        $cliente = $cliente['cliente'];

        $folioPoliza = $this->limpiar($registro['folioPoliza'] ?? null);
        if ($folioPoliza !== null && trim((string) $operacion->FolioPoliza) !== $folioPoliza) {
            return $this->resultadoError([
                $this->errorCampo('folioPoliza', 'El folio de póliza no coincide con la operación indicada.', 'REFERENCIA_INCONSISTENTE'),
            ], $registro);
        }

        $folioEndoso = $this->limpiar($registro['folioEndoso'] ?? null);
        if ($folioEndoso !== null && trim((string) ($operacion->FolioEndoso ?? '')) !== $folioEndoso) {
            return $this->resultadoError([
                $this->errorCampo('folioEndoso', 'El folio de endoso no coincide con la operación indicada.', 'REFERENCIA_INCONSISTENTE'),
            ], $registro);
        }

        $idMoneda = $this->catalogos->moneda($registro['IDMoneda'] ?? null);
        if ($idMoneda === null) {
            return $this->resultadoError([$this->errorCampo('IDMoneda', 'La moneda no existe en catMonedas.', 'CATALOGO_INEXISTENTE')], $registro);
        }

        $idFormaPago = $this->catalogos->formaPago($registro['IDFormaPago'] ?? null);
        if ($idFormaPago === null) {
            return $this->resultadoError([$this->errorCampo('IDFormaPago', 'La forma de pago no existe en catFormaPagos.', 'CATALOGO_INEXISTENTE')], $registro);
        }

        $monto = (float) $registro['Monto'];
        if ($monto <= 0) {
            return $this->resultadoError([$this->errorCampo('Monto', 'El monto debe ser mayor a cero.', 'FORMATO_INVALIDO')], $registro);
        }

        $referencia = $this->referencias->buscar('pagos', $idExterno);
        if ($referencia !== null) {
            $pagoReferenciado = TbOperacionesPagos::find($referencia);

            if ($pagoReferenciado && (int) $pagoReferenciado->IDOperacion !== (int) $operacion->IDOperacion) {
                return $this->resultadoError([
                    $this->errorCampo('id_externo', 'El identificador externo ya está ligado a un pago de otra operación.', 'ID_EXTERNO_CONFLICTO'),
                ], $registro);
            }

            if ($pagoReferenciado) {
                return $this->resultadoOk('omitido', (int) $pagoReferenciado->IDOperacionPago, [[
                    'field' => 'id_externo',
                    'message' => 'El pago ya existe; se omitió el registro.',
                    'code' => 'DUPLICADO_OMITIDO',
                ]]);
            }
        }

        $prima = abs((float) $operacion->PrimaTotal);
        $sumaActual = $this->sumaOperacion((int) $operacion->IDOperacion);

        if ($prima > 0) {
            if ($sumaActual >= $prima) {
                return $this->resultadoError([
                    $this->errorCampo('IDOperacion', 'La póliza / endoso ya se encuentra pagada en su totalidad.', 'OPERACION_PAGADA'),
                ], $registro);
            }

            if (round($sumaActual + $monto, 2) > $prima) {
                return $this->resultadoError([
                    $this->errorCampo('Monto', 'El pago rebasa el total de la prima de la operación.', 'PAGO_EXCEDE_PRIMA'),
                ], $registro);
            }
        }

        $pago = TbOperacionesPagos::create([
            'IDOperacion' => $operacion->IDOperacion,
            'IDCliente' => $cliente->IDCliente,
            'Monto' => $monto,
            'IDMoneda' => $idMoneda,
            'IDFormaPago' => $idFormaPago,
            'TipoCambio' => (float) $registro['TipoCambio'],
            'FechaPago' => $registro['FechaPago'],
            'PagaTercero' => (bool) ($registro['PagaTercero'] ?? false),
            'AvisoDeCobro' => $this->limpiar($registro['AvisoDeCobro'] ?? null),
            'folioPoliza' => $folioPoliza ?? $operacion->FolioPoliza,
            'folioEndoso' => $folioEndoso ?? $operacion->FolioEndoso,
        ]);

        $this->sumasPorOperacion[(int) $operacion->IDOperacion] = round($sumaActual + $monto, 2);
        $this->clientesPorOperacion[(int) $operacion->IDOperacion] ??= (int) $cliente->IDCliente;
        $this->operacionesConPagos[(int) $operacion->IDOperacion] = true;

        $this->referencias->registrar(
            'pagos',
            $idExterno,
            (int) $pago->IDOperacionPago,
            $this->referencias->hashRegistro($registro),
            $contexto['lote']->id ?? null
        );

        return $this->resultadoOk('insertado', (int) $pago->IDOperacionPago);
    }

    public function finalizarChunk(array $contexto): void
    {
        //
    }

    public function finalizarLote(array $contexto, array $resultados): array
    {
        if (empty($contexto['generar_alertas']) || $this->operacionesConPagos === []) {
            return ['warnings' => [], 'errors' => []];
        }

        $warnings = [];
        $analisisService = app(AnalisisPagosService::class);
        $alertaService = app(AlertaOperacionService::class);
        $conversionMoneda = ['MXN' => 1, 'USD' => 2];

        foreach (array_keys($this->operacionesConPagos) as $idOperacion) {
            try {
                $operacion = TbOperaciones::find($idOperacion);

                if (! $operacion) {
                    $warnings[] = [
                        'field' => 'IDOperacion',
                        'message' => "No se encontró la operación {$idOperacion} para el análisis de alertas.",
                        'code' => 'REFERENCIA_INEXISTENTE',
                    ];

                    continue;
                }

                $pagos = TbOperacionesPagos::query()->where('IDOperacion', $idOperacion)->get();

                if ($pagos->isEmpty()) {
                    continue;
                }

                $pagosArr = $pagos->map(function (TbOperacionesPagos $pago) use ($conversionMoneda) {
                    $arr = $pago->toArray();
                    $arr['IDMonedaInt'] = $conversionMoneda[$arr['IDMoneda']] ?? null;

                    return $arr;
                })->toArray();

                $clienteAnalisis = TbClientes::find($this->clientesPorOperacion[$idOperacion] ?? $operacion->IDCliente);

                $resultado = $analisisService->analizarPagos($operacion, $pagosArr, $clienteAnalisis);
                $evidencias = $analisisService->generarEvidencias($resultado, $pagosArr);

                foreach ($resultado->alertasGenerar as $alertaData) {
                    $patron = $alertaData['patron'] ?? null;

                    if ($patron === null) {
                        continue;
                    }

                    if (TbAlertas::query()->where('IDOperacion', $idOperacion)->where('Patron', $patron)->exists()) {
                        continue;
                    }

                    $alertaService->crear(
                        $operacion,
                        $clienteAnalisis,
                        $alertaData,
                        $evidencias,
                        $pagos,
                        $resultado,
                        null
                    );
                }

                $this->crearAlertaPpeSiCorresponde($operacion, $pagos, $clienteAnalisis, $evidencias, $alertaService);
            } catch (Throwable $e) {
                \Log::error('[SIT sync] Error al analizar pagos de la operación', [
                    'IDOperacion' => $idOperacion,
                    'error' => $e->getMessage(),
                ]);

                $warnings[] = [
                    'field' => 'IDOperacion',
                    'message' => "No fue posible ejecutar el análisis de alertas de la operación {$idOperacion}.",
                    'code' => 'ERROR_ANALISIS',
                ];
            }
        }

        return ['warnings' => $warnings, 'errors' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglas(): array
    {
        return [
            'id_externo' => 'required|string|max:255',
            'operacion_id_externo' => 'required_without:IDOperacion|nullable|string|max:255',
            'IDOperacion' => 'required_without:operacion_id_externo|nullable|integer',
            'cliente_id_externo' => 'required_without:IDCliente|nullable|string|max:255',
            'IDCliente' => 'required_without:cliente_id_externo|nullable|integer',
            'Monto' => 'required|numeric',
            'IDMoneda' => 'required|string|max:10',
            'IDFormaPago' => 'required',
            'TipoCambio' => 'required|numeric|min:0.000001',
            'FechaPago' => 'required|date',
            'PagaTercero' => 'required|boolean',
            'AvisoDeCobro' => 'nullable|string|max:255',
            'folioPoliza' => 'nullable|string|max:50',
            'folioEndoso' => 'nullable|string|max:50',
        ];
    }

    /**
     * @return array{operacion:TbOperaciones}|array{error:array}
     */
    private function resolverOperacion(array $registro): array
    {
        $idLocal = isset($registro['IDOperacion']) && $registro['IDOperacion'] !== '' ? (int) $registro['IDOperacion'] : null;
        $idExterno = trim((string) ($registro['operacion_id_externo'] ?? ''));

        if ($idExterno !== '') {
            $referencia = $this->referencias->buscar('operaciones', $idExterno);

            if ($referencia === null) {
                return ['error' => $this->errorCampo('operacion_id_externo', 'La operación no existe en PLD. Sincronice primero las operaciones.', 'REFERENCIA_INEXISTENTE')];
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

        $operacion = $idLocal !== null ? TbOperaciones::find($idLocal) : null;

        if (! $operacion) {
            return ['error' => $this->errorCampo('IDOperacion', 'La operación no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
        }

        return ['operacion' => $operacion];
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
                return ['error' => $this->errorCampo('cliente_id_externo', 'El cliente pagador no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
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
            return ['error' => $this->errorCampo('IDCliente', 'El cliente pagador no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
        }

        return ['cliente' => $cliente];
    }

    private function sumaOperacion(int $idOperacion): float
    {
        if (! array_key_exists($idOperacion, $this->sumasPorOperacion)) {
            $this->sumasPorOperacion[$idOperacion] = round((float) TbOperacionesPagos::query()->where('IDOperacion', $idOperacion)->sum('Monto'), 2);
        }

        return $this->sumasPorOperacion[$idOperacion];
    }

    private function crearAlertaPpeSiCorresponde(
        TbOperaciones $operacion,
        $pagos,
        ?TbClientes $clienteAnalisis,
        array $evidencias,
        AlertaOperacionService $alertaService
    ): void {
        $existePpe = TbAlertas::query()
            ->where('Patron', AnalisisPagosService::PATRON_PPE)
            ->where('IDOperacion', $operacion->IDOperacion)
            ->exists();

        if ($existePpe) {
            return;
        }

        $ids = $pagos->pluck('IDCliente')->push($operacion->IDCliente)->unique()->filter()->values();
        $clientePpe = null;

        foreach ($ids as $idCliente) {
            $cliente = TbClientes::find($idCliente);

            if ($cliente && $cliente->EsPPEActivo) {
                $clientePpe = $cliente;
                break;
            }
        }

        if (! $clientePpe) {
            return;
        }

        $alertaService->crear(
            $operacion,
            $clientePpe,
            [
                'patron' => AnalisisPagosService::PATRON_PPE,
                'descripcion' => 'Persona Políticamente Expuesta',
                'razones' => 'Operación de cliente catalogado como persona políticamente expuesta (IDCliente '.$clientePpe->IDCliente.') en operación '.$operacion->IDOperacion,
            ],
            array_merge($evidencias, [
                'tipo' => 'PPE_Pago',
                'cliente_ppe_id' => $clientePpe->IDCliente,
                'operacion_id' => $operacion->IDOperacion,
            ]),
            $pagos,
            null,
            null
        );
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
