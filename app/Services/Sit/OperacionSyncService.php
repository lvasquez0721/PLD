<?php

namespace App\Services\Sit;

use App\Models\Clientes\TbClientes;
use App\Models\LogOperacionesPagos;
use App\Models\TbOperaciones;
use App\Models\TbOperacionesBeneficiarios;
use App\Models\TbOperacionesPagos;
use App\Services\PLD\PrimaCancelacionService;
use App\Services\Sit\Concerns\ValidaRegistros;
use App\Services\Sit\Contratos\ProcesadorEntidad;
use Carbon\Carbon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Validator;

class OperacionSyncService implements ProcesadorEntidad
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
        $folioPoliza = trim((string) $registro['FolioPoliza']);
        $folioEndoso = $this->normalizarFolioEndoso($registro['FolioEndoso'] ?? null);

        $cliente = $this->resolverCliente($registro);
        if (isset($cliente['error'])) {
            return $this->resultadoError([$cliente['error']], $registro);
        }

        /** @var TbClientes $cliente */
        $cliente = $cliente['cliente'];

        $idMoneda = $this->catalogos->moneda($registro['IDMoneda'] ?? null);
        if ($idMoneda === null) {
            return $this->resultadoError([$this->errorCampo('IDMoneda', 'La moneda no existe en catMonedas.', 'CATALOGO_INEXISTENTE')], $registro);
        }

        $idFormaPago = null;
        if (isset($registro['IDFormaPago']) && trim((string) $registro['IDFormaPago']) !== '') {
            $idFormaPago = $this->catalogos->formaPago($registro['IDFormaPago']);
            if ($idFormaPago === null) {
                return $this->resultadoError([$this->errorCampo('IDFormaPago', 'La forma de pago no existe en catFormaPagos.', 'CATALOGO_INEXISTENTE')], $registro);
            }
        }

        $idTipoPago = null;
        if (isset($registro['IDTipoPago']) && trim((string) $registro['IDTipoPago']) !== '') {
            $idTipoPago = $this->catalogos->tipoPago($registro['IDTipoPago']);
            if ($idTipoPago === null) {
                return $this->resultadoError([$this->errorCampo('IDTipoPago', 'El tipo de pago no existe en catTipoPagos.', 'CATALOGO_INEXISTENTE')], $registro);
            }
        }

        try {
            $inicio = Carbon::parse((string) $registro['FechaInicioVigencia'])->startOfDay();
            $fin = Carbon::parse((string) $registro['FechaFinVigencia'])->startOfDay();

            if ($fin->lt($inicio)) {
                return $this->resultadoError([
                    $this->errorCampo('FechaFinVigencia', 'La fecha fin de vigencia no puede ser anterior a la fecha inicio.', 'FORMATO_INVALIDO'),
                ], $registro);
            }
        } catch (\Throwable $e) {
            return $this->resultadoError([
                $this->errorCampo('FechaInicioVigencia', 'Las fechas de vigencia no tienen un formato válido.', 'FORMATO_INVALIDO'),
            ], $registro);
        }

        $referencia = $this->referencias->buscar('operaciones', $idExterno);
        if ($referencia !== null) {
            $operacionReferenciada = TbOperaciones::find($referencia);

            if (! $operacionReferenciada) {
                return $this->resultadoError([
                    $this->errorCampo('id_externo', 'La operación referenciada ya no existe en PLD.', 'REFERENCIA_INEXISTENTE'),
                ], $registro);
            }

            if (trim((string) $operacionReferenciada->FolioPoliza) !== $folioPoliza
                || $this->normalizarFolioEndoso($operacionReferenciada->FolioEndoso) !== $folioEndoso) {
                return $this->resultadoError([
                    $this->errorCampo('id_externo', 'El identificador externo ya está ligado a otra operación.', 'ID_EXTERNO_CONFLICTO'),
                ], $registro);
            }
        }

        $existente = $this->buscarOperacionPorFolio($folioPoliza, $folioEndoso);

        if ($existente) {
            $this->referencias->registrar('operaciones', $idExterno, (int) $existente->IDOperacion, $this->referencias->hashRegistro($registro), $contexto['lote']->id ?? null);

            return $this->resultadoOk('omitido', (int) $existente->IDOperacion, [[
                'field' => 'FolioPoliza',
                'message' => 'La operación ya existe; se omitió el registro.',
                'code' => 'DUPLICADO_OMITIDO',
            ]]);
        }

        $primaTotal = (float) $registro['PrimaTotal'];
        $aplicarCancelacion = ! empty($contexto['aplicar_reglas_cancelacion']);

        if (! empty($registro['EsEndosoCancelacion']) && $aplicarCancelacion) {
            $primaTotal = $this->aplicarEspejoCancelacion($folioPoliza, $primaTotal);
        }

        $datos = [
            'IDCliente' => $cliente->IDCliente,
            'IDMoneda' => $idMoneda,
            'IDFormaPago' => $idFormaPago,
            'IDTipoPago' => $idTipoPago,
            'FechaInicioVigencia' => $registro['FechaInicioVigencia'],
            'FechaFinVigencia' => $registro['FechaFinVigencia'],
            'RazonSocialAgente' => $this->limpiar($registro['RazonSocialAgente'] ?? null),
            'FolioPoliza' => $folioPoliza,
            'FolioEndoso' => $folioEndoso,
            'FechaEmision' => $registro['FechaEmision'],
            'PrimaTotal' => $primaTotal,
            'GastosEmision' => (float) $registro['GastosEmision'],
            'RFCAgente' => $this->limpiarMayusculas($registro['RFCAgente'] ?? null),
            'CURPAgente' => $this->limpiarMayusculas($registro['CURPAgente'] ?? null),
            'NombreAgente' => $this->limpiar($registro['NombreAgente'] ?? null),
            'APaternoAgente' => $this->limpiar($registro['APaternoAgente'] ?? null),
            'AMaternoAgente' => $this->limpiar($registro['AMaternoAgente'] ?? null),
            'tipoDocumento' => $this->limpiar($registro['tipoDocumento'] ?? null),
            'PagaTercero' => (bool) ($registro['PagaTercero'] ?? false),
            'EsquemaDePago' => $this->limpiar($registro['EsquemaDePago'] ?? null),
            'EsEndosoCancelacion' => (bool) ($registro['EsEndosoCancelacion'] ?? false),
        ];

        try {
            $operacion = TbOperaciones::create($datos);
        } catch (QueryException $e) {
            if (str_contains($e->getMessage(), 'uniq_poliza_endoso_scoped') || $e->getCode() === '23000') {
                $existente = $this->buscarOperacionPorFolio($folioPoliza, $folioEndoso);

                if ($existente) {
                    $this->referencias->registrar('operaciones', $idExterno, (int) $existente->IDOperacion, $this->referencias->hashRegistro($registro), $contexto['lote']->id ?? null);

                    return $this->resultadoOk('omitido', (int) $existente->IDOperacion, [[
                        'field' => 'FolioPoliza',
                        'message' => 'La operación ya existe; se omitió el registro.',
                        'code' => 'DUPLICADO_OMITIDO',
                    ]]);
                }
            }

            throw $e;
        }

        $this->guardarBeneficiarios($operacion, $registro['beneficiarios'] ?? []);

        $this->referencias->registrar('operaciones', $idExterno, (int) $operacion->IDOperacion, $this->referencias->hashRegistro($registro), $contexto['lote']->id ?? null);

        if (! empty($registro['EsEndosoCancelacion']) && $aplicarCancelacion) {
            $this->anularPagosBase($folioPoliza, (int) $operacion->IDOperacion);
        }

        return $this->resultadoOk('insertado', (int) $operacion->IDOperacion);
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
            'cliente_id_externo' => 'required_without:IDCliente|nullable|string|max:255',
            'IDCliente' => 'required_without:cliente_id_externo|nullable|integer',
            'FolioPoliza' => 'required|string|max:40',
            'FolioEndoso' => 'nullable|string|max:40',
            'FechaEmision' => 'required|date',
            'PrimaTotal' => 'required|numeric',
            'IDMoneda' => 'required|string|max:10',
            'FechaInicioVigencia' => 'required|date',
            'FechaFinVigencia' => 'required|date',
            'GastosEmision' => 'required|numeric',
            'IDFormaPago' => 'nullable',
            'IDTipoPago' => 'nullable',
            'RFCAgente' => 'nullable|string|max:14',
            'CURPAgente' => 'nullable|string|max:18',
            'NombreAgente' => 'nullable|string|max:100',
            'APaternoAgente' => 'nullable|string|max:100',
            'AMaternoAgente' => 'nullable|string|max:100',
            'RazonSocialAgente' => 'nullable|string|max:255',
            'PagaTercero' => 'required|boolean',
            'EsquemaDePago' => 'nullable|string|max:255',
            'EsEndosoCancelacion' => 'required|boolean',
            'tipoDocumento' => 'nullable|string|max:50',
            'beneficiarios' => 'nullable|array',
            'beneficiarios.*.RFC' => 'nullable|string|max:13',
            'beneficiarios.*.CURP' => 'nullable|string|max:18',
            'beneficiarios.*.nombre' => 'nullable|string|max:100',
            'beneficiarios.*.apellidoPaterno' => 'nullable|string|max:100',
            'beneficiarios.*.apellidoMaterno' => 'nullable|string|max:100',
            'beneficiarios.*.razonSocial' => 'nullable|string|max:255',
            'beneficiarios.*.preferente' => 'nullable|boolean',
            'beneficiarios.*.porcentajeParticipacion' => 'nullable|numeric|min:0|max:100',
        ];
    }

    /**
     * @return array{cliente:TbClientes}|array{error:array}
     */
    private function resolverCliente(array $registro): array
    {
        $idCliente = isset($registro['IDCliente']) && $registro['IDCliente'] !== '' ? (int) $registro['IDCliente'] : null;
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

            if ($idCliente !== null && $idCliente !== (int) $cliente->IDCliente) {
                return ['error' => $this->errorCampo('IDCliente', 'El IDCliente no coincide con el cliente_id_externo indicado.', 'REFERENCIA_INCONSISTENTE')];
            }

            return ['cliente' => $cliente];
        }

        $cliente = $idCliente !== null ? TbClientes::find($idCliente) : null;

        if (! $cliente) {
            return ['error' => $this->errorCampo('IDCliente', 'El cliente no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
        }

        return ['cliente' => $cliente];
    }

    private function buscarOperacionPorFolio(string $folioPoliza, ?string $folioEndoso): ?TbOperaciones
    {
        $query = TbOperaciones::query()->where('FolioPoliza', $folioPoliza);

        if ($folioEndoso === null) {
            $query->where(function ($q) {
                $q->whereNull('FolioEndoso')->orWhere('FolioEndoso', '');
            });
        } else {
            $query->where('FolioEndoso', $folioEndoso);
        }

        return $query->orderBy('IDOperacion')->first();
    }

    private function guardarBeneficiarios(TbOperaciones $operacion, array $beneficiarios): void
    {
        foreach ($beneficiarios as $beneficiario) {
            TbOperacionesBeneficiarios::create([
                'IDOperacion' => $operacion->IDOperacion,
                'RFCBeneficiario' => $this->limpiarMayusculas($beneficiario['RFC'] ?? null),
                'CURPBeneficiario' => $this->limpiarMayusculas($beneficiario['CURP'] ?? null),
                'NombreBeneficiario' => $this->limpiar($beneficiario['nombre'] ?? null),
                'APaternoBeneficiario' => $this->limpiar($beneficiario['apellidoPaterno'] ?? null),
                'AMaternoBeneficiario' => $this->limpiar($beneficiario['apellidoMaterno'] ?? null),
                'RazonSocialBeneficiario' => $this->limpiar($beneficiario['razonSocial'] ?? null),
                'Preferente' => (bool) ($beneficiario['preferente'] ?? false),
                'PorcentajeParticipacion' => isset($beneficiario['porcentajeParticipacion']) ? (float) $beneficiario['porcentajeParticipacion'] : null,
            ]);
        }
    }

    private function aplicarEspejoCancelacion(string $folioPoliza, float $primaRecibida): float
    {
        try {
            [$existeHistorial, $sumaHistorial] = PrimaCancelacionService::sumaHistorialPrevioConBloqueo($folioPoliza);

            if ($existeHistorial) {
                $primaEsperada = round(-(float) $sumaHistorial, 2) + 0.0;

                if (PrimaCancelacionService::necesitaCorreccion($primaRecibida, $primaEsperada)) {
                    return $primaEsperada;
                }
            }
        } catch (\Throwable $e) {
            \Log::warning('[SIT sync] No se pudo aplicar el espejo de cancelación: '.$e->getMessage(), [
                'folio_poliza' => $folioPoliza,
            ]);
        }

        return $primaRecibida;
    }

    private function anularPagosBase(string $folioPoliza, int $idOperacionEndoso): void
    {
        $base = TbOperaciones::query()
            ->where('FolioPoliza', $folioPoliza)
            ->where('IDOperacion', '!=', $idOperacionEndoso)
            ->orderBy('IDOperacion')
            ->first();

        if (! $base) {
            return;
        }

        $pagos = TbOperacionesPagos::query()->where('IDOperacion', $base->IDOperacion)->get();

        foreach ($pagos as $pago) {
            $datos = $pago->toArray();
            unset($datos['IDOperacionPago']);

            $log = new LogOperacionesPagos;
            $log->fill($datos);
            $log->save();

            $pago->delete();
        }
    }

    private function normalizarFolioEndoso($valor): ?string
    {
        $texto = trim((string) ($valor ?? ''));

        return $texto === '' ? null : $texto;
    }

    private function limpiar($valor): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : $texto;
    }

    private function limpiarMayusculas($valor): ?string
    {
        $texto = $this->limpiar($valor);

        return $texto === null ? null : mb_strtoupper($texto);
    }
}
