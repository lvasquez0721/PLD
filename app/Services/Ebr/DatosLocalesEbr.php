<?php

namespace App\Services\Ebr;

use App\Models\Ebr\EbrEjercicio;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Extrae los insumos de clientes/pólizas y alertas desde la base de datos
 * local, con la misma estructura que espera el importador CSV del EBR.
 */
class DatosLocalesEbr
{
    /**
     * Conteo de registros locales disponibles para el periodo del ejercicio.
     *
     * @return array{operaciones:int, alertas:int}
     */
    public function resumen(EbrEjercicio $ejercicio): array
    {
        [$inicio, $fin] = $this->periodo($ejercicio);

        return [
            'operaciones' => DB::table('tbOperaciones')
                ->whereBetween('FechaEmision', [$inicio, $fin])
                ->count(),
            'alertas' => DB::table('tbAlertas')
                ->whereBetween('FechaDeteccion', [$inicio, $fin])
                ->count(),
        ];
    }

    /**
     * Operaciones del periodo convertidas a filas tipo CSV de clientes.
     *
     * @return array<int, array<string, mixed>>
     */
    public function clientes(EbrEjercicio $ejercicio): array
    {
        [$inicio, $fin] = $this->periodo($ejercicio);

        $domicilio = DB::table('tbClientesDomicilio as d')
            ->select('d.IDCliente', 'd.IDEstado')
            ->whereNotNull('d.IDEstado')
            ->whereRaw('d.IDDomicilio = (select min(d2.IDDomicilio) from tbClientesDomicilio d2 where d2.IDCliente = d.IDCliente)');

        $pagos = DB::table('tbOperacionesPagos')
            ->select('folioPoliza', DB::raw('COUNT(*) as total'))
            ->whereNotNull('folioPoliza')
            ->groupBy('folioPoliza');

        $consulta = DB::table('tbOperaciones as o')
            ->leftJoin('tbClientes as c', 'c.IDCliente', '=', 'o.IDCliente')
            ->leftJoin('catTipoPersona as tp', 'tp.IDTipoPersona', '=', 'c.IDTipoPersona')
            ->leftJoin('catOcupacionesGiros as og', 'og.IDOcupacionGiro', '=', 'c.IDOcupacionGiro')
            ->leftJoinSub($domicilio, 'dom', 'dom.IDCliente', '=', 'c.IDCliente')
            ->leftJoin('catEstados as e', 'e.IDEstado', '=', 'dom.IDEstado')
            ->leftJoin('catMonedas as m', 'm.IDMoneda', '=', 'o.IDMoneda')
            ->leftJoinSub($pagos, 'pagos', 'pagos.folioPoliza', '=', 'o.FolioPoliza')
            ->whereBetween('o.FechaEmision', [$inicio, $fin])
            ->select([
                'o.IDOperacion',
                'o.FolioPoliza',
                'o.FolioEndoso',
                'o.IDCliente',
                'o.PrimaTotal',
                'o.FechaEmision',
                'o.NombreAgente',
                'o.APaternoAgente',
                'o.AMaternoAgente',
                'o.RazonSocialAgente',
                'c.RFC',
                'c.CURP',
                'c.Nombre',
                'c.ApellidoPaterno',
                'c.ApellidoMaterno',
                'c.RazonSocial',
                'c.FechaNacimiento',
                'c.FechaConstitucion',
                'c.CoincideEnListasNegras',
                'c.EsPPEActivo',
                'tp.TipoPersona as tipo_persona_catalogo',
                'og.OcupacionGiro as ocupacion_giro',
                'e.Estado as estado',
                'm.Moneda as moneda_nombre',
                'o.IDMoneda',
                'pagos.total as num_pagos',
                DB::raw('(select min(o2.FechaEmision) from tbOperaciones o2 where o2.IDCliente = o.IDCliente) as fecha_primera_relacion'),
            ])
            ->orderBy('o.IDOperacion');

        $filas = [];

        $consulta->chunk(1000, function ($operaciones) use (&$filas) {
            foreach ($operaciones as $operacion) {
                $moneda = $this->moneda($operacion->moneda_nombre ?? null, $operacion->IDMoneda ?? null);
                $agente = $this->agente($operacion);
                $nombreCliente = $this->nombreCliente($operacion);

                $filas[] = [
                    'no_poliza' => trim((string) ($operacion->FolioPoliza ?? '')),
                    'id_operacion' => trim((string) ($operacion->IDOperacion ?? '')),
                    'folio_endoso' => trim((string) ($operacion->FolioEndoso ?? '')),
                    'tipo_movimiento' => trim((string) ($operacion->FolioEndoso ?? '')) !== '' ? 'Endoso' : 'Emisión',
                    'no_cliente' => trim((string) ($operacion->IDCliente ?? '')),
                    'nombre_cliente' => $nombreCliente,
                    'tipo_persona' => $this->tipoPersona($operacion),
                    'rfc' => trim((string) ($operacion->RFC ?? '')),
                    'curp' => trim((string) ($operacion->CURP ?? '')),
                    'fecha_nacimiento' => $operacion->FechaNacimiento,
                    'fecha_constitucion' => $operacion->FechaConstitucion,
                    'fecha_primera_relacion' => $operacion->fecha_primera_relacion,
                    'edad' => null,
                    'antiguedad_empresa_anios' => null,
                    'antiguedad_relacion_anios' => null,
                    'ocupacion_giro' => trim((string) ($operacion->ocupacion_giro ?? '')),
                    'estado' => trim((string) ($operacion->estado ?? '')),
                    'pais_nacionalidad' => 'México',
                    'pais_operacion' => 'México',
                    'categoria_pld' => $this->categoriaPld($operacion),
                    'canal' => $agente === null ? 'Interno' : 'Agente',
                    'agente' => $agente ?? '0-Agente Directo',
                    'ramo' => null,
                    'producto' => null,
                    'grupo_producto' => 'Otro',
                    'prima_total' => (string) ($operacion->PrimaTotal ?? ''),
                    'moneda' => $moneda,
                    'tipo_cambio' => (string) $this->tipoCambio($moneda, $operacion->FechaEmision),
                    'fecha_emision' => (string) ($operacion->FechaEmision ?? ''),
                    'num_operaciones_entrada' => max(1, (int) ($operacion->num_pagos ?? 0)),
                    '__linea' => count($filas) + 1,
                ];
            }
        });

        return $filas;
    }

    /**
     * Alertas del periodo convertidas a filas tipo CSV de alertas.
     *
     * @return array<int, array<string, mixed>>
     */
    public function alertas(EbrEjercicio $ejercicio): array
    {
        [$inicio, $fin] = $this->periodo($ejercicio);

        $pagosPoliza = DB::table('tbOperacionesPagos')
            ->select('folioPoliza', DB::raw('COUNT(*) as total'))
            ->whereNotNull('folioPoliza')
            ->groupBy('folioPoliza');

        $consulta = DB::table('tbAlertas as a')
            ->leftJoin('catMonedas as m', 'm.IDMoneda', '=', 'a.IDMoneda')
            ->leftJoinSub($pagosPoliza, 'pp', 'pp.folioPoliza', '=', 'a.Poliza')
            ->whereBetween('a.FechaDeteccion', [$inicio, $fin])
            ->select([
                'a.IDRegistroAlerta',
                'a.Patron',
                'a.IDCliente',
                'a.Poliza',
                'a.IDOperacion',
                'a.FechaDeteccion',
                'a.MontoOperacion',
                'a.InstrumentoMonetario',
                'a.Agente',
                'a.Estatus',
                'a.Descripcion',
                'a.Razones',
                'm.Moneda as moneda_nombre',
                'a.IDMoneda',
                'pp.total as num_pagos',
            ])
            ->orderBy('a.IDRegistroAlerta');

        $filas = [];
        $procedentes = array_map(
            fn ($estatus) => $this->normalizar((string) $estatus),
            config('ebr.transacciones.estatus_procedentes', [])
        );

        $consulta->chunk(1000, function ($alertas) use (&$filas, $procedentes) {
            foreach ($alertas as $alerta) {
                $moneda = $this->moneda($alerta->moneda_nombre ?? null, $alerta->IDMoneda ?? null);
                $estatus = trim((string) ($alerta->Estatus ?? ''));

                $filas[] = [
                    'patron' => trim((string) ($alerta->Patron ?? '')),
                    'no_cliente' => trim((string) ($alerta->IDCliente ?? '')),
                    'no_poliza' => trim((string) ($alerta->Poliza ?? '')),
                    'id_operacion' => trim((string) ($alerta->IDOperacion ?? '')),
                    'fecha_deteccion' => (string) ($alerta->FechaDeteccion ?? ''),
                    'monto' => (string) ($alerta->MontoOperacion ?? ''),
                    'moneda' => $moneda,
                    'tipo_cambio' => (string) $this->tipoCambio($moneda, $alerta->FechaDeteccion),
                    'instrumento_monetario' => trim((string) ($alerta->InstrumentoMonetario ?? '')),
                    'agente' => trim((string) ($alerta->Agente ?? '')),
                    'estatus' => $estatus,
                    'procedio' => in_array($this->normalizar($estatus), $procedentes, true) ? 'Sí' : 'No',
                    'num_operaciones' => max(1, (int) ($alerta->num_pagos ?? 0)),
                    'descripcion' => trim((string) ($alerta->Descripcion ?? '')),
                    'razones' => trim((string) ($alerta->Razones ?? '')),
                    '__linea' => count($filas) + 1,
                ];
            }
        });

        return $filas;
    }

    /**
     * @return array{0:string, 1:string}
     */
    private function periodo(EbrEjercicio $ejercicio): array
    {
        return [
            Carbon::parse($ejercicio->fecha_inicio)->startOfDay()->toDateString(),
            Carbon::parse($ejercicio->fecha_fin)->endOfDay()->toDateString(),
        ];
    }

    private function nombreCliente(object $operacion): string
    {
        $razon = trim((string) ($operacion->RazonSocial ?? ''));
        if ($razon !== '') {
            return $razon;
        }

        return trim(implode(' ', array_filter([
            trim((string) ($operacion->Nombre ?? '')),
            trim((string) ($operacion->ApellidoPaterno ?? '')),
            trim((string) ($operacion->ApellidoMaterno ?? '')),
        ])));
    }

    private function tipoPersona(object $operacion): string
    {
        $catalogo = $this->normalizar((string) ($operacion->tipo_persona_catalogo ?? ''));

        if (str_contains($catalogo, 'fisica')) {
            return 'Persona Física';
        }
        if (str_contains($catalogo, 'moral') || str_contains($catalogo, 'fideicomiso')) {
            return 'Persona Moral';
        }

        if (trim((string) ($operacion->CURP ?? '')) !== '') {
            return 'Persona Física';
        }

        $rfc = trim((string) ($operacion->RFC ?? ''));
        if (strlen($rfc) === 12) {
            return 'Persona Moral';
        }
        if (strlen($rfc) === 13) {
            return 'Persona Física';
        }

        if (! empty($operacion->FechaConstitucion) && empty($operacion->FechaNacimiento)) {
            return 'Persona Moral';
        }

        return 'Persona Física';
    }

    private function categoriaPld(object $operacion): string
    {
        if ((int) ($operacion->CoincideEnListasNegras ?? 0) > 0) {
            return 'Personas bloqueadas';
        }
        if (! empty($operacion->EsPPEActivo)) {
            return 'PEP nacional';
        }

        return 'Sin coincidencia en listas';
    }

    private function agente(object $operacion): ?string
    {
        $razon = trim((string) ($operacion->RazonSocialAgente ?? ''));
        if ($razon !== '') {
            return $razon;
        }

        $nombre = trim(implode(' ', array_filter([
            trim((string) ($operacion->NombreAgente ?? '')),
            trim((string) ($operacion->APaternoAgente ?? '')),
            trim((string) ($operacion->AMaternoAgente ?? '')),
        ])));

        return $nombre !== '' ? $nombre : null;
    }

    private function moneda(?string $nombre, ?string $id): string
    {
        $id = mb_strtoupper(trim((string) ($id ?? '')), 'UTF-8');
        $texto = $this->normalizar((string) ($nombre ?? ''));

        if ($id === 'USD' || str_contains($texto, 'dolar')) {
            return 'USD';
        }

        if ($id === 'MXN' || $texto === '' || str_contains($texto, 'peso')) {
            return 'MXN';
        }

        return $id !== '' ? substr($id, 0, 10) : 'MXN';
    }

    private function tipoCambio(string $moneda, mixed $fecha): float
    {
        if ($moneda !== 'USD') {
            return 1.0;
        }

        $fecha = Carbon::parse($fecha)->toDateString();

        try {
            if (! Schema::hasTable('catTipoCambio')) {
                return 1.0;
            }

            $tipoCambio = DB::table('catTipoCambio')
                ->where('Fecha', '<=', $fecha)
                ->orderByDesc('Fecha')
                ->value('DOFDolar');
        } catch (\Throwable) {
            return 1.0;
        }

        return $tipoCambio !== null && (float) $tipoCambio > 0
            ? (float) $tipoCambio
            : 1.0;
    }

    private function normalizar(string $texto): string
    {
        $texto = trim($texto);
        $texto = mb_strtolower($texto, 'UTF-8');
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        $resultado = preg_replace('/\s+/', ' ', $texto);

        return $resultado === null ? '' : $resultado;
    }
}
