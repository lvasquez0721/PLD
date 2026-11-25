<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class GenerarSiniestrosEbr extends Command
{
    protected $signature = 'ebr:generar-siniestros
        {anio=2026 : Año del ejercicio}
        {--minimo=50 : Número mínimo de siniestros a generar}
        {--salida= : Ruta del CSV de salida}';

    protected $description = 'Genera un CSV de siniestros a partir de las pólizas locales del año indicado.';

    /** @var array<string, float> */
    private array $tiposCambio = [];

    public function handle(): int
    {
        $anio = (int) $this->argument('anio');
        $minimo = max(1, (int) $this->option('minimo'));
        $salida = (string) ($this->option('salida') ?: base_path("ebr/csvs/siniestros_{$anio}.csv"));

        $domicilio = DB::table('tbClientesDomicilio as d')
            ->select('d.IDCliente', 'd.IDEstado')
            ->whereNotNull('d.IDEstado')
            ->whereRaw('d.IDDomicilio = (select min(d2.IDDomicilio) from tbClientesDomicilio d2 where d2.IDCliente = d.IDCliente)');

        $operaciones = DB::table('tbOperaciones as o')
            ->join('tbClientes as c', 'c.IDCliente', '=', 'o.IDCliente')
            ->leftJoin('catTipoPersona as tp', 'tp.IDTipoPersona', '=', 'c.IDTipoPersona')
            ->leftJoin('catOcupacionesGiros as og', 'og.IDOcupacionGiro', '=', 'c.IDOcupacionGiro')
            ->leftJoinSub($domicilio, 'dom', 'dom.IDCliente', '=', 'c.IDCliente')
            ->leftJoin('catEstados as e', 'e.IDEstado', '=', 'dom.IDEstado')
            ->leftJoin('catMonedas as m', 'm.IDMoneda', '=', 'o.IDMoneda')
            ->whereBetween('o.FechaEmision', ["{$anio}-01-01", "{$anio}-12-31"])
            ->where('o.PrimaTotal', '>', 0)
            ->select([
                'o.IDOperacion',
                'o.FolioPoliza',
                'o.FechaEmision',
                'o.PrimaTotal',
                'o.IDMoneda',
                'o.NombreAgente',
                'o.APaternoAgente',
                'o.AMaternoAgente',
                'o.RazonSocialAgente',
                'c.IDCliente',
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
                'o.IDMoneda as moneda_id',
            ])
            ->orderBy('o.IDOperacion')
            ->get();

        if ($operaciones->isEmpty()) {
            $this->error("No hay operaciones con PrimaTotal > 0 en {$anio}.");

            return self::FAILURE;
        }

        $headers = config('ebr.csv.siniestros.headers', []);
        $filas = [];
        $numero = 1;

        foreach ($operaciones as $operacion) {
            $filas[] = $this->fila($operacion, $anio, $numero++, 0);
        }

        $indice = 0;
        while (count($filas) < $minimo) {
            $operacion = $operaciones[$indice % $operaciones->count()];
            $filas[] = $this->fila($operacion, $anio, $numero++, $indice + 1);
            $indice++;
        }

        File::ensureDirectoryExists(dirname($salida));

        $file = fopen($salida, 'w');
        fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));
        fputcsv($file, $headers);
        foreach ($filas as $fila) {
            fputcsv($file, array_map(fn ($header) => $fila[$header] ?? '', $headers));
        }
        fclose($file);

        $this->info('CSV generado: '.$salida);
        $this->line('Siniestros: '.count($filas).' | Pólizas base: '.$operaciones->count());

        return self::SUCCESS;
    }

    /**
     * @return array<string, mixed>
     */
    private function fila(object $operacion, int $anio, int $numero, int $repeticion): array
    {
        $emision = Carbon::parse($operacion->FechaEmision);
        $finAnio = Carbon::create($anio, 12, 31)->endOfDay();
        $hoy = Carbon::now()->endOfDay();
        $limite = $finAnio->lt($hoy) ? $finAnio : $hoy;

        $fechaPago = $emision->copy()->addDays(20 + (($operacion->IDOperacion * 7 + $repeticion * 11) % 90));
        if ($fechaPago->gt($limite)) {
            $fechaPago = $limite->copy()->subDays(1 + ($repeticion % 5));
        }
        if ($fechaPago->lt($emision)) {
            $fechaPago = $emision->copy();
        }

        $moneda = $this->moneda($operacion->moneda_nombre ?? null, $operacion->moneda_id ?? null);
        $factor = 0.08 + ((($operacion->IDOperacion * 13 + $repeticion * 17) % 25) / 100);
        $monto = max(100, round((float) $operacion->PrimaTotal * $factor, 2));

        $tipoPersona = $this->tipoPersona($operacion);
        $edad = '';
        if ($tipoPersona === 'Persona Física' && ! empty($operacion->FechaNacimiento)) {
            $edad = (string) round(Carbon::parse($operacion->FechaNacimiento)->diffInYears($finAnio), 2);
        }

        $antiguedadEmpresa = '';
        if ($tipoPersona === 'Persona Moral' && ! empty($operacion->FechaConstitucion)) {
            $antiguedadEmpresa = (string) round(Carbon::parse($operacion->FechaConstitucion)->diffInYears($finAnio), 2);
        }

        $agente = $this->agente($operacion);

        return [
            'no_siniestro' => sprintf('SIN-%d-%06d', $anio, $numero),
            'no_poliza' => trim((string) $operacion->FolioPoliza),
            'no_cliente' => trim((string) $operacion->IDCliente),
            'fecha_pago' => $fechaPago->format('Y-m-d'),
            'monto_pagado' => number_format($monto, 2, '.', ''),
            'moneda' => $moneda,
            'tipo_cambio' => number_format($this->tipoCambio($moneda, $fechaPago), 6, '.', ''),
            'num_operaciones_salida' => 1,
            'estado' => trim((string) ($operacion->estado ?? '')) ?: 'Nacional',
            'producto' => 'Elemental',
            'grupo_producto' => 'Otro',
            'canal' => $agente === null ? 'Interno' : 'Agente',
            'tipo_persona' => $tipoPersona,
            'edad' => $edad,
            'antiguedad_relacion_anios' => '',
            'antiguedad_empresa_anios' => $antiguedadEmpresa,
            'ocupacion_giro' => trim((string) ($operacion->ocupacion_giro ?? '')),
            'categoria_pld' => $this->categoriaPld($operacion),
            'agente' => $agente ?? '0-Agente Directo',
            'pais_nacionalidad' => 'México',
            'estado_operacion' => trim((string) ($operacion->estado ?? '')) ?: 'Nacional',
        ];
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

    private function tipoCambio(string $moneda, Carbon $fecha): float
    {
        if ($moneda !== 'USD') {
            return 1.0;
        }

        $clave = $fecha->toDateString();
        if (array_key_exists($clave, $this->tiposCambio)) {
            return $this->tiposCambio[$clave];
        }

        $tipoCambio = DB::table('catTipoCambio')
            ->where('Fecha', '<=', $clave)
            ->orderByDesc('Fecha')
            ->value('DOFDolar');

        return $this->tiposCambio[$clave] = $tipoCambio !== null && (float) $tipoCambio > 0
            ? (float) $tipoCambio
            : 18.0;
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
