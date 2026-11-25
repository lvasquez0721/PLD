<?php

namespace App\Services\Sit;

use App\Models\CatFormaPagos;
use App\Models\CatMonedas;
use App\Models\CatTipoPago;
use App\Models\Clientes\CatEstados;
use App\Models\Clientes\CatNacionalidad;
use App\Models\Clientes\CatOcupacionesGiros;
use Illuminate\Support\Str;

/**
 * Resuelve valores de catálogos de PLD aceptando el ID o una representación
 * legible (clave o nombre). No modifica catálogos ni datos existentes.
 */
class CatalogoResolver
{
    private ?array $estados = null;

    private ?array $nacionalidades = null;

    private ?array $ocupaciones = null;

    private ?array $monedas = null;

    private ?array $formasPago = null;

    private ?array $tiposPago = null;

    public function estado($valor): ?int
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $this->cargarEstados();
        $raw = trim((string) $valor);

        if (is_numeric($raw) && isset($this->estados[(int) $raw])) {
            return (int) $raw;
        }

        $normalizado = $this->normalizar($raw);

        foreach ($this->estados as $id => $estado) {
            if ($this->normalizar((string) ($estado['CveEntidad'] ?? '')) === $normalizado
                || $this->normalizar((string) ($estado['Estado'] ?? '')) === $normalizado) {
                return (int) $id;
            }
        }

        return null;
    }

    public function nacionalidad($valor): ?string
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $this->cargarNacionalidades();
        $raw = trim((string) $valor);
        $upper = mb_strtoupper($raw);

        if (isset($this->nacionalidades[$upper])) {
            return $upper;
        }

        $normalizado = $this->normalizar($raw);

        foreach ($this->nacionalidades as $id => $nacionalidad) {
            if ($this->normalizar((string) $nacionalidad) === $normalizado) {
                return (string) $id;
            }
        }

        return null;
    }

    public function ocupacion($valor): ?int
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $this->cargarOcupaciones();
        $raw = trim((string) $valor);

        if (is_numeric($raw) && isset($this->ocupaciones['id'][(int) $raw])) {
            return (int) $raw;
        }

        $upper = mb_strtoupper($raw);
        if (isset($this->ocupaciones['cve'][$upper])) {
            return (int) $this->ocupaciones['cve'][$upper];
        }

        $normalizado = $this->normalizar($raw);
        if (isset($this->ocupaciones['nombre'][$normalizado])) {
            return (int) $this->ocupaciones['nombre'][$normalizado];
        }

        return null;
    }

    public function moneda($valor): ?string
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $this->cargarMonedas();
        $raw = trim((string) $valor);
        $upper = mb_strtoupper($raw);

        if (isset($this->monedas['id'][$upper])) {
            return $upper;
        }

        $normalizado = $this->normalizar($raw);
        if (isset($this->monedas['nombre'][$normalizado])) {
            return $this->monedas['nombre'][$normalizado];
        }

        return null;
    }

    public function formaPago($valor): ?int
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $this->cargarFormasPago();
        $raw = trim((string) $valor);

        if (is_numeric($raw) && isset($this->formasPago['id'][(int) $raw])) {
            return (int) $raw;
        }

        $normalizado = $this->normalizar($raw);
        if (isset($this->formasPago['nombre'][$normalizado])) {
            return (int) $this->formasPago['nombre'][$normalizado];
        }

        return null;
    }

    public function tipoPago($valor): ?int
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $this->cargarTiposPago();
        $raw = trim((string) $valor);

        if (is_numeric($raw) && isset($this->tiposPago['id'][(int) $raw])) {
            return (int) $raw;
        }

        $normalizado = $this->normalizar($raw);
        if (isset($this->tiposPago['nombre'][$normalizado])) {
            return (int) $this->tiposPago['nombre'][$normalizado];
        }

        return null;
    }

    public function tipoPersona($valor): ?int
    {
        if ($valor === null || trim((string) $valor) === '') {
            return null;
        }

        $raw = trim((string) $valor);
        if (is_numeric($raw) && in_array((int) $raw, [1, 2], true)) {
            return (int) $raw;
        }

        $normalizado = $this->normalizar($raw);

        return match (true) {
            str_contains($normalizado, 'fisica') => 1,
            str_contains($normalizado, 'moral') => 2,
            default => null,
        };
    }

    public function nombreFormaPago(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return CatFormaPagos::where('IDFormaPago', $id)->value('FormaPago');
    }

    public function nombreMoneda(?string $id): ?string
    {
        if ($id === null || $id === '') {
            return null;
        }

        return CatMonedas::where('IDMoneda', $id)->value('Moneda');
    }

    public function nombreEstado(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return CatEstados::where('IDEstado', $id)->value('Estado');
    }

    private function cargarEstados(): void
    {
        if ($this->estados !== null) {
            return;
        }

        $this->estados = CatEstados::query()
            ->get(['IDEstado', 'CveEntidad', 'Estado'])
            ->keyBy('IDEstado')
            ->map(fn ($e) => $e->toArray())
            ->all();
    }

    private function cargarNacionalidades(): void
    {
        if ($this->nacionalidades !== null) {
            return;
        }

        $this->nacionalidades = CatNacionalidad::query()
            ->pluck('Nacionalidad', 'IDNacionalidad')
            ->map(fn ($n) => (string) $n)
            ->all();
    }

    private function cargarOcupaciones(): void
    {
        if ($this->ocupaciones !== null) {
            return;
        }

        $this->ocupaciones = ['id' => [], 'cve' => [], 'nombre' => []];

        foreach (CatOcupacionesGiros::query()->get(['IDOcupacionGiro', 'CVE_GIRO', 'OcupacionGiro']) as $ocupacion) {
            $id = (int) $ocupacion->IDOcupacionGiro;
            $this->ocupaciones['id'][$id] = true;

            $cve = mb_strtoupper(trim((string) $ocupacion->CVE_GIRO));
            if ($cve !== '') {
                $this->ocupaciones['cve'][$cve] = $id;
            }

            $nombre = $this->normalizar((string) $ocupacion->OcupacionGiro);
            if ($nombre !== '') {
                $this->ocupaciones['nombre'][$nombre] = $id;
            }
        }
    }

    private function cargarMonedas(): void
    {
        if ($this->monedas !== null) {
            return;
        }

        $this->monedas = ['id' => [], 'nombre' => []];

        foreach (CatMonedas::query()->get(['IDMoneda', 'Moneda']) as $moneda) {
            $id = mb_strtoupper(trim((string) $moneda->IDMoneda));
            $this->monedas['id'][$id] = true;

            $nombre = $this->normalizar((string) $moneda->Moneda);
            if ($nombre !== '') {
                $this->monedas['nombre'][$nombre] = $id;
            }
        }
    }

    private function cargarFormasPago(): void
    {
        if ($this->formasPago !== null) {
            return;
        }

        $this->formasPago = ['id' => [], 'nombre' => []];

        foreach (CatFormaPagos::query()->get(['IDFormaPago', 'FormaPago']) as $forma) {
            $id = (int) $forma->IDFormaPago;
            $this->formasPago['id'][$id] = true;

            $nombre = $this->normalizar((string) $forma->FormaPago);
            if ($nombre !== '') {
                $this->formasPago['nombre'][$nombre] = $id;
            }
        }
    }

    private function cargarTiposPago(): void
    {
        if ($this->tiposPago !== null) {
            return;
        }

        $this->tiposPago = ['id' => [], 'nombre' => []];

        foreach (CatTipoPago::query()->get(['IDTipoPago', 'TipoPago']) as $tipo) {
            $id = (int) $tipo->IDTipoPago;
            $this->tiposPago['id'][$id] = true;

            $nombre = $this->normalizar((string) $tipo->TipoPago);
            if ($nombre !== '') {
                $this->tiposPago['nombre'][$nombre] = $id;
            }
        }
    }

    private function normalizar(string $valor): string
    {
        return mb_strtolower(Str::ascii(trim($valor)));
    }
}
