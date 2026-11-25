<?php

namespace App\Services\Sit;

use App\Models\Clientes\CatIDClientesSistema;
use App\Models\Clientes\CatTipoPersona;
use App\Models\Clientes\LogClientes;
use App\Models\Clientes\LogClientesDomicilio;
use App\Models\Clientes\TbClientes;
use App\Models\Clientes\TbClientesDomicilio;
use App\Services\PLD\RegistroPLDService;
use App\Services\Sit\Concerns\ValidaRegistros;
use App\Services\Sit\Contratos\ProcesadorEntidad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class ClienteSyncService implements ProcesadorEntidad
{
    use ValidaRegistros;

    private ?int $nextIdOrigenSistema = null;

    /** @var array<string, array<int, int>> */
    private array $clientesPorExterno = [];

    /** @var array<int, TbClientes> */
    private array $clientesPorId = [];

    /** @var array<string, array<int, TbClientes>> */
    private array $clientesPorRfc = [];

    /** @var array<int, array<string, mixed>> */
    private array $domiciliosPendientes = [];

    /** @var array<int, array<string, mixed>> */
    private array $mapeosPendientes = [];

    public function __construct(private readonly CatalogoResolver $catalogos) {}

    public function prepararLote(array $registros, array $contexto): void
    {
        $idsistema = (int) config('sit_sync.idsistema', 1);

        $idsExternos = [];
        $rfcs = [];

        foreach ($registros as $registro) {
            $idExterno = trim((string) ($registro['id_externo'] ?? ''));
            if ($idExterno !== '') {
                $idsExternos[] = $idExterno;
            }

            $rfc = mb_strtoupper(trim((string) ($registro['RFC'] ?? '')));
            if ($rfc !== '') {
                $rfcs[] = $rfc;
            }
        }

        $idsExternos = array_values(array_unique($idsExternos));
        $rfcs = array_values(array_unique($rfcs));

        $idsClientes = [];

        if ($idsExternos !== []) {
            $mapeos = CatIDClientesSistema::query()
                ->where('IDSistema', $idsistema)
                ->whereIn('NCliente', $idsExternos)
                ->get(['IDCliente', 'NCliente']);

            foreach ($mapeos as $mapeo) {
                $this->clientesPorExterno[(string) $mapeo->NCliente][] = (int) $mapeo->IDCliente;
                $idsClientes[] = (int) $mapeo->IDCliente;
            }

            $idsClientes = array_values(array_unique($idsClientes));
        }

        if ($idsClientes === [] && $rfcs === []) {
            return;
        }

        $query = TbClientes::query();

        $query->where(function ($q) use ($idsClientes, $rfcs) {
            if ($idsClientes !== []) {
                $q->whereIn('IDCliente', $idsClientes);
            }

            if ($rfcs !== []) {
                $metodo = $idsClientes === [] ? 'whereIn' : 'orWhereIn';
                $q->{$metodo}('RFC', $rfcs);
            }
        });

        foreach ($query->get() as $cliente) {
            $this->recordarCliente($cliente);
        }
    }

    public function finalizarChunk(array $contexto): void
    {
        $this->flushPendientes();
    }

    public function procesarRegistro(array $registro, int $indice, array $contexto): array
    {
        $marcaDomicilios = count($this->domiciliosPendientes);
        $marcaMapeos = count($this->mapeosPendientes);

        try {
            return $this->procesarRegistroInterno($registro, $indice, $contexto);
        } catch (\Throwable $e) {
            array_splice($this->domiciliosPendientes, $marcaDomicilios);
            array_splice($this->mapeosPendientes, $marcaMapeos);

            throw $e;
        }
    }

    private function procesarRegistroInterno(array $registro, int $indice, array $contexto): array
    {
        $validator = Validator::make($registro, $this->reglas());

        if ($validator->fails()) {
            return $this->resultadoError($this->erroresDeValidacion($validator), $registro);
        }

        $idExterno = trim((string) $registro['id_externo']);
        $rfc = mb_strtoupper(trim((string) $registro['RFC']));

        if ($rfc === '') {
            return $this->resultadoError([$this->errorCampo('RFC', 'El RFC es obligatorio.', 'CAMPO_REQUERIDO')], $registro);
        }

        $tipoPersona = $this->catalogos->tipoPersona($registro['IDTipoPersona'] ?? null);
        if ($tipoPersona === null) {
            return $this->resultadoError([$this->errorCampo('IDTipoPersona', 'El tipo de persona no existe en catTipoPersona.', 'CATALOGO_INEXISTENTE')], $registro);
        }

        if ($tipoPersona === 1 && trim((string) ($registro['nombre'] ?? '')) === '') {
            return $this->resultadoError([$this->errorCampo('nombre', 'El nombre es obligatorio para persona física.', 'CAMPO_REQUERIDO')], $registro);
        }

        if ($tipoPersona === 2 && trim((string) ($registro['razonSocial'] ?? '')) === '') {
            return $this->resultadoError([$this->errorCampo('razonSocial', 'La razón social es obligatoria para persona moral.', 'CAMPO_REQUERIDO')], $registro);
        }

        $nacionalidad = $this->catalogos->nacionalidad($registro['IDNacionalidad'] ?? null);
        if ($nacionalidad === null) {
            return $this->resultadoError([$this->errorCampo('IDNacionalidad', 'La nacionalidad no existe en catNacionalidad.', 'CATALOGO_INEXISTENTE')], $registro);
        }

        $idEstadoNacimiento = null;
        if (isset($registro['IDEstadoNacimiento']) && trim((string) $registro['IDEstadoNacimiento']) !== '') {
            $idEstadoNacimiento = $this->catalogos->estado($registro['IDEstadoNacimiento']);
            if ($idEstadoNacimiento === null) {
                return $this->resultadoError([$this->errorCampo('IDEstadoNacimiento', 'El estado de nacimiento no existe en catEstados.', 'CATALOGO_INEXISTENTE')], $registro);
            }
        }

        $idOcupacionGiro = null;
        if (isset($registro['IDOcupacionGiro']) && trim((string) $registro['IDOcupacionGiro']) !== '') {
            $idOcupacionGiro = $this->catalogos->ocupacion($registro['IDOcupacionGiro']);
            if ($idOcupacionGiro === null) {
                return $this->resultadoError([$this->errorCampo('IDOcupacionGiro', 'La ocupación/giro no existe en catOcupacionesGiros.', 'CATALOGO_INEXISTENTE')], $registro);
            }
        }

        $domicilios = $this->normalizarDomicilios($registro['domicilios'] ?? []);
        if (isset($domicilios['error'])) {
            return $this->resultadoError([$domicilios['error']], $registro);
        }
        $domicilios = $domicilios['domicilios'];

        $cliente = $this->resolverCliente($idExterno, $rfc, $registro);
        if (isset($cliente['error'])) {
            return $this->resultadoError([$cliente['error']], $registro);
        }

        /** @var TbClientes|null $cliente */
        $cliente = $cliente['cliente'];

        if ($cliente !== null && $cliente->TipoPersona !== TbClientes::TIPO_CLIENTE) {
            return $this->resultadoError([
                $this->errorCampo('id_externo', 'El identificador corresponde a un agente o colaborador; este endpoint solo sincroniza clientes.', 'TIPO_PERSONA_NO_PERMITIDO'),
            ], $registro);
        }

        if ($cliente !== null && (int) $cliente->IDTipoPersona !== $tipoPersona) {
            return $this->resultadoError([
                $this->errorCampo('IDTipoPersona', 'El tipo de persona no puede cambiar para un cliente existente.', 'CLIENTE_INMUTABLE'),
            ], $registro);
        }

        if ($cliente !== null && $rfc !== 'XAXX010101000' && strcasecmp(trim((string) $cliente->RFC), $rfc) !== 0) {
            return $this->resultadoError([
                $this->errorCampo('RFC', 'El RFC no puede cambiar para un cliente existente.', 'CLIENTE_INMUTABLE'),
            ], $registro);
        }

        if ($cliente !== null && ($contexto['modo'] ?? 'upsert') === 'insert_only') {
            $this->registrarMapeoCliente($cliente, $idExterno, $contexto['lote']->id ?? null);

            return $this->resultadoOk('omitido', (int) $cliente->IDCliente, [[
                'field' => 'id_externo',
                'message' => 'El cliente ya existe; se omitió el registro.',
                'code' => 'DUPLICADO_OMITIDO',
            ]]);
        }

        $datosBase = [
            'RFC' => $rfc,
            'Nombre' => $this->limpiar($registro['nombre'] ?? null),
            'ApellidoPaterno' => $this->limpiar($registro['apellidoPaterno'] ?? null),
            'ApellidoMaterno' => $this->limpiar($registro['apellidoMaterno'] ?? null),
            'RazonSocial' => $this->limpiar($registro['razonSocial'] ?? null),
            'IDTipoPersona' => $tipoPersona,
            'CURP' => $this->limpiarMayusculas($registro['CURP'] ?? null),
            'IDOcupacionGiro' => $idOcupacionGiro,
            'FechaNacimiento' => $this->limpiar($registro['fechaNacimiento'] ?? null),
            'FechaConstitucion' => $this->limpiar($registro['fechaConstitucion'] ?? null),
            'FolioMercantil' => $this->limpiar($registro['folioMercantil'] ?? null),
            'IDNacionalidad' => $nacionalidad,
            'IDEstadoNacimiento' => $idEstadoNacimiento === null ? null : (string) $idEstadoNacimiento,
            'Preguntas' => $registro['Preguntas'] ?? null,
            'IngresosEstimados' => $this->decimalONull($registro['ingresosEstimados'] ?? null),
            'TipoPersona' => TbClientes::TIPO_CLIENTE,
            'ckAgente' => 0,
        ];

        if ($cliente === null) {
            $datosBase['Activo'] = array_key_exists('Activo', $registro) ? (bool) $registro['Activo'] : true;
            $datosBase['CoincideEnListasNegras'] = 0;
            $datosBase['EsPPEActivo'] = false;
            $datosBase['EsAltoRiesgo'] = false;

            $cliente = TbClientes::create($datosBase);
            $this->recordarCliente($cliente);
            $this->encolarDomicilios($cliente, $domicilios);
            $this->registrarMapeoCliente($cliente, $idExterno, $contexto['lote']->id ?? null);
            $accion = 'insertado';
        } else {
            $this->registrarLogCliente($cliente);
            $this->registrarLogDomicilios($cliente);

            foreach ($datosBase as $campo => $valor) {
                if (in_array($campo, ['RFC', 'IDTipoPersona', 'TipoPersona', 'ckAgente'], true)) {
                    continue;
                }

                if ($this->campoEnviado($registro, $campo)) {
                    $cliente->{$campo} = $valor;
                }
            }

            if (array_key_exists('Activo', $registro)) {
                $cliente->Activo = (bool) $registro['Activo'];
            }

            if (array_key_exists('domicilios', $registro)) {
                $cliente->domicilios()->delete();
                $this->encolarDomicilios($cliente, $domicilios);
            }

            $cliente->save();
            $this->recordarCliente($cliente);
            $this->registrarMapeoCliente($cliente, $idExterno, $contexto['lote']->id ?? null);
            $accion = 'actualizado';
        }

        if (! empty($contexto['evaluar_riesgo'])) {
            $this->flushDomicilios();
            $domiciliosAnalisis = $this->domiciliosParaAnalisis($cliente);
            app(RegistroPLDService::class)->analizarYRegistrar($cliente, $domiciliosAnalisis, 'Generado', 'SIT');
        }

        return $this->resultadoOk($accion, (int) $cliente->IDCliente);
    }

    public function finalizarLote(array $contexto, array $resultados): array
    {
        $this->flushPendientes();

        return ['warnings' => [], 'errors' => []];
    }

    /**
     * @return array<string, mixed>
     */
    private function reglas(): array
    {
        return [
            'id_externo' => 'required|string|max:255',
            'RFC' => 'required|string|max:20',
            'nombre' => 'nullable|string|max:255',
            'apellidoPaterno' => 'nullable|string|max:255',
            'apellidoMaterno' => 'nullable|string|max:255',
            'razonSocial' => 'nullable|string|max:255',
            'IDTipoPersona' => 'required',
            'CURP' => 'nullable|string|max:18',
            'IDOcupacionGiro' => 'nullable',
            'fechaNacimiento' => 'nullable|date',
            'fechaConstitucion' => 'nullable|date',
            'folioMercantil' => 'nullable|string|max:255',
            'IDNacionalidad' => 'required|string|max:10',
            'IDEstadoNacimiento' => 'nullable',
            'Preguntas' => 'nullable|string',
            'ingresosEstimados' => 'nullable|numeric|min:0',
            'Activo' => 'nullable|boolean',
            'domicilios' => 'required|array|min:1',
            'domicilios.*.calle' => 'required|string|max:255',
            'domicilios.*.noExterior' => 'nullable|string|max:255',
            'domicilios.*.noInterior' => 'nullable|string|max:255',
            'domicilios.*.colonia' => 'required|string|max:255',
            'domicilios.*.CP' => 'required|string|max:10',
            'domicilios.*.IDEstado' => 'required',
            'domicilios.*.municipio' => 'required|string|max:255',
            'domicilios.*.localidad' => 'nullable|string|max:255',
            'domicilios.*.telefono' => 'nullable|string|max:20',
        ];
    }

    /**
     * @return array{cliente:?TbClientes}|array{error:array}
     */
    private function resolverCliente(string $idExterno, string $rfc, array $registro): array
    {
        $ids = $this->clientesPorExterno[$idExterno] ?? [];

        if (count($ids) > 1) {
            return ['error' => $this->errorCampo(
                'id_externo',
                'El identificador externo apunta a más de un cliente de PLD. Requiere revisión manual.',
                'REFERENCIA_AMBIGUA'
            )];
        }

        if ($ids !== []) {
            $cliente = $this->clientesPorId[$ids[0]] ?? TbClientes::find($ids[0]);

            if (! $cliente) {
                return ['error' => $this->errorCampo('id_externo', 'El cliente mapeado ya no existe en PLD.', 'REFERENCIA_INEXISTENTE')];
            }

            return ['cliente' => $cliente];
        }

        $candidatos = collect($this->clientesPorRfc[mb_strtoupper($rfc)] ?? []);

        if ($rfc === 'XAXX010101000') {
            $nombre = mb_strtoupper(trim((string) ($registro['nombre'] ?? '')));
            $apellidoPaterno = mb_strtoupper(trim((string) ($registro['apellidoPaterno'] ?? '')));
            $apellidoMaterno = mb_strtoupper(trim((string) ($registro['apellidoMaterno'] ?? '')));

            $candidatos = $candidatos->filter(function (TbClientes $cliente) use ($nombre, $apellidoPaterno, $apellidoMaterno) {
                return mb_strtoupper(trim((string) $cliente->Nombre)) === $nombre
                    && mb_strtoupper(trim((string) $cliente->ApellidoPaterno)) === $apellidoPaterno
                    && mb_strtoupper(trim((string) $cliente->ApellidoMaterno)) === $apellidoMaterno;
            })->values();
        }

        if ($candidatos->count() > 1) {
            return ['error' => $this->errorCampo(
                'RFC',
                'Existe más de un cliente con el mismo RFC. Envíe un id_externo que ya esté mapeado o revise los datos en PLD.',
                'REFERENCIA_AMBIGUA'
            )];
        }

        return ['cliente' => $candidatos->first()];
    }

    /**
     * @return array{domicilios:array}|array{error:array}
     */
    private function normalizarDomicilios(array $domicilios): array
    {
        $resultado = [];

        foreach ($domicilios as $indice => $domicilio) {
            $idEstado = $this->catalogos->estado($domicilio['IDEstado'] ?? null);

            if ($idEstado === null) {
                return ['error' => $this->errorCampo(
                    "domicilios.{$indice}.IDEstado",
                    'El estado del domicilio no existe en catEstados.',
                    'CATALOGO_INEXISTENTE'
                )];
            }

            $resultado[] = [
                'Calle' => trim((string) ($domicilio['calle'] ?? '')),
                'NoExterior' => $this->limpiar($domicilio['noExterior'] ?? null),
                'NoInterior' => $this->limpiar($domicilio['noInterior'] ?? null),
                'Colonia' => trim((string) ($domicilio['colonia'] ?? '')),
                'CP' => trim((string) ($domicilio['CP'] ?? '')),
                'IDEstado' => (string) $idEstado,
                'Municipio' => trim((string) ($domicilio['municipio'] ?? '')),
                'Localidad' => $this->limpiar($domicilio['localidad'] ?? null),
                'Telefono' => $this->limpiar($domicilio['telefono'] ?? null),
            ];
        }

        return ['domicilios' => $resultado];
    }

    private function encolarDomicilios(TbClientes $cliente, array $domicilios): void
    {
        $ahora = now();

        foreach ($domicilios as $domicilio) {
            $this->domiciliosPendientes[] = array_merge($domicilio, [
                'IDCliente' => $cliente->IDCliente,
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    private function flushPendientes(): void
    {
        $this->flushDomicilios();
        $this->flushMapeos();
    }

    private function flushDomicilios(): void
    {
        if ($this->domiciliosPendientes === []) {
            return;
        }

        $filas = $this->domiciliosPendientes;
        $this->domiciliosPendientes = [];

        DB::table('tbClientesDomicilio')->insert($filas);
    }

    private function flushMapeos(): void
    {
        if ($this->mapeosPendientes === []) {
            return;
        }

        $filas = $this->mapeosPendientes;
        $this->mapeosPendientes = [];

        DB::table('catIDClientesSistema')->insert($filas);
    }

    private function registrarMapeoCliente(TbClientes $cliente, string $idExterno, ?int $loteId): void
    {
        $idsistema = (int) config('sit_sync.idsistema', 1);
        $ids = $this->clientesPorExterno[$idExterno] ?? [];

        if ($ids !== []) {
            if (! in_array((int) $cliente->IDCliente, $ids, true)) {
                throw new \RuntimeException('El identificador externo ya está ligado a otro cliente de PLD.');
            }

            return;
        }

        $ahora = now();

        $this->clientesPorExterno[$idExterno][] = (int) $cliente->IDCliente;
        $this->mapeosPendientes[] = [
            'IDOrigenSistema' => $this->siguienteIdOrigenSistema(),
            'IDCliente' => $cliente->IDCliente,
            'IDSistema' => $idsistema,
            'NCliente' => $idExterno,
            'created_at' => $ahora,
            'updated_at' => $ahora,
        ];
    }

    private function recordarCliente(TbClientes $cliente): void
    {
        $this->clientesPorId[(int) $cliente->IDCliente] = $cliente;

        $rfc = mb_strtoupper(trim((string) $cliente->RFC));

        if ($rfc !== '') {
            $this->clientesPorRfc[$rfc][(int) $cliente->IDCliente] = $cliente;
        }
    }

    private function siguienteIdOrigenSistema(): int
    {
        if ($this->nextIdOrigenSistema === null) {
            $maximo = (int) CatIDClientesSistema::query()->lockForUpdate()->max('IDOrigenSistema');
            $this->nextIdOrigenSistema = $maximo + 1;
        }

        return $this->nextIdOrigenSistema++;
    }

    private function registrarLogCliente(TbClientes $cliente): void
    {
        $tipoPersonaLog = CatTipoPersona::query()
            ->where('IDTipoPersona', $cliente->IDTipoPersona)
            ->exists()
            ? $cliente->IDTipoPersona
            : null;

        LogClientes::create([
            'IDCliente' => $cliente->IDCliente,
            'RfcAnterior' => $cliente->RFC,
            'Nombre' => $cliente->Nombre,
            'ApellidoPaterno' => $cliente->ApellidoPaterno,
            'ApellidoMaterno' => $cliente->ApellidoMaterno,
            'RazonSocial' => $cliente->RazonSocial,
            'IDTipoPersona' => $tipoPersonaLog,
            'CURP' => $cliente->CURP,
            'IDOcupacionGiro' => $cliente->IDOcupacionGiro,
            'FechaNacimiento' => $cliente->FechaNacimiento,
            'FechaConstitucion' => $cliente->FechaConstitucion,
            'FolioMercantil' => $cliente->FolioMercantil,
            'CoincideEnListasNegras' => $cliente->CoincideEnListasNegras,
            'EsPPEActivo' => $cliente->EsPPEActivo,
            'EsAltoRiesgo' => $cliente->EsAltoRiesgo,
            'IDNacionalidad' => $cliente->IDNacionalidad,
            'IDEstadoNacimiento' => $cliente->IDEstadoNacimiento,
            'Activo' => $cliente->Activo,
            'TimeStampLog' => now(),
        ]);
    }

    private function registrarLogDomicilios(TbClientes $cliente): void
    {
        $domicilios = TbClientesDomicilio::query()
            ->where('IDCliente', $cliente->IDCliente)
            ->get();

        if ($domicilios->isEmpty()) {
            return;
        }

        $siguiente = (int) LogClientesDomicilio::query()->lockForUpdate()->max('IDLogDomicilio') + 1;

        foreach ($domicilios as $domicilio) {
            LogClientesDomicilio::create([
                'IDLogDomicilio' => $siguiente++,
                'IDDomicilio' => $domicilio->IDDomicilio,
                'IDCliente' => $domicilio->IDCliente,
                'Calle' => $domicilio->Calle,
                'NoExterior' => $domicilio->NoExterior,
                'NoInterior' => $domicilio->NoInterior,
                'Colonia' => $domicilio->Colonia,
                'CP' => $domicilio->CP,
                'IDEstado' => $domicilio->IDEstado,
                'Municipio' => $domicilio->Municipio,
                'Localidad' => $domicilio->Localidad,
                'Telefono' => $domicilio->Telefono,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    private function domiciliosParaAnalisis(TbClientes $cliente): array
    {
        return TbClientesDomicilio::query()
            ->where('IDCliente', $cliente->IDCliente)
            ->get()
            ->map(fn (TbClientesDomicilio $domicilio) => [
                'IDEstado' => $domicilio->IDEstado,
                'Calle' => $domicilio->Calle,
                'Colonia' => $domicilio->Colonia,
                'Municipio' => $domicilio->Municipio,
                'Localidad' => $domicilio->Localidad,
                'CP' => $domicilio->CP,
            ])
            ->all();
    }

    private function campoEnviado(array $registro, string $campo): bool
    {
        return match ($campo) {
            'Nombre' => array_key_exists('nombre', $registro),
            'ApellidoPaterno' => array_key_exists('apellidoPaterno', $registro),
            'ApellidoMaterno' => array_key_exists('apellidoMaterno', $registro),
            'RazonSocial' => array_key_exists('razonSocial', $registro),
            'CURP' => array_key_exists('CURP', $registro),
            'IDOcupacionGiro' => array_key_exists('IDOcupacionGiro', $registro),
            'FechaNacimiento' => array_key_exists('fechaNacimiento', $registro),
            'FechaConstitucion' => array_key_exists('fechaConstitucion', $registro),
            'FolioMercantil' => array_key_exists('folioMercantil', $registro),
            'IDNacionalidad' => array_key_exists('IDNacionalidad', $registro),
            'IDEstadoNacimiento' => array_key_exists('IDEstadoNacimiento', $registro),
            'Preguntas' => array_key_exists('Preguntas', $registro),
            'IngresosEstimados' => array_key_exists('ingresosEstimados', $registro),
            default => false,
        };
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

    private function decimalONull($valor): ?float
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        return (float) $valor;
    }
}
