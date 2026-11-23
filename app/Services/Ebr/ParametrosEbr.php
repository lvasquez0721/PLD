<?php

namespace App\Services\Ebr;

use App\Models\Ebr\EbrEjercicio;
use App\Models\Ebr\EbrParametro;
use Illuminate\Support\Arr;

class ParametrosEbr
{
    public const CATEGORIAS = [
        'resumen' => 'Resumen',
        'productos' => 'Productos y Servicios',
        'clientes' => 'Clientes',
        'paises' => 'Países y Áreas Geográficas',
        'canales' => 'Canales de Envío y Distribución',
        'transacciones' => 'Transacciones',
        'mitigantes' => 'Mitigantes',
        'institucion' => 'Institución',
    ];

    /**
     * Valores editables de la metodología, copiados de config/ebr.php.
     * La lista se guarda completa para que el snapshot sea autocontenido.
     */
    public function desdeConfig(): array
    {
        $config = config('ebr');

        return [
            'version_metodologia' => $config['version_metodologia'] ?? '2025',
            'escala' => $config['escala'] ?? [],
            'niveles_efectividad' => $config['niveles_efectividad'] ?? [],
            'institucion' => $config['institucion'] ?? [],
            'productos' => $config['productos'] ?? [],
            'clientes' => $config['clientes'] ?? [],
            'geografia' => $config['geografia'] ?? [],
            'canales' => $config['canales'] ?? [],
            'transacciones' => $config['transacciones'] ?? [],
            'mitigantes' => $config['mitigantes'] ?? [],
            'categorias_pld' => $config['categorias_pld'] ?? [],
        ];
    }

    public function activo(): EbrParametro
    {
        $activo = EbrParametro::query()
            ->where('activo', true)
            ->orderByDesc('vigente_desde')
            ->orderByDesc('id')
            ->first();

        if ($activo) {
            return $activo;
        }

        $version = (string) (config('ebr.version_metodologia') ?? '2025').'.1';

        $parametro = EbrParametro::firstOrCreate(
            ['version' => $version],
            [
                'nombre' => "Metodología EBR {$version}",
                'activo' => true,
                'vigente_desde' => now()->toDateString(),
                'valores' => $this->desdeConfig(),
            ]
        );

        if (! $parametro->activo) {
            $parametro->update(['activo' => true]);
        }

        return $parametro;
    }

    public function resolver(EbrEjercicio $ejercicio): array
    {
        if (is_array($ejercicio->parametros) && $ejercicio->parametros !== []) {
            return $ejercicio->parametros;
        }

        $parametros = $this->activo()->valores ?? $this->desdeConfig();

        // Compatibilidad con ejercicios creados antes de existir el snapshot.
        if (is_array($ejercicio->mitigantes) && $ejercicio->mitigantes !== []) {
            $parametros['mitigantes'] = $ejercicio->mitigantes;
        }

        return $parametros;
    }

    public function fusionar(array $parametros): array
    {
        return self::fusionarConfig(config('ebr'), $parametros);
    }

    /**
     * Fusiona respetando listas: si el override trae una lista, reemplaza la lista completa.
     */
    public static function fusionarConfig(array $base, array $override): array
    {
        foreach ($override as $clave => $valor) {
            if (
                is_array($valor)
                && isset($base[$clave])
                && is_array($base[$clave])
                && ! array_is_list($valor)
                && ! array_is_list($base[$clave])
            ) {
                $base[$clave] = self::fusionarConfig($base[$clave], $valor);

                continue;
            }

            $base[$clave] = $valor;
        }

        return $base;
    }

    /**
     * @return array<int, string> Errores encontrados.
     */
    public function validar(array $valores): array
    {
        $errores = [];

        if (! is_array($valores['institucion']['pesos'] ?? null)) {
            $errores[] = 'Faltan los pesos institucionales.';
        } else {
            foreach (['productos', 'clientes', 'geografia', 'canales', 'transacciones'] as $clave) {
                $this->validarPorcentaje($valores['institucion']['pesos'][$clave] ?? null, "Peso institucional {$clave}", $errores);
            }
        }

        foreach (['productos', 'canales'] as $elemento) {
            $this->validarOffset($valores[$elemento]['offset'] ?? null, "Offset {$elemento}", $errores);
        }

        $this->validarOffset($valores['clientes']['pf']['offset'] ?? null, 'Offset clientes PF', $errores);
        $this->validarOffset($valores['clientes']['pm']['offset'] ?? null, 'Offset clientes PM', $errores);

        foreach (['productos', 'canales'] as $elemento) {
            foreach (($valores[$elemento]['indicadores'] ?? []) as $indicador) {
                $this->validarPorcentaje($indicador['peso'] ?? null, "Peso {$elemento}.{$indicador['codigo']}", $errores);
            }
        }

        foreach (['pf', 'pm'] as $tipo) {
            foreach (($valores['clientes'][$tipo]['indicadores'] ?? []) as $indicador) {
                $this->validarPorcentaje($indicador['peso'] ?? null, "Peso clientes.{$tipo}.{$indicador['codigo']}", $errores);
                foreach (($indicador['escala'] ?? []) as $indice => $puntaje) {
                    $this->validarPuntaje($puntaje, "Escala clientes.{$tipo}.{$indicador['codigo']}[{$indice}]", $errores);
                }
            }
        }

        foreach (($valores['geografia']['estados']['indicadores'] ?? []) as $indicador) {
            $this->validarPorcentaje($indicador['peso'] ?? null, "Peso geografía.{$indicador['codigo']}", $errores);
        }

        foreach (($valores['transacciones']['indicadores'] ?? []) as $indicador) {
            $this->validarPuntaje($indicador['puntaje'] ?? null, "Puntaje transacciones.{$indicador['codigo']}", $errores);
        }

        $this->validarPorcentaje($valores['transacciones']['denominador_alertas'] ?? null, 'Denominador de alertas', $errores);

        if (($valores['transacciones']['denominador_alertas'] ?? 0) <= 0) {
            $errores[] = 'El denominador de alertas debe ser mayor que cero.';
        }

        foreach (($valores['niveles_efectividad'] ?? []) as $nivel => $efectividad) {
            $this->validarPorcentaje($efectividad, "Nivel de efectividad {$nivel}", $errores);
        }

        foreach (($valores['escala'] ?? []) as $nivel => $puntaje) {
            $this->validarPuntaje($puntaje, "Escala {$nivel}", $errores);
        }

        $catalogo = collect(config('ebr.mitigantes'))->keyBy('id');
        if (count($valores['mitigantes'] ?? []) !== $catalogo->count()) {
            $errores[] = 'La lista de mitigantes no corresponde al catálogo de la metodología.';
        } else {
            $ids = [];
            foreach ($valores['mitigantes'] as $mitigante) {
                $id = (int) ($mitigante['id'] ?? 0);
                $ids[] = $id;
                $base = $catalogo->get($id);

                if (! $base) {
                    $errores[] = "El mitigante {$id} no existe en el catálogo.";

                    continue;
                }

                if (($mitigante['scope'] ?? null) !== $base['scope']) {
                    $errores[] = "El alcance del mitigante {$id} no puede modificarse.";
                }

                if (($mitigante['nombre'] ?? null) !== $base['nombre']) {
                    $errores[] = "El nombre del mitigante {$id} no puede modificarse.";
                }

                $this->validarPorcentaje($mitigante['max'] ?? null, "Máximo del mitigante {$id}", $errores);

                if (! array_key_exists($mitigante['nivel'] ?? '', $valores['niveles_efectividad'] ?? [])) {
                    $errores[] = "El nivel de efectividad del mitigante {$id} no es válido.";
                }
            }

            if (collect($ids)->duplicates()->isNotEmpty()) {
                $errores[] = 'No se permiten mitigantes duplicados.';
            }
        }

        foreach (($valores['categorias_pld'] ?? []) as $categoria => $puntaje) {
            $this->validarPuntaje($puntaje, "Categoría PLD {$categoria}", $errores);
        }

        return array_values(array_unique($errores));
    }

    /**
     * Advertencias que no impiden guardar (pesos que no suman 1, etc.).
     *
     * @return array<int, string>
     */
    public function advertencias(array $valores): array
    {
        $advertencias = [];

        $pesos = $valores['institucion']['pesos'] ?? [];
        if ($pesos !== []) {
            $suma = array_sum(array_map('floatval', $pesos));
            if (abs($suma - 1.0) > 0.0001) {
                $advertencias[] = 'Los pesos institucionales suman '.number_format($suma, 4).' y deberían sumar 1.0000.';
            }
        }

        $mitigantes = $valores['mitigantes'] ?? [];
        $niveles = $valores['niveles_efectividad'] ?? [];
        $totalEntidad = 0.0;
        foreach ($mitigantes as $mitigante) {
            if (($mitigante['scope'] ?? '') !== 'entidad') {
                continue;
            }
            $efectividad = (float) ($niveles[$mitigante['nivel'] ?? ''] ?? 0);
            $totalEntidad += (float) ($mitigante['max'] ?? 0) * $efectividad;
        }

        if ($mitigantes !== [] && abs($totalEntidad - 0.35) > 0.0001) {
            $advertencias[] = 'El total de mitigantes de entidad es '.number_format($totalEntidad * 100, 2).'% y el valor de referencia 2025 es 35.00%.';
        }

        return $advertencias;
    }

    public function huella(array $parametros, array $datos): string
    {
        return hash('sha256', json_encode([
            'parametros' => Arr::sortRecursive($parametros),
            'datos' => Arr::sortRecursive($datos),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private function validarPorcentaje(mixed $valor, string $campo, array &$errores): void
    {
        if (! is_numeric($valor)) {
            $errores[] = "{$campo} debe ser numérico.";

            return;
        }

        $numero = (float) $valor;
        if ($numero < 0 || $numero > 1) {
            $errores[] = "{$campo} debe estar entre 0 y 1 (0% y 100%).";
        }
    }

    private function validarOffset(mixed $valor, string $campo, array &$errores): void
    {
        if (! is_numeric($valor)) {
            $errores[] = "{$campo} debe ser numérico.";

            return;
        }

        $numero = (float) $valor;
        if ($numero < 0 || $numero > 5) {
            $errores[] = "{$campo} debe estar entre 0 y 5.";
        }
    }

    private function validarPuntaje(mixed $valor, string $campo, array &$errores): void
    {
        if (! is_numeric($valor)) {
            $errores[] = "{$campo} debe ser numérico.";

            return;
        }

        $numero = (float) $valor;
        if ($numero < 0 || $numero > 5) {
            $errores[] = "{$campo} debe estar entre 0 y 5.";
        }
    }
}
