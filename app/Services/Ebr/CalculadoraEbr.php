<?php

namespace App\Services\Ebr;

use App\Models\Ebr\EbrCatActividad;
use App\Models\Ebr\EbrCatEstado;
use App\Models\Ebr\EbrCatPais;
use App\Models\Ebr\EbrCatProducto;
use App\Models\Ebr\EbrEjercicio;
use Carbon\Carbon;

class CalculadoraEbr
{
    private array $config;

    private array $advertencias = [];

    private array $estados = [];

    private array $productos = [];

    private array $actividades = [];

    private array $paises = [];

    private Carbon $fechaCorte;

    private array $parametros = [];

    private ?TrazaEbr $traza = null;

    public function __construct()
    {
        $this->config = config('ebr');
    }

    public function calcular(EbrEjercicio $ejercicio, ?array $resultadoAnterior = null, ?array $parametros = null): array
    {
        $parametrosEbr = app(ParametrosEbr::class);
        $this->parametros = $parametros ?? $ejercicio->parametros ?? $parametrosEbr->resolver($ejercicio);
        $this->config = ParametrosEbr::fusionarConfig(config('ebr'), $this->parametros);
        $this->traza = new TrazaEbr($ejercicio, $this->parametros);

        $this->advertencias = [];

        if ($ejercicio->fecha_inicio && $ejercicio->fecha_fin) {
            $inicio = $ejercicio->fecha_inicio->copy()->startOfDay();
            $fin = $ejercicio->fecha_fin->copy()->startOfDay();

            if (! $inicio->isSameDay($inicio->copy()->startOfYear())
                || ! $fin->isSameDay($fin->copy()->endOfYear()->startOfDay())) {
                $this->advertencia('El periodo del ejercicio no cubre doce meses completos; el informe anual requiere información del 1 de enero al 31 de diciembre.');
            }
        }

        $this->fechaCorte = $ejercicio->fecha_fin
            ? Carbon::parse($ejercicio->fecha_fin)->endOfDay()
            : Carbon::create((int) $ejercicio->anio, 12, 31)->endOfDay();
        $this->cargarCatalogos();

        $polizas = $ejercicio->polizas()->get()->map(fn ($p) => $p->toArray())->all();
        $siniestrosImportados = $ejercicio->siniestros()->get()->map(fn ($s) => $s->toArray())->all();
        $alertasImportadas = $ejercicio->alertas()->get()->map(fn ($a) => $a->toArray())->all();

        $incluidas = array_values(array_filter($polizas, fn (array $p) => ! (bool) ($p['excluida'] ?? false)));
        $siniestros = array_values(array_filter(
            array_map(fn (array $s) => $this->enriquecerSiniestro($s, $incluidas), $siniestrosImportados),
            fn (array $s) => (bool) ($s['__incluida'] ?? false)
        ));
        $alertas = array_values(array_filter(
            array_map(fn (array $a) => $this->vincularAlerta($this->normalizarAlerta($a), $incluidas), $alertasImportadas),
            fn (array $a) => (bool) ($a['__vinculada'] ?? false)
        ));

        $mitigantes = $this->normalizarMitigantes($ejercicio->mitigantes);
        if (count($incluidas) === 0) {
            $this->advertencia('No se encontraron pólizas con FechaEmision dentro del periodo del ejercicio; no es posible calcular el EBR.');
        }
        if (count($siniestrosImportados) === 0) {
            $this->advertencia('No se importaron siniestros; las operaciones de salida se calcularon en cero.');
        } elseif (count($siniestros) < count($siniestrosImportados)) {
            $excluidos = count($siniestrosImportados) - count($siniestros);
            $this->advertencia("{$excluidos} siniestro(s) no tienen una póliza con operación en el periodo; no se incluyeron.");
        }
        if (count($alertasImportadas) === 0) {
            $this->advertencia('No se importaron alertas; el elemento Transacciones se calculó en cero.');
        } elseif (count($alertas) < count($alertasImportadas)) {
            $excluidas = count($alertasImportadas) - count($alertas);
            $this->advertencia("{$excluidas} alerta(s) no están vinculadas a una póliza o cliente del periodo; no se incluyeron.");
        }

        $alertasProcedentes = array_values(array_filter($alertas, fn ($a) => (bool) ($a['procedio'] ?? false)));
        if (count($alertas) > 0 && count($alertasProcedentes) === 0) {
            $this->advertencia('No hay alertas procedentes vinculadas al periodo; el elemento Transacciones se calculó en cero.');
        }

        $periodoInicio = $ejercicio->fecha_inicio
            ? Carbon::parse($ejercicio->fecha_inicio)->startOfDay()
            : Carbon::create((int) $ejercicio->anio, 1, 1)->startOfDay();
        $periodoFin = $ejercicio->fecha_fin
            ? Carbon::parse($ejercicio->fecha_fin)->endOfDay()
            : Carbon::create((int) $ejercicio->anio, 12, 31)->endOfDay();
        $enPeriodo = function (array $alerta) use ($periodoInicio, $periodoFin): bool {
            if (empty($alerta['fecha_deteccion'])) {
                return false;
            }

            try {
                $fecha = Carbon::parse($alerta['fecha_deteccion']);

                return $fecha->gte($periodoInicio) && $fecha->lte($periodoFin);
            } catch (\Throwable) {
                return false;
            }
        };

        $alertasPeriodo = array_values(array_filter($alertasImportadas, $enPeriodo));
        $alertasProcedentesPeriodo = array_values(array_filter($alertasPeriodo, fn ($a) => (bool) ($a['procedio'] ?? false)));
        $indicadorRelevante = collect($this->config['transacciones']['indicadores'])->firstWhere('codigo', '5.4');
        $patronesRelevantes = $indicadorRelevante['patrones'] ?? ['Monto', 'Acumulado Efectivo'];
        $patronesRelevantes = array_map(fn ($p) => $this->normalizar($p), $patronesRelevantes);
        $alertasRelevantesPeriodo = array_values(array_filter(
            $alertasProcedentesPeriodo,
            fn ($a) => in_array($this->normalizar($a['patron'] ?? ''), $patronesRelevantes, true)
        ));
        $alertasRelevantes = array_values(array_filter(
            $alertasProcedentes,
            fn ($a) => in_array($this->normalizar($a['patron'] ?? ''), $patronesRelevantes, true)
        ));

        $productos = $this->calcularProductos($incluidas, $siniestros, $mitigantes);
        $clientes = $this->calcularClientes($incluidas, $siniestros, $mitigantes);
        $geografia = $this->calcularGeografia($incluidas, $siniestros, $mitigantes);
        $canales = $this->calcularCanales($incluidas, $siniestros, $mitigantes);
        $transacciones = $this->calcularTransacciones($incluidas, $alertas, $mitigantes);

        $institucion = $this->calcularInstitucion(compact('productos', 'clientes', 'geografia', 'canales', 'transacciones'), $mitigantes);
        $comparativo = $this->comparar($resultadoAnterior, compact('productos', 'clientes', 'geografia', 'canales', 'transacciones', 'institucion'));

        $resultados = [
            'anio' => (int) $ejercicio->anio,
            'periodo' => [
                'inicio' => $ejercicio->fecha_inicio?->format('Y-m-d'),
                'fin' => $ejercicio->fecha_fin?->format('Y-m-d'),
            ],
            'version_metodologia' => $ejercicio->version_metodologia,
            'resumen_datos' => [
                'polizas' => count($this->polizasUnicas($incluidas)),
                'clientes' => count($this->clientesUnicos($incluidas)),
                'operaciones_entrada' => array_sum(array_map(fn ($p) => (int) ($p['num_operaciones_entrada'] ?? 1), $incluidas)),
                'monto_entrada' => round(array_sum(array_map(fn ($p) => $this->montoMxn($p, 'prima_total'), $incluidas)), 2),
                'siniestros' => count($siniestros),
                'siniestros_importados' => count($siniestrosImportados),
                'operaciones_salida' => array_sum(array_map(fn ($s) => (int) ($s['num_operaciones_salida'] ?? 1), $siniestros)),
                'monto_salida' => round(array_sum(array_map(fn ($s) => $this->montoMxn($s, 'monto_pagado'), $siniestros)), 2),
                'alertas' => count($alertasPeriodo),
                'alertas_importadas' => count($alertasImportadas),
                'alertas_vinculadas' => count($alertas),
                'alertas_procedentes' => count($alertasProcedentesPeriodo),
                'alertas_procedentes_vinculadas' => count($alertasProcedentes),
                'alertas_relevantes' => count($alertasRelevantesPeriodo),
                'alertas_relevantes_vinculadas' => count($alertasRelevantes),
            ],
            'elementos' => [
                'productos' => $productos,
                'clientes' => $clientes,
                'geografia' => $geografia,
                'canales' => $canales,
                'transacciones' => $transacciones,
            ],
            'institucion' => $institucion,
            'comparativo' => $comparativo,
            'advertencias' => array_values(array_unique($this->advertencias)),
        ];

        $totales = [
            'anio' => (int) $ejercicio->anio,
            'inherente' => $institucion['inherente'],
            'residual' => $institucion['residual'],
            'residual_final' => $institucion['residual_final'],
            'nivel' => $institucion['nivel'],
        ];

        $this->construirTraza(
            $ejercicio,
            $incluidas,
            $siniestros,
            $alertas,
            $alertasPeriodo,
            $alertasProcedentes,
            $resultados,
            $mitigantes,
            $polizas,
            $siniestrosImportados,
            $alertasImportadas,
        );

        return [
            'resultados' => $resultados,
            'totales' => $totales,
            'advertencias' => $resultados['advertencias'],
            'traza' => $this->traza?->toArray(),
            'detalles' => $this->traza?->detalles() ?? [],
            'parametros' => $this->parametros,
        ];
    }

    private function calcularProductos(array $polizas, array $siniestros, array $mitigantes): array
    {
        $grupos = $this->config['productos']['grupos'];
        $base = [];
        foreach ($grupos as $grupo) {
            $base[$grupo] = ['polizas' => [], 'ops_in' => 0, 'ops_out' => 0, 'monto_in' => 0.0, 'monto_out' => 0.0];
        }

        $totalPolizas = count($this->polizasUnicas($polizas));
        $totalOpsIn = array_sum(array_map(fn ($p) => (int) ($p['num_operaciones_entrada'] ?? 1), $polizas));
        $totalMontoIn = array_sum(array_map(fn ($p) => $this->montoMxn($p, 'prima_total'), $polizas));
        $totalOpsOut = array_sum(array_map(fn ($s) => (int) ($s['num_operaciones_salida'] ?? 1), $siniestros));
        $totalMontoOut = array_sum(array_map(fn ($s) => $this->montoMxn($s, 'monto_pagado'), $siniestros));

        foreach ($polizas as $poliza) {
            $grupo = $this->grupoProducto($poliza);
            $base[$grupo]['polizas'][(string) ($poliza['no_poliza'] ?? '')] = true;
            $base[$grupo]['ops_in'] += (int) ($poliza['num_operaciones_entrada'] ?? 1);
            $base[$grupo]['monto_in'] += $this->montoMxn($poliza, 'prima_total');
        }
        foreach ($grupos as $grupo) {
            $base[$grupo]['contratos'] = count($base[$grupo]['polizas']);
            unset($base[$grupo]['polizas']);
        }

        foreach ($siniestros as $siniestro) {
            $grupo = $siniestro['grupo_producto'] ?? 'Otro';
            if (! isset($base[$grupo])) {
                $grupo = 'Otro';
            }
            $base[$grupo]['ops_out'] += (int) ($siniestro['num_operaciones_salida'] ?? 1);
            $base[$grupo]['monto_out'] += $this->montoMxn($siniestro, 'monto_pagado');
        }

        $totales = [
            'contratos' => $totalPolizas,
            'ops_in' => $totalOpsIn,
            'ops_out' => $totalOpsOut,
            'monto_in' => $totalMontoIn,
            'monto_out' => $totalMontoOut,
        ];

        $distribuciones = [];
        foreach ($grupos as $grupo) {
            foreach (array_keys($totales) as $metrica) {
                $distribuciones[$grupo][$metrica] = $this->dividir($base[$grupo][$metrica], $totales[$metrica]);
            }
        }

        $indicadores = $this->config['productos']['indicadores'];
        $puntajes = $this->config['productos']['puntajes'];
        $offset = (float) $this->config['productos']['offset'];
        $mitiganteIndicador = array_fill(0, count($indicadores), 0.0);
        $mitiganteIndicador[1] = $this->efectoMitigante($mitigantes, 'producto_1_2');

        $detalle = [];
        foreach ($grupos as $grupo) {
            $puntaje = $puntajes[$grupo] ?? $puntajes['Otro'];
            $inherente = 0.0;
            $residual = 0.0;
            foreach ($indicadores as $i => $indicador) {
                $valor = (float) ($puntaje[$i] ?? 0);
                $inherente += (float) $indicador['peso'] * $valor;
                $residual += (float) $indicador['peso'] * $valor * (1 - $mitiganteIndicador[$i]);
            }
            $inherente = $this->limitar5(max(0, $inherente - $offset));
            $residual = $this->limitar5(max(0, $residual - $offset));

            $detalle[$grupo] = [
                'grupo' => $grupo,
                'puntajes' => $puntaje,
                'inherente' => round($inherente, 6),
                'nivel' => $this->nivel($inherente),
                'residual' => round($residual, 6),
                'nivel_residual' => $this->nivel($residual),
                'distribuciones' => $distribuciones[$grupo],
            ];
        }

        $elementoInherente = 0.0;
        foreach (array_keys($totales) as $metrica) {
            $score = 0.0;
            foreach ($grupos as $grupo) {
                $score += $detalle[$grupo]['inherente'] * $distribuciones[$grupo][$metrica];
            }
            $elementoInherente = max($elementoInherente, $score);
        }

        $elementoResidual = 0.0;
        foreach (['ops_in', 'ops_out', 'monto_in', 'monto_out'] as $metrica) {
            $score = 0.0;
            foreach ($grupos as $grupo) {
                $score += $detalle[$grupo]['residual'] * $distribuciones[$grupo][$metrica];
            }
            $elementoResidual = max($elementoResidual, $score);
        }

        return [
            'elemento' => 'Productos y Servicios',
            'indicadores' => $indicadores,
            'detalle' => array_values($detalle),
            'totales' => $totales,
            'inherente' => round($elementoInherente, 6),
            'nivel' => $this->nivel($elementoInherente),
            'residual' => round($elementoResidual, 6),
            'nivel_residual' => $this->nivel($elementoResidual),
            'mitigante' => 0.0,
        ];
    }

    private function calcularClientes(array $polizas, array $siniestros, array $mitigantes): array
    {
        $porTipo = [];
        foreach (['Persona Física', 'Persona Moral'] as $tipo) {
            $porTipo[$tipo] = array_values(array_filter($polizas, fn ($p) => ($p['tipo_persona'] ?? '') === $tipo));
        }

        $siniestrosPorTipo = [];
        foreach (['Persona Física', 'Persona Moral'] as $tipo) {
            $siniestrosPorTipo[$tipo] = array_values(array_filter($siniestros, fn ($s) => ($s['tipo_persona'] ?? '') === $tipo));
        }

        $tipos = [
            'pf' => ['tipo' => 'Persona Física', 'config' => $this->config['clientes']['pf']],
            'pm' => ['tipo' => 'Persona Moral', 'config' => $this->config['clientes']['pm']],
        ];

        $resultadoTipos = [];
        foreach ($tipos as $clave => $tipoInfo) {
            $tipo = $tipoInfo['tipo'];
            $cfg = $tipoInfo['config'];
            $polizasTipo = $porTipo[$tipo];
            $siniestrosTipo = $siniestrosPorTipo[$tipo];

            $metricas = $this->metricasCliente($polizasTipo, $siniestrosTipo, $cfg);
            $indicadores = [];

            foreach ($cfg['indicadores'] as $indicador) {
                $buckets = $metricas['buckets'][$indicador['clave']] ?? [];
                $escala = $indicador['escala'];
                $scoresPorMetrica = [];
                foreach (array_keys($this->metricasClienteBase()) as $metrica) {
                    $score = 0.0;
                    foreach ($escala as $i => $valor) {
                        $score += (float) $valor * (float) ($buckets[$i][$metrica] ?? 0);
                    }
                    $scoresPorMetrica[$metrica] = $score;
                }

                $referencia = $cfg['referencia_metrica'] ?? $clave;
                if ($referencia !== $clave && isset($tipos[$referencia])) {
                    $refCfg = $tipos[$referencia]['config'];
                    $refMetricas = $this->metricasCliente($porTipo[$tipos[$referencia]['tipo']], $siniestrosPorTipo[$tipos[$referencia]['tipo']], $refCfg);
                    $refBuckets = $refMetricas['buckets'][$indicador['clave']] ?? [];
                    $refScores = [];
                    foreach (array_keys($this->metricasClienteBase()) as $metrica) {
                        $score = 0.0;
                        foreach ($escala as $i => $valor) {
                            $score += (float) $valor * (float) ($refBuckets[$i][$metrica] ?? 0);
                        }
                        $refScores[$metrica] = $score;
                    }
                    $metricaDominante = $this->metricaMayor($refScores);
                } else {
                    $metricaDominante = $this->metricaMayor($scoresPorMetrica);
                }

                $inherente = min(5, (float) ($scoresPorMetrica[$metricaDominante] ?? 0));
                $mitigante = $indicador['clave'] === 'actividad' ? $this->efectoMitigante($mitigantes, 'cliente_actividad') : 0.0;
                $residual = $inherente * (1 - $mitigante);
                $etiquetas = $cfg['etiquetas'][$indicador['clave']] ?? [];

                $indicadores[] = [
                    'clave' => $indicador['clave'],
                    'codigo' => $indicador['codigo'],
                    'nombre' => $indicador['nombre'],
                    'peso' => (float) $indicador['peso'],
                    'metrica_dominante' => $metricaDominante,
                    'inherente' => round($inherente, 6),
                    'nivel' => $this->nivel($inherente),
                    'mitigante' => $mitigante,
                    'residual' => round($residual, 6),
                    'nivel_residual' => $this->nivel($residual),
                    'buckets' => array_map(function ($bucket, $i) use ($etiquetas, $escala) {
                        return [
                            'etiqueta' => $etiquetas[$i] ?? ('Escala '.($i + 1)),
                            'puntaje' => (float) $escala[$i],
                            'distribuciones' => $bucket,
                        ];
                    }, $buckets, array_keys($buckets)),
                ];
            }

            $inherente = 0.0;
            $residual = 0.0;
            foreach ($indicadores as $indicador) {
                $inherente += $indicador['peso'] * $indicador['inherente'];
                $residual += $indicador['peso'] * $indicador['residual'];
            }
            $inherente = $this->limitar5(max(0, $inherente - (float) $cfg['offset']));
            $residual = $this->limitar5(max(0, $residual - (float) $cfg['offset']));

            $resultadoTipos[$clave] = [
                'tipo' => $tipo,
                'inherente' => round($inherente, 6),
                'nivel' => $this->nivel($inherente),
                'residual' => round($residual, 6),
                'nivel_residual' => $this->nivel($residual),
                'indicadores' => $indicadores,
                'metricas' => $metricas['totales'],
                'distribuciones_tipo' => [],
            ];
        }

        $totalesGlobales = [];
        foreach (array_keys($this->metricasClienteBase()) as $metrica) {
            $totalesGlobales[$metrica] = 0;
            foreach ($resultadoTipos as $tipo) {
                $totalesGlobales[$metrica] += (float) ($tipo['metricas'][$metrica] ?? 0);
            }
        }
        foreach ($resultadoTipos as $claveTipo => $tipo) {
            $distribuciones = [];
            foreach ($totalesGlobales as $metrica => $totalGlobal) {
                $distribuciones[$metrica] = $this->dividir((float) ($tipo['metricas'][$metrica] ?? 0), $totalGlobal);
            }
            $resultadoTipos[$claveTipo]['distribuciones_tipo'] = $distribuciones;
        }

        // El informe manual 2025 pondera el elemento con las distribuciones
        // PF/PM del libro 2024 (vínculo externo [2]Clientes).
        $historico = $this->config['clientes']['distribucion_tipo_2024'] ?? null;
        if ($this->fechaCorte->year === 2025 && is_array($historico)) {
            $indices = ['pf' => 0, 'pm' => 1];
            foreach ($resultadoTipos as $claveTipo => &$tipo) {
                $indice = $indices[$claveTipo] ?? null;
                if ($indice === null) {
                    continue;
                }
                foreach ($historico as $metrica => $participaciones) {
                    if (isset($participaciones[$indice])) {
                        $tipo['distribuciones_tipo'][$metrica] = (float) $participaciones[$indice];
                    }
                }
            }
            unset($tipo);
        }

        $metricasElemento = array_keys($this->metricasClienteBase());
        $inherenteElemento = 0.0;
        $residualElemento = 0.0;
        foreach ($metricasElemento as $metrica) {
            $scoreInh = 0.0;
            $scoreRes = 0.0;
            foreach ($resultadoTipos as $tipo) {
                $dist = $tipo['distribuciones_tipo'][$metrica] ?? 0;
                $scoreInh += $tipo['inherente'] * $dist;
                $scoreRes += $tipo['residual'] * $dist;
            }
            $inherenteElemento = max($inherenteElemento, $scoreInh);
            $residualElemento = max($residualElemento, $scoreRes);
        }
        $mitiganteElemento = $this->efectoMitigante($mitigantes, 'cliente_elemento');
        $residualElemento *= (1 - $mitiganteElemento);

        return [
            'elemento' => 'Clientes',
            'pf' => $resultadoTipos['pf'],
            'pm' => $resultadoTipos['pm'],
            'inherente' => round($inherenteElemento, 6),
            'nivel' => $this->nivel($inherenteElemento),
            'residual' => round($residualElemento, 6),
            'nivel_residual' => $this->nivel($residualElemento),
            'mitigante' => $mitiganteElemento,
        ];
    }

    private function calcularGeografia(array $polizas, array $siniestros, array $mitigantes): array
    {
        $paises = [];
        $estados = [];

        foreach ($polizas as $poliza) {
            $paisNombre = $this->paisNombre($poliza['pais_nacionalidad'] ?? 'México');
            if (! isset($paises[$paisNombre])) {
                $paises[$paisNombre] = [
                    'pais' => $paisNombre,
                    'score' => $this->scorePais($paisNombre),
                    'ops_in' => 0,
                    'ops_out' => 0,
                    'monto_in' => 0.0,
                    'monto_out' => 0.0,
                    'clientes' => [],
                ];
            }
            $paises[$paisNombre]['ops_in'] += (int) ($poliza['num_operaciones_entrada'] ?? 1);
            $paises[$paisNombre]['monto_in'] += $this->montoMxn($poliza, 'prima_total');
            $paises[$paisNombre]['clientes'][(string) ($poliza['no_cliente'] ?? $poliza['no_poliza'])] = true;

            $estado = $this->estadoNombre($poliza['estado_operacion'] ?? $poliza['estado'] ?? '');
            if (! isset($estados[$estado])) {
                $estados[$estado] = ['estado' => $estado, 'ops_in' => 0, 'ops_out' => 0, 'monto_in' => 0.0, 'monto_out' => 0.0, 'clientes' => []];
            }
            $estados[$estado]['ops_in'] += (int) ($poliza['num_operaciones_entrada'] ?? 1);
            $estados[$estado]['monto_in'] += $this->montoMxn($poliza, 'prima_total');
            $estados[$estado]['clientes'][(string) ($poliza['no_cliente'] ?? $poliza['no_poliza'])] = true;
        }

        foreach ($siniestros as $siniestro) {
            $paisNombre = $this->paisNombre($siniestro['pais_nacionalidad'] ?? 'México');
            if (! isset($paises[$paisNombre])) {
                $paises[$paisNombre] = [
                    'pais' => $paisNombre,
                    'score' => $this->scorePais($paisNombre),
                    'ops_in' => 0,
                    'ops_out' => 0,
                    'monto_in' => 0.0,
                    'monto_out' => 0.0,
                    'clientes' => [],
                ];
            }
            $paises[$paisNombre]['ops_out'] += (int) ($siniestro['num_operaciones_salida'] ?? 1);
            $paises[$paisNombre]['monto_out'] += $this->montoMxn($siniestro, 'monto_pagado');

            $estado = $this->estadoNombre($siniestro['estado'] ?? '');
            if (! isset($estados[$estado])) {
                $estados[$estado] = ['estado' => $estado, 'ops_in' => 0, 'ops_out' => 0, 'monto_in' => 0.0, 'monto_out' => 0.0, 'clientes' => []];
            }
            $estados[$estado]['ops_out'] += (int) ($siniestro['num_operaciones_salida'] ?? 1);
            $estados[$estado]['monto_out'] += $this->montoMxn($siniestro, 'monto_pagado');
        }

        foreach ($paises as $nombre => $data) {
            $paises[$nombre]['clientes'] = count($data['clientes']);
        }

        $totalOpsIn = array_sum(array_column($paises, 'ops_in'));
        $totalOpsOut = array_sum(array_column($paises, 'ops_out'));
        $totalMontoIn = array_sum(array_column($paises, 'monto_in'));
        $totalMontoOut = array_sum(array_column($paises, 'monto_out'));
        $totalClientes = count($this->clientesUnicos($polizas));

        $distribucionesPais = [];
        foreach ($paises as $nombre => $data) {
            $distribucionesPais[$nombre] = [
                'ops_in' => $this->dividir($data['ops_in'], $totalOpsIn),
                'ops_out' => $this->dividir($data['ops_out'], $totalOpsOut),
                'monto_in' => $this->dividir($data['monto_in'], $totalMontoIn),
                'monto_out' => $this->dividir($data['monto_out'], $totalMontoOut),
                'clientes' => $this->dividir($data['clientes'], $totalClientes),
            ];
        }

        $detallePaises = [];
        foreach ($paises as $nombre => $data) {
            $detallePaises[$nombre] = [
                'pais' => $nombre,
                'score' => $data['score'],
                'ops_in' => $data['ops_in'],
                'ops_out' => $data['ops_out'],
                'monto_in' => round($data['monto_in'], 2),
                'monto_out' => round($data['monto_out'], 2),
                'clientes' => $data['clientes'],
                'inherente' => round($data['score'], 6),
                'nivel' => $this->nivel($data['score']),
                'residual' => round($data['score'], 6),
                'nivel_residual' => $this->nivel($data['score']),
                'distribuciones' => $distribucionesPais[$nombre],
            ];
        }

        $elementoPaisInh = 0.0;
        foreach (['ops_out', 'monto_in', 'monto_out', 'clientes'] as $metrica) {
            $score = 0.0;
            foreach ($paises as $nombre => $data) {
                $score += $data['score'] * ($distribucionesPais[$nombre][$metrica] ?? 0);
            }
            $elementoPaisInh = max($elementoPaisInh, $score);
        }
        $elementoPaisRes = $this->limitar5($elementoPaisInh);

        $totalOpsInEstados = array_sum(array_map(fn ($e) => $e['ops_in'], $estados));
        $totalOpsOutEstados = array_sum(array_map(fn ($e) => $e['ops_out'], $estados));
        $totalMontoInEstados = array_sum(array_map(fn ($e) => $e['monto_in'], $estados));
        $totalMontoOutEstados = array_sum(array_map(fn ($e) => $e['monto_out'], $estados));

        $indicadoresEstado = $this->config['geografia']['estados']['indicadores'];
        $detalleEstados = [];
        $estadosSinCatalogo = [];
        foreach ($estados as $estado => $data) {
            $catalogo = $this->estados[$estado] ?? $this->estados['Nacional'] ?? null;
            if (! isset($this->estados[$estado]) && $estado !== 'Nacional' && ! in_array($estado, $estadosSinCatalogo, true)) {
                $estadosSinCatalogo[] = $estado;
            }
            $scorePaz = (float) ($catalogo['score_paz'] ?? 3);
            $scoreFrontera = (float) ($catalogo['score_frontera'] ?? 3);
            $inherente = $this->limitar5(($scorePaz * (float) $indicadoresEstado[0]['peso']) + ($scoreFrontera * (float) $indicadoresEstado[1]['peso']));
            $residual = $this->limitar5(($scorePaz * (float) $indicadoresEstado[0]['peso']) + ($scoreFrontera * (float) $indicadoresEstado[1]['peso']));
            $detalleEstados[$estado] = [
                'estado' => $estado,
                'score_paz' => $scorePaz,
                'score_frontera' => $scoreFrontera,
                'inherente' => round($inherente, 6),
                'nivel' => $this->nivel($inherente),
                'residual' => round($residual, 6),
                'nivel_residual' => $this->nivel($residual),
                'ops_in' => $data['ops_in'],
                'ops_out' => $data['ops_out'],
                'monto_in' => round($data['monto_in'], 2),
                'monto_out' => round($data['monto_out'], 2),
                'distribuciones' => [
                    'ops_in' => $this->dividir($data['ops_in'], $totalOpsInEstados),
                    'ops_out' => $this->dividir($data['ops_out'], $totalOpsOutEstados),
                    'monto_in' => $this->dividir($data['monto_in'], $totalMontoInEstados),
                    'monto_out' => $this->dividir($data['monto_out'], $totalMontoOutEstados),
                ],
            ];
        }

        foreach ($estadosSinCatalogo as $estadoSinCatalogo) {
            $this->advertencia("El estado {$estadoSinCatalogo} no está en el catálogo EBR; se usó el score Nacional (3.0).");
        }

        $elementoEstadosInh = 0.0;
        $elementoEstadosRes = 0.0;
        foreach (['ops_out', 'monto_in', 'monto_out', 'ops_in'] as $metrica) {
            $scoreInh = 0.0;
            $scoreRes = 0.0;
            foreach ($detalleEstados as $estado) {
                $scoreInh += $estado['inherente'] * ($estado['distribuciones'][$metrica] ?? 0);
                $scoreRes += $estado['residual'] * ($estado['distribuciones'][$metrica] ?? 0);
            }
            $elementoEstadosInh = max($elementoEstadosInh, $scoreInh);
            $elementoEstadosRes = max($elementoEstadosRes, $scoreRes);
        }

        $inherente = max($elementoPaisInh, $elementoEstadosInh);
        $residual = max($elementoPaisRes, $elementoEstadosRes);

        usort($detalleEstados, fn ($a, $b) => $b['inherente'] <=> $a['inherente']);
        usort($detallePaises, fn ($a, $b) => $b['score'] <=> $a['score']);

        $paisPrincipal = $detallePaises[0] ?? [
            'pais' => 'México',
            'score' => 3.0,
            'inherente' => 0.0,
            'nivel' => $this->nivel(0),
            'residual' => 0.0,
            'nivel_residual' => $this->nivel(0),
            'distribuciones' => [],
        ];
        $paisPrincipal['elemento_inherente'] = round($elementoPaisInh, 6);
        $paisPrincipal['elemento_residual'] = round($elementoPaisRes, 6);

        return [
            'elemento' => 'Países y Áreas Geográficas',
            'pais' => $paisPrincipal,
            'paises' => array_values($detallePaises),
            'estados' => array_values($detalleEstados),
            'elemento_pais_inherente' => round($elementoPaisInh, 6),
            'elemento_pais_residual' => round($elementoPaisRes, 6),
            'elemento_estados_inherente' => round($elementoEstadosInh, 6),
            'elemento_estados_residual' => round($elementoEstadosRes, 6),
            'inherente' => round($inherente, 6),
            'nivel' => $this->nivel($inherente),
            'residual' => round($residual, 6),
            'nivel_residual' => $this->nivel($residual),
            'mitigante' => 0.0,
        ];
    }

    private function paisNombre(?string $pais): string
    {
        $pais = trim((string) $pais);
        if ($pais === '') {
            return 'México';
        }
        foreach ($this->paises as $nombre => $data) {
            if ($this->normalizar($nombre) === $this->normalizar($pais)) {
                return $nombre;
            }
        }

        return $pais;
    }

    private function calcularCanales(array $polizas, array $siniestros, array $mitigantes): array
    {
        $grupos = $this->config['canales']['grupos'];
        $base = [];
        foreach ($grupos as $grupo) {
            $base[$grupo] = ['ops_in' => 0, 'ops_out' => 0, 'monto_in' => 0.0, 'monto_out' => 0.0];
        }

        foreach ($polizas as $poliza) {
            $canal = $this->canalNormalizado($poliza);
            $base[$canal]['ops_in'] += (int) ($poliza['num_operaciones_entrada'] ?? 1);
            $base[$canal]['monto_in'] += $this->montoMxn($poliza, 'prima_total');
        }
        foreach ($siniestros as $siniestro) {
            $canal = $this->canalNormalizado($siniestro);
            $base[$canal]['ops_out'] += (int) ($siniestro['num_operaciones_salida'] ?? 1);
            $base[$canal]['monto_out'] += $this->montoMxn($siniestro, 'monto_pagado');
        }

        $totales = [];
        foreach (['ops_in', 'ops_out', 'monto_in', 'monto_out'] as $metrica) {
            $totales[$metrica] = array_sum(array_map(fn ($g) => $g[$metrica], $base));
        }
        $distribuciones = [];
        foreach ($grupos as $grupo) {
            foreach ($totales as $metrica => $total) {
                $distribuciones[$grupo][$metrica] = $this->dividir($base[$grupo][$metrica], $total);
            }
        }

        $indicadores = $this->config['canales']['indicadores'];
        $puntajes = $this->config['canales']['puntajes'];
        $offset = (float) $this->config['canales']['offset'];
        $mitiganteIndicador = array_fill(0, count($indicadores), 0.0);
        $detalle = [];
        foreach ($grupos as $grupo) {
            $puntaje = $puntajes[$grupo] ?? $puntajes['Interno'];
            $inherente = 0.0;
            $residual = 0.0;
            foreach ($indicadores as $i => $indicador) {
                $valor = (float) ($puntaje[$i] ?? 0);
                $inherente += (float) $indicador['peso'] * $valor;
                $residual += (float) $indicador['peso'] * $valor * (1 - $mitiganteIndicador[$i]);
            }
            $inherente = $this->limitar5(max(0, $inherente - $offset));
            $residual = $this->limitar5(max(0, $residual - $offset));
            $detalle[$grupo] = [
                'grupo' => $grupo,
                'puntajes' => $puntaje,
                'inherente' => round($inherente, 6),
                'nivel' => $this->nivel($inherente),
                'residual' => round($residual, 6),
                'nivel_residual' => $this->nivel($residual),
                'distribuciones' => $distribuciones[$grupo],
            ];
        }

        $elementoInherente = 0.0;
        $elementoResidual = 0.0;
        foreach (['ops_in', 'ops_out', 'monto_in', 'monto_out'] as $metrica) {
            $scoreInh = 0.0;
            $scoreRes = 0.0;
            foreach ($grupos as $grupo) {
                $scoreInh += $detalle[$grupo]['inherente'] * $distribuciones[$grupo][$metrica];
                $scoreRes += $detalle[$grupo]['residual'] * $distribuciones[$grupo][$metrica];
            }
            $elementoInherente = max($elementoInherente, $scoreInh);
            $elementoResidual = max($elementoResidual, $scoreRes);
        }

        return [
            'elemento' => 'Canales de Envío y Distribución',
            'indicadores' => $indicadores,
            'detalle' => array_values($detalle),
            'totales' => $totales,
            'inherente' => round($elementoInherente, 6),
            'nivel' => $this->nivel($elementoInherente),
            'residual' => round($elementoResidual, 6),
            'nivel_residual' => $this->nivel($elementoResidual),
            'mitigante' => 0.0,
        ];
    }

    private function calcularTransacciones(array $polizas, array $alertas, array $mitigantes): array
    {
        $totalPolizas = count($this->polizasUnicas($polizas));
        $totalClientes = count($this->clientesUnicos($polizas));
        $totalOpsIn = array_sum(array_map(fn ($p) => (int) ($p['num_operaciones_entrada'] ?? 1), $polizas));
        $totalMontoIn = array_sum(array_map(fn ($p) => $this->montoMxn($p, 'prima_total'), $polizas));

        $procedentes = array_values(array_filter($alertas, fn ($a) => (bool) ($a['procedio'] ?? false)));
        $indicadores = [];
        $inherente = 0.0;
        $residual = 0.0;
        $alertasRelevantes = 0;

        foreach ($this->config['transacciones']['indicadores'] as $indicador) {
            $patrones = $indicador['patrones'] ?? [$indicador['patron'] ?? ''];
            $patronesNormalizados = array_map(fn ($p) => $this->normalizar($p), $patrones);
            $filtradas = array_values(array_filter(
                $procedentes,
                fn ($a) => in_array($this->normalizar($a['patron'] ?? ''), $patronesNormalizados, true)
            ));

            $alertasCount = count($filtradas);
            if (($indicador['codigo'] ?? '') === '5.4') {
                $alertasRelevantes = $alertasCount;
            }

            $contratos = [];
            $clientes = [];
            $operaciones = 0;
            $monto = 0.0;
            foreach ($filtradas as $alerta) {
                if (! empty($alerta['no_poliza'])) {
                    $contratos[(string) $alerta['no_poliza']] = true;
                }
                if (! empty($alerta['no_cliente'])) {
                    $clientes[(string) $alerta['no_cliente']] = true;
                }
                $operaciones += (int) ($alerta['num_operaciones'] ?? 1);
                $monto += $this->montoMxn($alerta, 'monto');
            }

            $contratosCount = count($contratos);
            $clientesCount = count($clientes);
            $operacionesCount = $operaciones;

            if (($this->config['transacciones']['conteo_entidades'] ?? 'distintos') === 'alertas') {
                $contratosCount = $alertasCount;
                $clientesCount = $alertasCount;
                $operacionesCount = $alertasCount;
            }

            $metricas = [
                'contratos' => $this->dividir($contratosCount, $totalPolizas),
                'clientes' => $this->dividir($clientesCount, $totalClientes),
                'operaciones' => $this->dividir($operacionesCount, $totalOpsIn),
                'monto' => $this->dividir($monto, $totalMontoIn),
            ];
            $impacto = min(1, max($metricas) / (float) $this->config['transacciones']['denominador_alertas']);
            $score = $this->limitar5((float) $indicador['puntaje'] * $impacto);
            $inherente += $score;
            $residual += $score;

            $indicadores[] = [
                'codigo' => $indicador['codigo'],
                'nombre' => $indicador['nombre'],
                'patron' => implode(' / ', $patrones),
                'patrones' => $patrones,
                'puntaje' => (float) $indicador['puntaje'],
                'alertas' => $alertasCount,
                'contratos' => $contratosCount,
                'clientes' => $clientesCount,
                'operaciones' => $operacionesCount,
                'monto' => round($monto, 2),
                'metricas' => $metricas,
                'impacto' => round($impacto, 6),
                'inherente' => round($score, 6),
                'nivel' => $this->nivel($score),
                'residual' => round($score, 6),
                'nivel_residual' => $this->nivel($score),
            ];
        }

        $inherente = $this->limitar5($inherente);
        $residual = $this->limitar5($residual);

        return [
            'elemento' => 'Transacciones',
            'indicadores' => $indicadores,
            'totales' => [
                'polizas' => $totalPolizas,
                'clientes' => $totalClientes,
                'operaciones_entrada' => $totalOpsIn,
                'monto_entrada' => round($totalMontoIn, 2),
                'alertas_procedentes' => count($procedentes),
                'alertas_relevantes' => $alertasRelevantes,
            ],
            'inherente' => round($inherente, 6),
            'nivel' => $this->nivel($inherente),
            'residual' => round($residual, 6),
            'nivel_residual' => $this->nivel($residual),
            'mitigante' => 0.0,
        ];
    }

    private function calcularInstitucion(array $elementos, array $mitigantes): array
    {
        $pesos = $this->config['institucion']['pesos'];
        $mapa = [
            'productos' => $elementos['productos'],
            'clientes' => $elementos['clientes'],
            'geografia' => $elementos['geografia'],
            'canales' => $elementos['canales'],
            'transacciones' => $elementos['transacciones'],
        ];

        $inherente = 0.0;
        $residual = 0.0;
        $detalle = [];
        foreach ($mapa as $clave => $elemento) {
            $peso = (float) ($pesos[$clave] ?? 0.2);
            $inherente += $peso * $elemento['inherente'];
            $residual += $peso * $elemento['residual'];
            $detalle[] = [
                'clave' => $clave,
                'elemento' => $elemento['elemento'],
                'peso' => $peso,
                'inherente' => $elemento['inherente'],
                'nivel' => $elemento['nivel'],
                'residual' => $elemento['residual'],
                'nivel_residual' => $elemento['nivel_residual'],
            ];
        }

        $mitiganteEntidad = $this->efectoMitigante($mitigantes, 'entidad');
        $residualFinal = max(0, $residual * (1 - $mitiganteEntidad));

        return [
            'elemento' => 'Institución',
            'detalle' => $detalle,
            'inherente' => round($inherente, 6),
            'nivel_inherente' => $this->nivel($inherente),
            'residual' => round($residual, 6),
            'nivel_residual' => $this->nivel($residual),
            'mitigante_entidad' => $mitiganteEntidad,
            'residual_final' => round($residualFinal, 6),
            'nivel' => $this->nivel($residualFinal),
        ];
    }

    private function comparar(?array $anterior, array $actual): ?array
    {
        if (! $anterior) {
            return null;
        }

        $comparativo = ['anio_anterior' => $anterior['anio'] ?? null, 'elementos' => []];
        $mapa = [
            'productos' => 'productos',
            'clientes' => 'clientes',
            'geografia' => 'geografia',
            'canales' => 'canales',
            'transacciones' => 'transacciones',
        ];
        foreach ($mapa as $clave => $llave) {
            $prev = $anterior['resultados']['elementos'][$llave] ?? null;
            if (! $prev) {
                continue;
            }
            $comparativo['elementos'][$clave] = [
                'inherente_anterior' => $prev['inherente'],
                'inherente_actual' => $actual[$llave]['inherente'],
                'variacion_inherente' => round($actual[$llave]['inherente'] - $prev['inherente'], 6),
                'residual_anterior' => $prev['residual'],
                'residual_actual' => $actual[$llave]['residual'],
                'variacion_residual' => round($actual[$llave]['residual'] - $prev['residual'], 6),
            ];
        }
        $prevInst = $anterior['resultados']['institucion'] ?? null;
        if ($prevInst) {
            $comparativo['institucion'] = [
                'inherente_anterior' => $prevInst['inherente'],
                'inherente_actual' => $actual['institucion']['inherente'],
                'variacion_inherente' => round($actual['institucion']['inherente'] - $prevInst['inherente'], 6),
                'residual_final_anterior' => $prevInst['residual_final'],
                'residual_final_actual' => $actual['institucion']['residual_final'],
                'variacion_residual_final' => round($actual['institucion']['residual_final'] - $prevInst['residual_final'], 6),
            ];
        }

        return $comparativo;
    }

    private function metricasCliente(array $polizas, array $siniestros, array $cfg): array
    {
        $base = $this->metricasClienteBase();
        $buckets = [];
        foreach ($cfg['indicadores'] as $indicador) {
            $buckets[$indicador['clave']] = [];
            foreach ($indicador['escala'] as $i => $valor) {
                $buckets[$indicador['clave']][$i] = array_fill_keys(array_keys($base), 0);
            }
        }

        $totales = array_fill_keys(array_keys($base), 0);
        $clientes = [];
        $clientesBuckets = [];
        foreach ($cfg['indicadores'] as $indicador) {
            $clave = $indicador['clave'];
            foreach ($indicador['escala'] as $i => $valor) {
                $clientesBuckets[$clave][$i] = [];
            }
        }
        foreach ($polizas as $poliza) {
            $clienteId = (string) ($poliza['no_cliente'] ?? $poliza['no_poliza']);
            $clientes[$clienteId] = true;
            $idx = $this->indicesCliente($poliza);
            $totales['clientes']++;
            $totales['ops_in'] += (int) ($poliza['num_operaciones_entrada'] ?? 1);
            $totales['monto_in'] += $this->montoMxn($poliza, 'prima_total');
            foreach ($cfg['indicadores'] as $indicador) {
                $clave = $indicador['clave'];
                $i = $idx[$clave] ?? 0;
                if (! isset($buckets[$clave][$i])) {
                    $i = 0;
                }
                $clientesBuckets[$clave][$i][$clienteId] = true;
                $buckets[$clave][$i]['ops_in'] += (int) ($poliza['num_operaciones_entrada'] ?? 1);
                $buckets[$clave][$i]['monto_in'] += $this->montoMxn($poliza, 'prima_total');
            }
        }

        $totalClientes = count($clientes);
        foreach ($cfg['indicadores'] as $indicador) {
            $clave = $indicador['clave'];
            foreach ($buckets[$clave] as $i => $bucket) {
                $buckets[$clave][$i]['clientes'] = $this->dividir(count($clientesBuckets[$clave][$i] ?? []), $totalClientes);
            }
        }

        foreach ($siniestros as $siniestro) {
            $idx = $this->indicesCliente($siniestro);
            $totales['ops_out'] += (int) ($siniestro['num_operaciones_salida'] ?? 1);
            $totales['monto_out'] += $this->montoMxn($siniestro, 'monto_pagado');
            foreach ($cfg['indicadores'] as $indicador) {
                $clave = $indicador['clave'];
                $i = $idx[$clave] ?? 0;
                if (! isset($buckets[$clave][$i])) {
                    $i = 0;
                }
                $buckets[$clave][$i]['ops_out'] += (int) ($siniestro['num_operaciones_salida'] ?? 1);
                $buckets[$clave][$i]['monto_out'] += $this->montoMxn($siniestro, 'monto_pagado');
            }
        }

        foreach ($cfg['indicadores'] as $indicador) {
            $clave = $indicador['clave'];
            foreach ($buckets[$clave] as $i => $bucket) {
                $buckets[$clave][$i]['ops_out'] = $this->dividir($bucket['ops_out'], $totales['ops_out']);
                $buckets[$clave][$i]['monto_in'] = $this->dividir($bucket['monto_in'], $totales['monto_in']);
                $buckets[$clave][$i]['monto_out'] = $this->dividir($bucket['monto_out'], $totales['monto_out']);
                $buckets[$clave][$i]['ops_in'] = $this->dividir($bucket['ops_in'], $totales['ops_in']);
            }
        }

        $totales['clientes'] = $totalClientes;

        return [
            'buckets' => $buckets,
            'totales' => $totales,
        ];
    }

    private function metricasClienteBase(): array
    {
        return ['clientes' => 0, 'ops_in' => 0, 'ops_out' => 0, 'monto_in' => 0, 'monto_out' => 0];
    }

    private function indicesCliente(array $fila): array
    {
        $tipo = $fila['tipo_persona'] ?? 'Persona Física';
        $edad = $this->valorFecha($fila, 'fecha_nacimiento', 'edad');
        $antiguedadEmpresa = $this->valorFecha($fila, 'fecha_constitucion', 'antiguedad_empresa_anios');
        $duracion = $this->valorFecha($fila, 'fecha_primera_relacion', 'antiguedad_relacion_anios');
        $estado = $this->estadoNombre($fila['estado'] ?? '');
        $sinDomicilio = trim((string) ($fila['estado'] ?? '')) === '' || ! isset($this->estados[$estado]);
        $riesgoEstado = (int) ($fila['riesgo_ubicacion'] ?? $this->estados[$estado]['riesgo_ubicacion'] ?? 3);
        $nivelActividad = (int) ($fila['actividad_nivel_riesgo'] ?? 0);
        $lista = (int) ($fila['lista_riesgo'] ?? $this->listaRiesgo($fila['categoria_pld'] ?? ''));

        $edadIdx = $edad === null ? 4 : ($edad <= 25 ? 0 : ($edad <= 40 ? 1 : ($edad <= 60 ? 2 : 3)));
        $antiguedadIdx = $antiguedadEmpresa === null ? 4 : ($antiguedadEmpresa < 3 ? 0 : ($antiguedadEmpresa <= 5 ? 1 : ($antiguedadEmpresa <= 10 ? 2 : 3)));
        $duracionIdx = $duracion === null ? 3 : ($duracion < 1 ? 0 : ($duracion < 4 ? 1 : 2));
        $domicilioIdx = $sinDomicilio ? 3 : ($riesgoEstado === 5 ? 0 : ($riesgoEstado === 3 ? 1 : ($riesgoEstado === 1 ? 2 : 3)));
        $actividadIdx = $nivelActividad === 3 ? 0 : ($nivelActividad === 2 ? 1 : ($nivelActividad === 1 ? 2 : 3));
        $listaIdx = $lista === 5 ? 0 : ($lista === 3 ? 1 : ($lista === 2 ? 2 : 3));

        if ($tipo === 'Persona Moral') {
            return [
                'pais' => $this->paisNacionalidadIdx($fila['pais_nacionalidad'] ?? 'México'),
                'antiguedad' => $antiguedadIdx,
                'duracion' => $duracionIdx,
                'domicilio' => $domicilioIdx,
                'actividad' => $actividadIdx,
                'listas' => $listaIdx,
            ];
        }

        return [
            'pais' => $this->paisNacionalidadIdx($fila['pais_nacionalidad'] ?? 'México'),
            'edad' => $edadIdx,
            'duracion' => $duracionIdx,
            'domicilio' => $domicilioIdx,
            'actividad' => $actividadIdx,
            'listas' => $listaIdx,
        ];
    }

    private function valorFecha(array $fila, string $fechaKey, string $numeroKey): ?float
    {
        if (! empty($fila[$fechaKey])) {
            try {
                return (float) Carbon::parse($fila[$fechaKey])->diffInYears($this->fechaCorte);
            } catch (\Throwable) {
                // Se usa el valor numérico como respaldo.
            }
        }
        if (isset($fila[$numeroKey]) && $fila[$numeroKey] !== null && $fila[$numeroKey] !== '') {
            return (float) $fila[$numeroKey];
        }

        return null;
    }

    private function paisNacionalidadIdx(string $pais): int
    {
        if (trim($pais) === '') {
            return 3;
        }

        $score = $this->scorePais($pais);

        return $score >= 5 ? 0 : ($score >= 3 ? 1 : ($score >= 1 ? 2 : 3));
    }

    private function scorePais(string $pais): float
    {
        foreach ($this->paises as $nombre => $data) {
            if ($this->normalizar($nombre) === $this->normalizar($pais)) {
                return (float) $data['score_bis'];
            }
        }

        return 3.0;
    }

    private function listaRiesgo(string $categoria): int
    {
        $categoria = $this->normalizar($categoria);

        return (int) ($this->config['categorias_pld'][$categoria] ?? 1);
    }

    private function enriquecerSiniestro(array $siniestro, array $polizas): array
    {
        // Los siniestros pagados en el periodo se incluyen aunque la póliza
        // original sea de un ejercicio anterior. El Excel manual 2025 incluye
        // los 421 pagos, no solo los ligados a pólizas emitidas en 2025.
        $siniestro['__incluida'] = true;
        $poliza = $this->buscarPoliza($siniestro['no_poliza'] ?? '', $polizas);

        $campos = [
            'tipo_persona', 'fecha_nacimiento', 'fecha_constitucion', 'fecha_primera_relacion',
            'edad', 'antiguedad_empresa_anios', 'antiguedad_relacion_anios',
            'actividad_nivel_riesgo', 'actividad_agrupada', 'categoria_pld', 'lista_riesgo',
            'pais_nacionalidad',
        ];

        foreach ($campos as $campo) {
            if ($this->valorVacio($siniestro[$campo] ?? null)) {
                $siniestro[$campo] = $poliza[$campo] ?? null;
            }
        }

        if ($this->valorVacio($siniestro['pais_nacionalidad'] ?? null)) {
            $siniestro['pais_nacionalidad'] = 'México';
        }
        if ($this->valorVacio($siniestro['estado'] ?? null)) {
            $siniestro['estado'] = $poliza['estado'] ?? null;
        }
        if ($this->valorVacio($siniestro['estado_operacion'] ?? null)) {
            $siniestro['estado_operacion'] = $siniestro['estado'] ?? ($poliza['estado_operacion'] ?? null);
        }

        $grupoCsv = $this->grupoProductoValido($siniestro['grupo_producto'] ?? null);
        $siniestro['grupo_producto'] = $grupoCsv ?? ($poliza ? $this->grupoProducto($poliza) : 'Otro');
        if ($this->valorVacio($siniestro['canal'] ?? null)) {
            $siniestro['canal'] = $poliza['canal'] ?? null;
        }
        if ($this->valorVacio($siniestro['no_cliente'] ?? null)) {
            $siniestro['no_cliente'] = $poliza['no_cliente'] ?? null;
        }

        return $siniestro;
    }

    private function valorVacio(mixed $valor): bool
    {
        return $valor === null || $valor === '';
    }

    private function normalizarAlerta(array $alerta): array
    {
        $alerta['procedio'] = filter_var($alerta['procedio'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $alerta['num_operaciones'] = max(1, (int) ($alerta['num_operaciones'] ?? 1));
        $alerta['__vinculada'] = false;

        return $alerta;
    }

    private function vincularAlerta(array $alerta, array $polizas): array
    {
        $poliza = $this->buscarPolizaPorOperacion($alerta['id_operacion'] ?? null, $polizas)
            ?? $this->buscarPoliza($alerta['no_poliza'] ?? '', $polizas);
        $clienteValido = ! empty($alerta['no_cliente'])
            && $this->clienteEnPolizas((string) $alerta['no_cliente'], $polizas);

        if ($poliza) {
            $alerta['no_poliza'] = $poliza['no_poliza'] ?? $alerta['no_poliza'];
            $alerta['no_cliente'] = $poliza['no_cliente'] ?? ($alerta['no_cliente'] ?? null);
            $alerta['__vinculada'] = true;
        } else {
            $alerta['no_poliza'] = null;
        }

        if (! $poliza && ! $clienteValido) {
            $alerta['no_cliente'] = null;
        }

        if (! empty($alerta['no_cliente'])) {
            $alerta['__vinculada'] = true;
        }

        return $alerta;
    }

    private function buscarPolizaPorOperacion(mixed $idOperacion, array $polizas): ?array
    {
        $idOperacion = trim((string) $idOperacion);
        if ($idOperacion === '') {
            return null;
        }

        foreach ($polizas as $poliza) {
            if ((string) ($poliza['id_operacion'] ?? '') === $idOperacion) {
                return $poliza;
            }
        }

        return null;
    }

    private function clienteEnPolizas(string $noCliente, array $polizas): bool
    {
        foreach ($polizas as $poliza) {
            if ((string) ($poliza['no_cliente'] ?? '') === $noCliente) {
                return true;
            }
        }

        return false;
    }

    private function buscarPoliza(string $noPoliza, array $polizas): ?array
    {
        foreach ($polizas as $poliza) {
            if ((string) ($poliza['no_poliza'] ?? '') === $noPoliza) {
                return $poliza;
            }
        }

        return null;
    }

    private function grupoProductoValido(?string $grupo): ?string
    {
        $grupo = $this->normalizar($grupo);
        if ($grupo === '') {
            return null;
        }

        foreach ($this->config['productos']['grupos'] as $permitido) {
            if ($this->normalizar($permitido) === $grupo) {
                return $permitido;
            }
        }

        return null;
    }

    private function grupoProducto(array $poliza): string
    {
        $grupo = $poliza['grupo_producto'] ?? null;
        if ($grupo) {
            $grupo = $this->normalizar($grupo);
            foreach ($this->config['productos']['grupos'] as $permitido) {
                if ($this->normalizar($permitido) === $grupo) {
                    return $permitido;
                }
            }
        }

        $producto = (string) ($poliza['producto'] ?? '');
        foreach ($this->productos as $nombre => $data) {
            if ($this->normalizar($nombre) === $this->normalizar($producto)) {
                return $data['grupo'] === 'Otros' ? 'Otro' : $data['grupo'];
            }
        }

        $ramo = $this->normalizar($poliza['ramo'] ?? '');
        if ($ramo === $this->normalizar('Agrícola')) {
            return 'Agrícola';
        }
        if ($ramo === $this->normalizar('Ganadero')) {
            return 'Ganadero';
        }
        if ($ramo === $this->normalizar('Reaseguro tomado') || $ramo === $this->normalizar('Reaseguro')) {
            return 'Reaseguro Tomado';
        }

        return 'Otro';
    }

    private function canalNormalizado(array $fila): string
    {
        $agente = trim((string) ($fila['agente'] ?? ''));
        if ($agente !== '' && ! str_starts_with($agente, '0')) {
            return 'Agente';
        }

        return $this->normalizar($fila['canal'] ?? '') === 'agente' ? 'Agente' : 'Interno';
    }

    private function estadoNombre(?string $estado): string
    {
        $estado = trim((string) $estado);
        if ($estado === '') {
            return 'Nacional';
        }
        foreach ($this->estados as $nombre => $data) {
            if ($this->normalizar($nombre) === $this->normalizar($estado)) {
                return $nombre;
            }
        }

        return $estado;
    }

    private function cargarCatalogos(): void
    {
        $this->estados = EbrCatEstado::where('activo', true)->get()->keyBy('estado')->map(fn ($e) => $e->toArray())->all();
        $this->productos = EbrCatProducto::where('activo', true)->get()->keyBy('producto')->map(fn ($p) => $p->toArray())->all();
        $this->actividades = EbrCatActividad::where('activo', true)->get()->keyBy('ocupacion_giro')->map(fn ($a) => $a->toArray())->all();
        $this->paises = EbrCatPais::where('activo', true)->get()->keyBy('pais')->map(fn ($p) => $p->toArray())->all();
    }

    private function normalizarMitigantes(?array $guardados): array
    {
        $catalogo = $this->config['mitigantes'];
        $niveles = $this->config['niveles_efectividad'];

        $mitigantes = [];
        foreach ($catalogo as $base) {
            $nivel = $base['nivel'];

            if (! array_key_exists($nivel, $niveles)) {
                $nivel = 'Optimizado';
            }

            $efectividad = (float) ($niveles[$nivel] ?? 1);

            $mitigantes[] = [
                'id' => (int) $base['id'],
                'nombre' => $base['nombre'],
                'scope' => $base['scope'],
                'max' => (float) $base['max'],
                'nivel' => $nivel,
                'efectividad' => $efectividad,
                'efecto' => round((float) $base['max'] * $efectividad, 6),
            ];
        }

        return $mitigantes;
    }

    private function efectoMitigante(array $mitigantes, string $scope): float
    {
        $efecto = 0.0;
        foreach ($mitigantes as $mitigante) {
            if (($mitigante['scope'] ?? '') === $scope) {
                $efecto += (float) ($mitigante['efecto'] ?? 0);
            }
        }

        return min(1.0, max(0.0, $efecto));
    }

    private function construirTraza(
        EbrEjercicio $ejercicio,
        array $polizas,
        array $siniestros,
        array $alertas,
        array $alertasPeriodo,
        array $alertasProcedentes,
        array $resultados,
        array $mitigantes,
        array $polizasImportadas,
        array $siniestrosImportados,
        array $alertasImportadas,
    ): void {
        $this->trazaResumen(
            $ejercicio,
            $polizas,
            $siniestros,
            $alertas,
            $alertasPeriodo,
            $alertasProcedentes,
            $resultados,
            $polizasImportadas,
            $siniestrosImportados,
            $alertasImportadas,
        );
        $this->trazaProductos($polizas, $siniestros, $mitigantes, $resultados['elementos']['productos']);
        $this->trazaClientes($polizas, $siniestros, $mitigantes, $resultados['elementos']['clientes']);
        $this->trazaPaises($polizas, $siniestros, $resultados['elementos']['geografia']);
        $this->trazaCanales($polizas, $siniestros, $resultados['elementos']['canales']);
        $this->trazaTransacciones($alertas, $alertasPeriodo, $alertasImportadas, $resultados['elementos']['transacciones']);
        $this->trazaMitigantes($mitigantes);
        $this->trazaInstitucion($resultados['institucion']);
    }

    private function trazaResumen(
        EbrEjercicio $ejercicio,
        array $polizas,
        array $siniestros,
        array $alertas,
        array $alertasPeriodo,
        array $alertasProcedentes,
        array $resultados,
        array $polizasImportadas,
        array $siniestrosImportados,
        array $alertasImportadas,
    ): void {
        $resumen = $resultados['resumen_datos'];
        $institucion = $resultados['institucion'];

        $this->traza->categoria('resumen', 'Resumen', [
            'inherente' => $institucion['inherente'] ?? null,
            'residual' => $institucion['residual'] ?? null,
            'residual_final' => $institucion['residual_final'] ?? null,
            'nivel' => $institucion['nivel'] ?? null,
        ]);

        $importaciones = $ejercicio->importaciones()->latest()->get()->map(fn ($i) => [
            'id' => $i->id,
            'tipo' => $i->tipo,
            'archivo' => $i->nombre_archivo,
            'hash' => $i->hash,
            'total_filas' => $i->total_filas,
            'filas_validas' => $i->filas_validas,
            'filas_error' => $i->filas_error,
            'estado' => $i->estado,
            'fecha' => $i->created_at?->format('Y-m-d H:i:s'),
        ])->all();

        $this->traza->paso('resumen', [
            'orden' => 10,
            'tipo' => 'entrada',
            'titulo' => 'Insumos importados',
            'descripcion' => 'Cada archivo conserva su hash, filas leídas, filas válidas y errores. Las filas válidas son las que pasan a la base del ejercicio.',
            'fuente' => [
                'tabla' => 'ebr_importaciones',
                'campos' => ['tipo', 'nombre_archivo', 'hash', 'total_filas', 'filas_validas', 'filas_error', 'estado'],
                'filtros' => ['ejercicio_id' => $ejercicio->id],
            ],
            'entrada' => ['importaciones' => count($importaciones)],
            'formula' => 'Filas válidas = total_filas − filas_error',
            'calculo' => $importaciones,
            'salida' => [
                'polizas_importadas' => count($polizasImportadas),
                'siniestros_importados' => count($siniestrosImportados),
                'alertas_importadas' => count($alertasImportadas),
            ],
        ]);

        $this->traza->paso('resumen', [
            'orden' => 20,
            'tipo' => 'filtro',
            'titulo' => 'Filtros y depuración de insumos',
            'descripcion' => 'Se excluyen pólizas marcadas como excluidas; los siniestros y alertas solo entran si se pueden vincular a una póliza o cliente del periodo.',
            'fuente' => [
                'tabla' => 'ebr_polizas, ebr_siniestros, ebr_alertas',
                'campos' => ['excluida', 'no_poliza', 'no_cliente', 'fecha_deteccion'],
                'filtros' => ['excluida' => false, 'periodo' => [$ejercicio->fecha_inicio?->format('Y-m-d'), $ejercicio->fecha_fin?->format('Y-m-d')]],
            ],
            'entrada' => [
                'polizas_importadas' => count($polizasImportadas),
                'siniestros_importados' => count($siniestrosImportados),
                'alertas_importadas' => count($alertasImportadas),
            ],
            'formula' => 'Incluidas = registros importados − excluidos − no vinculados',
            'calculo' => [
                ['concepto' => 'Pólizas incluidas', 'valor' => count($polizas), 'detalle' => 'excluida = false'],
                ['concepto' => 'Siniestros incluidos', 'valor' => count($siniestros), 'detalle' => 'póliza incluida en el periodo'],
                ['concepto' => 'Alertas vinculadas', 'valor' => count($alertas), 'detalle' => 'póliza o cliente incluido'],
                ['concepto' => 'Alertas en periodo', 'valor' => count($alertasPeriodo), 'detalle' => 'fecha_deteccion dentro del periodo'],
                ['concepto' => 'Alertas procedentes vinculadas', 'valor' => count($alertasProcedentes), 'detalle' => 'procedio = true'],
            ],
            'salida' => [
                'polizas' => $resumen['polizas'],
                'clientes' => $resumen['clientes'],
                'siniestros' => $resumen['siniestros'],
            ],
        ]);

        $this->traza->paso('resumen', [
            'orden' => 30,
            'tipo' => 'agregacion',
            'titulo' => 'Universo del cálculo',
            'descripcion' => 'Se cuentan pólizas y clientes únicos. Las operaciones y montos se suman después de convertir cada importe a pesos con el tipo de cambio del registro.',
            'fuente' => [
                'tabla' => 'ebr_polizas, ebr_siniestros',
                'campos' => ['no_poliza', 'no_cliente', 'num_operaciones_entrada', 'prima_total', 'tipo_cambio', 'num_operaciones_salida', 'monto_pagado'],
            ],
            'entrada' => ['polizas' => count($polizas), 'siniestros' => count($siniestros)],
            'formula' => 'Monto MXN = monto × tipo_cambio; total = Σ montos MXN; únicos = count(distinct clave)',
            'calculo' => [
                ['concepto' => 'Pólizas únicas', 'valor' => $resumen['polizas'], 'formula' => 'count(distinct no_poliza)'],
                ['concepto' => 'Clientes únicos', 'valor' => $resumen['clientes'], 'formula' => 'count(distinct no_cliente)'],
                ['concepto' => 'Operaciones de entrada', 'valor' => $resumen['operaciones_entrada'], 'formula' => 'Σ num_operaciones_entrada'],
                ['concepto' => 'Monto de entrada', 'valor' => $resumen['monto_entrada'], 'formula' => 'Σ(prima_total × tipo_cambio)'],
                ['concepto' => 'Siniestros incluidos', 'valor' => $resumen['siniestros'], 'formula' => 'count(siniestros vinculados)'],
                ['concepto' => 'Operaciones de salida', 'valor' => $resumen['operaciones_salida'], 'formula' => 'Σ num_operaciones_salida'],
                ['concepto' => 'Monto de salida', 'valor' => $resumen['monto_salida'], 'formula' => 'Σ(monto_pagado × tipo_cambio)'],
            ],
            'salida' => $resumen,
        ]);

        $this->traza->paso('resumen', [
            'orden' => 40,
            'tipo' => 'agregacion',
            'titulo' => 'Alertas y reportes',
            'descripcion' => 'Las alertas se separan por fecha de detección, vínculo con el periodo y procedencia. Las relevantes son las que coinciden con los patrones del indicador 5.4.',
            'fuente' => [
                'tabla' => 'ebr_alertas',
                'campos' => ['patron', 'fecha_deteccion', 'procedio', 'no_poliza', 'no_cliente', 'num_operaciones', 'monto'],
                'filtros' => ['periodo' => [$ejercicio->fecha_inicio?->format('Y-m-d'), $ejercicio->fecha_fin?->format('Y-m-d')]],
            ],
            'entrada' => ['alertas_importadas' => count($alertasImportadas)],
            'formula' => 'Incluida = vinculada ∧ procedente; Relevante = patrón ∈ patrones 5.4',
            'calculo' => [
                ['concepto' => 'Alertas importadas', 'valor' => count($alertasImportadas)],
                ['concepto' => 'Alertas en periodo', 'valor' => count($alertasPeriodo)],
                ['concepto' => 'Alertas vinculadas', 'valor' => count($alertas)],
                ['concepto' => 'Alertas procedentes vinculadas', 'valor' => count($alertasProcedentes)],
                ['concepto' => 'Alertas procedentes del periodo', 'valor' => $resumen['alertas_procedentes']],
                ['concepto' => 'Alertas relevantes del periodo', 'valor' => $resumen['alertas_relevantes']],
            ],
            'salida' => [
                'alertas' => $resumen['alertas'],
                'alertas_procedentes' => $resumen['alertas_procedentes'],
                'alertas_relevantes' => $resumen['alertas_relevantes'],
            ],
        ]);

        $this->traza->paso('resumen', [
            'orden' => 50,
            'tipo' => 'resultado',
            'titulo' => 'Advertencias del cálculo',
            'descripcion' => 'Las advertencias no detienen el cálculo, pero señalan datos faltantes o reglas que deben revisarse.',
            'calculo' => array_map(fn ($a) => ['advertencia' => $a], $resultados['advertencias'] ?? []),
            'salida' => ['total' => count($resultados['advertencias'] ?? [])],
        ]);

        $filas = [];
        foreach ($importaciones as $importacion) {
            $filas[] = [
                'concepto' => 'Importación '.$importacion['tipo'],
                'valor' => $importacion['filas_validas'],
                'detalle' => $importacion['archivo'].' | hash '.$importacion['hash'].' | errores '.$importacion['filas_error'],
            ];
        }
        foreach ($resumen as $clave => $valor) {
            $filas[] = ['concepto' => $clave, 'valor' => $valor, 'detalle' => 'resumen_datos'];
        }

        $this->traza->detalle('resumen', ['concepto', 'valor', 'detalle'], $filas);
    }

    private function trazaProductos(array $polizas, array $siniestros, array $mitigantes, array $elemento): void
    {
        $this->traza->categoria('productos', 'Productos y Servicios', $this->metaElemento($elemento));

        $muestra = [];
        foreach ($polizas as $poliza) {
            $muestra[] = [
                'origen' => 'Póliza',
                'no_poliza' => $poliza['no_poliza'] ?? null,
                'producto' => $poliza['producto'] ?? null,
                'ramo' => $poliza['ramo'] ?? null,
                'grupo_asignado' => $this->grupoProducto($poliza),
            ];
        }

        $this->traza->paso('productos', [
            'orden' => 10,
            'tipo' => 'agrupacion',
            'titulo' => 'Asignación de grupo de producto',
            'descripcion' => 'Primero se usa el grupo_producto importado si es válido; si no, se busca el producto en el catálogo; si no, se usa el ramo; finalmente, Otro.',
            'fuente' => [
                'tabla' => 'ebr_polizas, ebr_cat_productos',
                'campos' => ['grupo_producto', 'producto', 'ramo'],
                'filtros' => ['excluida' => false],
            ],
            'entrada' => ['polizas' => count($polizas)],
            'formula' => 'grupo = grupo_producto válido | catálogo[producto] | ramo | "Otro"',
            'calculo' => $elemento['detalle'],
            'salida' => ['grupos' => array_column($elemento['detalle'], 'grupo')],
            'parametros' => ['grupos' => $this->config['productos']['grupos']],
            'muestra' => array_slice($muestra, 0, 25),
        ]);

        $this->traza->paso('productos', [
            'orden' => 20,
            'tipo' => 'distribucion',
            'titulo' => 'Operaciones, montos y distribución por grupo',
            'descripcion' => 'Cada métrica del grupo se divide entre el total de la misma métrica. La suma de las distribuciones de todos los grupos es 1.',
            'fuente' => [
                'tabla' => 'ebr_polizas, ebr_siniestros',
                'campos' => ['num_operaciones_entrada', 'prima_total', 'num_operaciones_salida', 'monto_pagado', 'tipo_cambio'],
            ],
            'entrada' => $elemento['totales'],
            'formula' => 'distribución(grupo, métrica) = métrica(grupo) / Σ métricas de todos los grupos',
            'calculo' => $elemento['detalle'],
            'salida' => ['totales' => $elemento['totales']],
        ]);

        $calculo = [];
        foreach ($elemento['detalle'] as $detalle) {
            foreach ($elemento['indicadores'] as $indice => $indicador) {
                $puntaje = (float) ($detalle['puntajes'][$indice] ?? 0);
                $peso = (float) $indicador['peso'];
                $calculo[] = [
                    'grupo' => $detalle['grupo'],
                    'indicador' => $indicador['codigo'].' '.$indicador['nombre'],
                    'peso' => $peso,
                    'puntaje' => $puntaje,
                    'producto' => round($peso * $puntaje, 6),
                ];
            }
        }

        $this->traza->paso('productos', [
            'orden' => 30,
            'tipo' => 'score',
            'titulo' => 'Puntaje ponderado por indicador',
            'descripcion' => 'Cada indicador tiene un peso y cada producto un puntaje de 0 a 5. El producto es peso × puntaje.',
            'fuente' => ['tabla' => 'config/ebr.php', 'campos' => ['productos.indicadores', 'productos.puntajes']],
            'formula' => 'Score(grupo) = Σ(peso_indicador × puntaje_indicador)',
            'calculo' => $calculo,
            'salida' => array_map(fn ($d) => ['grupo' => $d['grupo'], 'inherente' => $d['inherente'], 'nivel' => $d['nivel']], $elemento['detalle']),
            'parametros' => [
                'indicadores' => $elemento['indicadores'],
                'puntajes' => $this->config['productos']['puntajes'],
                'offset' => $this->config['productos']['offset'],
            ],
        ]);

        $this->traza->paso('productos', [
            'orden' => 40,
            'tipo' => 'mitigante',
            'titulo' => 'Offset, mitigante y límites',
            'descripcion' => 'Al score se le resta el offset del elemento. El indicador 1.2 se reduce con el mitigante de uso de efectivo. El resultado se acota entre 0 y 5.',
            'fuente' => ['tabla' => 'config/ebr.php', 'campos' => ['productos.offset', 'mitigantes']],
            'formula' => 'Inherente = max(0, Score − offset); Residual = max(0, Σ(peso × puntaje × (1 − mitigante_indicador)) − offset)',
            'calculo' => array_map(fn ($d) => [
                'grupo' => $d['grupo'],
                'inherente' => $d['inherente'],
                'residual' => $d['residual'],
                'nivel' => $d['nivel'],
                'nivel_residual' => $d['nivel_residual'],
            ], $elemento['detalle']),
            'salida' => ['offset' => $this->config['productos']['offset'], 'mitigante_1_2' => $this->efectoMitigante($mitigantes, 'producto_1_2')],
            'parametros' => ['offset' => $this->config['productos']['offset'], 'mitigante_1_2' => $this->efectoMitigante($mitigantes, 'producto_1_2')],
        ]);

        $calculo = [];
        foreach (['contratos', 'ops_in', 'ops_out', 'monto_in', 'monto_out'] as $metrica) {
            $suma = 0.0;
            $filas = [];
            foreach ($elemento['detalle'] as $detalle) {
                $distribucion = (float) ($detalle['distribuciones'][$metrica] ?? 0);
                $aporte = (float) $detalle['inherente'] * $distribucion;
                $suma += $aporte;
                $filas[] = ['grupo' => $detalle['grupo'], 'distribucion' => $distribucion, 'inherente' => $detalle['inherente'], 'aporte' => $aporte];
            }
            $calculo[] = ['metrica' => $metrica, 'suma' => round($suma, 6), 'detalle' => $filas];
        }

        $this->traza->paso('productos', [
            'orden' => 50,
            'tipo' => 'agregacion',
            'titulo' => 'Agregación del elemento',
            'descripcion' => 'Se calcula el score ponderado para cada métrica y se toma el mayor. Así se evita diluir el riesgo entre grupos grandes y pequeños.',
            'formula' => 'Elemento = max_metrica( Σ_grupo inherente_grupo × distribución_grupo,métrica )',
            'calculo' => $calculo,
            'salida' => $this->metaElemento($elemento),
            'parametros' => ['metricas' => ['contratos', 'ops_in', 'ops_out', 'monto_in', 'monto_out']],
            'muestra' => array_slice($muestra, 0, 25),
        ]);

        $this->detalleProductos($polizas, $siniestros);
    }

    private function trazaClientes(array $polizas, array $siniestros, array $mitigantes, array $elemento): void
    {
        $this->traza->categoria('clientes', 'Clientes', $this->metaElemento($elemento));

        $this->traza->paso('clientes', [
            'orden' => 10,
            'tipo' => 'entrada',
            'titulo' => 'Universo de clientes',
            'descripcion' => 'Se separan personas físicas y morales. Los clientes únicos se cuentan por no_cliente; las operaciones y montos se suman por separado.',
            'fuente' => [
                'tabla' => 'ebr_polizas, ebr_siniestros',
                'campos' => ['tipo_persona', 'no_cliente', 'num_operaciones_entrada', 'prima_total', 'num_operaciones_salida', 'monto_pagado'],
            ],
            'entrada' => ['polizas' => count($polizas), 'siniestros' => count($siniestros)],
            'formula' => 'Clientes = count(distinct no_cliente); Operaciones = Σ num_operaciones; Monto = Σ(monto × tipo_cambio)',
            'calculo' => [
                ['tipo' => 'Persona Física', 'metricas' => $elemento['pf']['metricas']],
                ['tipo' => 'Persona Moral', 'metricas' => $elemento['pm']['metricas']],
            ],
            'salida' => ['pf' => $this->metaElemento($elemento['pf']), 'pm' => $this->metaElemento($elemento['pm'])],
        ]);

        foreach (['pf' => 'Personas Físicas', 'pm' => 'Personas Morales'] as $clave => $titulo) {
            $tipo = $elemento[$clave];
            $nombreTipo = $clave === 'pf' ? 'Persona Física' : 'Persona Moral';
            $polizasTipo = array_values(array_filter($polizas, fn ($p) => ($p['tipo_persona'] ?? '') === $nombreTipo));
            $siniestrosTipo = array_values(array_filter($siniestros, fn ($s) => ($s['tipo_persona'] ?? '') === $nombreTipo));
            $cfg = $this->config['clientes'][$clave];

            foreach ($tipo['indicadores'] as $indicador) {
                $conteos = $this->conteosBucketCliente($polizasTipo, $siniestrosTipo, $cfg, $indicador['clave']);

                $this->traza->paso('clientes', [
                    'tipo' => 'distribucion',
                    'titulo' => "Distribución · {$indicador['codigo']} {$indicador['nombre']} · {$titulo}",
                    'descripcion' => 'Cada rango se cuenta por clientes únicos y se expresa como porcentaje del total. El score de cada métrica es la suma de puntaje × distribución.',
                    'fuente' => [
                        'tabla' => 'ebr_polizas, ebr_siniestros',
                        'campos' => ['no_cliente', 'fecha_nacimiento', 'fecha_constitucion', 'fecha_primera_relacion', 'estado', 'actividad_nivel_riesgo', 'categoria_pld'],
                    ],
                    'entrada' => $tipo['metricas'],
                    'formula' => 'distribución(rango) = clientes_rango / total_clientes; score_métrica = Σ(puntaje_rango × distribución_rango)',
                    'calculo' => $this->filasBuckets($indicador, $tipo['metricas'], $conteos),
                    'salida' => [
                        'metrica_dominante' => $indicador['metrica_dominante'],
                        'inherente' => $indicador['inherente'],
                        'nivel' => $indicador['nivel'],
                        'mitigante' => $indicador['mitigante'],
                        'residual' => $indicador['residual'],
                    ],
                    'parametros' => [
                        'peso' => $indicador['peso'],
                        'escala' => $indicador['escala'] ?? [],
                    ],
                ]);
            }
        }

        $edad = collect($elemento['pf']['indicadores'])->firstWhere('clave', 'edad');
        if ($edad) {
            $conteos = $this->conteosEdadPersonasFisicas($polizas, $siniestros);
            $filas = [];

            foreach ($edad['buckets'] as $indice => $bucket) {
                $clientes = count($conteos[$indice]['clientes'] ?? []);
                $operacionesEntrada = (int) ($conteos[$indice]['ops_in'] ?? 0);
                $operacionesSalida = (int) ($conteos[$indice]['ops_out'] ?? 0);

                if ($bucket['etiqueta'] === 'No definido' && $clientes === 0 && $operacionesEntrada === 0 && $operacionesSalida === 0) {
                    continue;
                }

                $filas[] = [
                    'rango' => $bucket['etiqueta'],
                    'clientes' => $clientes,
                    'operaciones_entrada' => $operacionesEntrada,
                    'operaciones_salida' => $operacionesSalida,
                    'pct_clientes' => $this->dividir($clientes, (float) $elemento['pf']['metricas']['clientes']),
                    'pct_operaciones_entrada' => $this->dividir($operacionesEntrada, (float) $elemento['pf']['metricas']['ops_in']),
                    'pct_operaciones_salida' => $this->dividir($operacionesSalida, (float) $elemento['pf']['metricas']['ops_out']),
                ];
            }

            $filas[] = [
                'rango' => 'Total',
                'clientes' => $elemento['pf']['metricas']['clientes'],
                'operaciones_entrada' => $elemento['pf']['metricas']['ops_in'],
                'operaciones_salida' => $elemento['pf']['metricas']['ops_out'],
                'pct_clientes' => 1,
                'pct_operaciones_entrada' => 1,
                'pct_operaciones_salida' => 1,
            ];

            $this->traza->paso('clientes', [
                'orden' => 140,
                'tipo' => 'distribucion',
                'titulo' => 'Tabla de rangos de edad · Personas Físicas',
                'descripcion' => 'Equivale a la tabla del informe: número de clientes, operaciones de entrada y salida, y sus porcentajes por rango de edad.',
                'fuente' => [
                    'tabla' => 'ebr_polizas',
                    'campos' => ['fecha_nacimiento', 'edad', 'num_operaciones_entrada'],
                    'filtros' => ['tipo_persona' => 'Persona Física'],
                ],
                'entrada' => ['total_clientes' => $elemento['pf']['metricas']['clientes'], 'total_operaciones_entrada' => $elemento['pf']['metricas']['ops_in'], 'total_operaciones_salida' => $elemento['pf']['metricas']['ops_out']],
                'formula' => '% = conteo_rango / total; conteo = % × total',
                'calculo' => $filas,
                'salida' => ['rangos' => array_column($filas, 'rango')],
                'parametros' => ['escala_edad' => $edad['escala'] ?? []],
            ]);
        }

        $calculo = [];
        foreach (['pf' => 'Personas Físicas', 'pm' => 'Personas Morales'] as $clave => $titulo) {
            foreach ($elemento[$clave]['indicadores'] as $indicador) {
                $calculo[] = [
                    'tipo' => $titulo,
                    'indicador' => $indicador['codigo'].' '.$indicador['nombre'],
                    'peso' => $indicador['peso'],
                    'inherente' => $indicador['inherente'],
                    'mitigante' => $indicador['mitigante'],
                    'residual' => $indicador['residual'],
                    'metrica_dominante' => $indicador['metrica_dominante'],
                ];
            }
        }

        $this->traza->paso('clientes', [
            'orden' => 150,
            'tipo' => 'score',
            'titulo' => 'Score por indicador, offset y mitigante',
            'descripcion' => 'Cada indicador se pondera y se resta el offset del tipo de persona. El indicador de Actividad Económica recibe el mitigante de actividad; el elemento recibe además el mitigante de Debida Diligencia.',
            'formula' => 'Score_tipo = max(0, Σ(peso × score_indicador) − offset); Residual_tipo = max(0, Σ(peso × residual_indicador) − offset)',
            'calculo' => $calculo,
            'salida' => [
                'pf' => $this->metaElemento($elemento['pf']),
                'pm' => $this->metaElemento($elemento['pm']),
                'mitigante_actividad' => $this->efectoMitigante($mitigantes, 'cliente_actividad'),
                'mitigante_elemento' => $this->efectoMitigante($mitigantes, 'cliente_elemento'),
            ],
            'parametros' => [
                'offset_pf' => $this->config['clientes']['pf']['offset'],
                'offset_pm' => $this->config['clientes']['pm']['offset'],
                'referencia_metrica_pf' => $this->config['clientes']['pf']['referencia_metrica'] ?? null,
            ],
        ]);

        $calculo = [];
        foreach (['clientes', 'ops_in', 'ops_out', 'monto_in', 'monto_out'] as $metrica) {
            $filas = [];
            $suma = 0.0;
            foreach (['pf' => 'Personas Físicas', 'pm' => 'Personas Morales'] as $clave => $titulo) {
                $distribucion = (float) ($elemento[$clave]['distribuciones_tipo'][$metrica] ?? 0);
                $aporte = (float) $elemento[$clave]['inherente'] * $distribucion;
                $suma += $aporte;
                $filas[] = ['tipo' => $titulo, 'distribucion' => $distribucion, 'inherente' => $elemento[$clave]['inherente'], 'aporte' => $aporte];
            }
            $calculo[] = ['metrica' => $metrica, 'suma' => round($suma, 6), 'detalle' => $filas];
        }

        $this->traza->paso('clientes', [
            'orden' => 160,
            'tipo' => 'agregacion',
            'titulo' => 'Agregación del elemento Clientes',
            'descripcion' => 'Se pondera el score de personas físicas y morales por su distribución en cada métrica, se toma el máximo y se aplica el mitigante del elemento.',
            'formula' => 'Elemento = max_metrica( Σ_tipo score_tipo × distribución_tipo,métrica ) × (1 − mitigante_elemento)',
            'calculo' => $calculo,
            'salida' => $this->metaElemento($elemento),
            'parametros' => ['mitigante_elemento' => $this->efectoMitigante($mitigantes, 'cliente_elemento')],
            'muestra' => array_slice($this->muestraClientes($polizas, $siniestros), 0, 25),
        ]);

        $this->detalleClientes($polizas, $siniestros);
    }

    private function trazaPaises(array $polizas, array $siniestros, array $elemento): void
    {
        $this->traza->categoria('paises', 'Países y Áreas Geográficas', $this->metaElemento($elemento));

        $this->traza->paso('paises', [
            'orden' => 10,
            'tipo' => 'entrada',
            'titulo' => 'Catálogo y normalización',
            'descripcion' => 'Cada país y estado se normaliza contra el catálogo EBR. El score del país proviene de la jerarquización Basilea; el del estado combina índice de paz y frontera.',
            'fuente' => [
                'tabla' => 'ebr_cat_paises, ebr_cat_estados',
                'campos' => ['pais', 'score_bis', 'estado', 'score_paz', 'score_frontera'],
            ],
            'entrada' => ['paises_detectados' => count($elemento['paises']), 'estados_detectados' => count($elemento['estados'])],
            'formula' => 'Score_estado = score_paz × peso_paz + score_frontera × peso_frontera',
            'calculo' => array_merge(
                array_map(fn ($p) => ['tipo' => 'País', 'nombre' => $p['pais'], 'score' => $p['score'], 'inherente' => $p['inherente']], $elemento['paises']),
                array_map(fn ($e) => ['tipo' => 'Estado', 'nombre' => $e['estado'], 'score' => $e['inherente'], 'inherente' => $e['inherente']], $elemento['estados']),
            ),
            'salida' => ['pais_principal' => $elemento['pais']['pais'] ?? null],
            'parametros' => $this->config['geografia'],
        ]);

        $this->traza->paso('paises', [
            'orden' => 20,
            'tipo' => 'distribucion',
            'titulo' => 'Operaciones, montos y distribución por país',
            'descripcion' => 'Para cada país se acumulan operaciones de entrada y salida, montos y clientes únicos. La distribución se calcula sobre el total de la métrica.',
            'fuente' => ['tabla' => 'ebr_polizas, ebr_siniestros', 'campos' => ['pais_nacionalidad', 'num_operaciones_entrada', 'prima_total', 'num_operaciones_salida', 'monto_pagado']],
            'formula' => 'distribución_país,métrica = métrica_país / Σ métricas de todos los países',
            'calculo' => $elemento['paises'],
            'salida' => ['pais_principal' => $elemento['pais']],
        ]);

        $calculo = [];
        foreach (['ops_out', 'monto_in', 'monto_out', 'clientes'] as $metrica) {
            $filas = [];
            $suma = 0.0;
            foreach ($elemento['paises'] as $pais) {
                $distribucion = (float) ($pais['distribuciones'][$metrica] ?? 0);
                $aporte = (float) $pais['score'] * $distribucion;
                $suma += $aporte;
                $filas[] = ['pais' => $pais['pais'], 'score' => $pais['score'], 'distribucion' => $distribucion, 'aporte' => $aporte];
            }
            $calculo[] = ['metrica' => $metrica, 'suma' => round($suma, 6), 'detalle' => $filas];
        }

        $this->traza->paso('paises', [
            'orden' => 30,
            'tipo' => 'score',
            'titulo' => 'Score del elemento por país',
            'descripcion' => 'Se pondera el score de cada país por su distribución en cada métrica y se toma el máximo.',
            'formula' => 'Score_país = max_metrica( Σ_país score_país × distribución_país,métrica )',
            'calculo' => $calculo,
            'salida' => [
                'elemento_pais_inherente' => $elemento['elemento_pais_inherente'] ?? $elemento['pais']['elemento_inherente'] ?? null,
                'elemento_pais_residual' => $elemento['elemento_pais_residual'] ?? $elemento['pais']['elemento_residual'] ?? null,
            ],
        ]);

        $this->traza->paso('paises', [
            'orden' => 40,
            'tipo' => 'score',
            'titulo' => 'Score del elemento por estado',
            'descripcion' => 'Cada estado combina índice de paz y frontera. Se pondera por su distribución y se toma el máximo.',
            'formula' => 'Score_estado = max_metrica( Σ_estado score_estado × distribución_estado,métrica )',
            'calculo' => array_map(fn ($e) => [
                'estado' => $e['estado'],
                'score_paz' => $e['score_paz'],
                'score_frontera' => $e['score_frontera'],
                'inherente' => $e['inherente'],
                'distribuciones' => $e['distribuciones'],
            ], $elemento['estados']),
            'salida' => [
                'estados' => count($elemento['estados']),
                'elemento_estados_inherente' => $elemento['elemento_estados_inherente'] ?? null,
                'elemento_estados_residual' => $elemento['elemento_estados_residual'] ?? null,
            ],
            'parametros' => $this->config['geografia']['estados'],
        ]);

        $this->traza->paso('paises', [
            'orden' => 50,
            'tipo' => 'agregacion',
            'titulo' => 'Resultado del elemento',
            'descripcion' => 'El elemento toma el mayor score entre el análisis por país y el análisis por estado.',
            'formula' => 'Elemento = max(Score_país, Score_estado)',
            'calculo' => [
                ['componente' => 'País', 'inherente' => $elemento['elemento_pais_inherente'] ?? null, 'residual' => $elemento['elemento_pais_residual'] ?? null],
                ['componente' => 'Estados', 'inherente' => $elemento['elemento_estados_inherente'] ?? null, 'residual' => $elemento['elemento_estados_residual'] ?? null],
            ],
            'salida' => $this->metaElemento($elemento),
            'muestra' => array_slice($this->muestraPaises($polizas, $siniestros), 0, 25),
        ]);

        $this->detallePaises($polizas, $siniestros);
    }

    private function trazaCanales(array $polizas, array $siniestros, array $elemento): void
    {
        $this->traza->categoria('canales', 'Canales de Envío y Distribución', $this->metaElemento($elemento));

        $this->traza->paso('canales', [
            'orden' => 10,
            'tipo' => 'agrupacion',
            'titulo' => 'Normalización de canales',
            'descripcion' => 'Si el agente no empieza con 0, el canal es Agente. En caso contrario, se usa el canal importado; si es Agente, se clasifica como Agente, y si no, Interno.',
            'fuente' => ['tabla' => 'ebr_polizas, ebr_siniestros', 'campos' => ['agente', 'canal']],
            'formula' => 'Agente si agente ≠ "" y no empieza con 0; en otro caso, canal = Agente | Interno',
            'calculo' => $elemento['detalle'],
            'salida' => ['totales' => $elemento['totales']],
            'parametros' => ['grupos' => $this->config['canales']['grupos']],
            'muestra' => array_slice($this->muestraCanales($polizas, $siniestros), 0, 25),
        ]);

        $this->traza->paso('canales', [
            'orden' => 20,
            'tipo' => 'distribucion',
            'titulo' => 'Distribución y score del canal',
            'descripcion' => 'Cada canal acumula operaciones y montos. Sus indicadores se ponderan y se resta el offset del elemento.',
            'fuente' => ['tabla' => 'ebr_polizas, ebr_siniestros', 'campos' => ['num_operaciones_entrada', 'prima_total', 'num_operaciones_salida', 'monto_pagado']],
            'formula' => 'Score_canal = max(0, Σ(peso_indicador × puntaje_indicador) − offset)',
            'calculo' => $elemento['detalle'],
            'salida' => ['indicadores' => $elemento['indicadores'], 'offset' => $this->config['canales']['offset']],
            'parametros' => $this->config['canales'],
        ]);

        $calculo = [];
        foreach (['ops_in', 'ops_out', 'monto_in', 'monto_out'] as $metrica) {
            $filas = [];
            $suma = 0.0;
            foreach ($elemento['detalle'] as $detalle) {
                $distribucion = (float) ($detalle['distribuciones'][$metrica] ?? 0);
                $aporte = (float) $detalle['inherente'] * $distribucion;
                $suma += $aporte;
                $filas[] = ['canal' => $detalle['grupo'], 'distribucion' => $distribucion, 'inherente' => $detalle['inherente'], 'aporte' => $aporte];
            }
            $calculo[] = ['metrica' => $metrica, 'suma' => round($suma, 6), 'detalle' => $filas];
        }

        $this->traza->paso('canales', [
            'orden' => 30,
            'tipo' => 'agregacion',
            'titulo' => 'Agregación del elemento',
            'descripcion' => 'Se calcula el score ponderado por métrica y se toma el máximo.',
            'formula' => 'Elemento = max_metrica( Σ_canal inherente_canal × distribución_canal,métrica )',
            'calculo' => $calculo,
            'salida' => $this->metaElemento($elemento),
        ]);

        $this->detalleCanales($polizas, $siniestros);
    }

    private function trazaTransacciones(array $alertas, array $alertasPeriodo, array $alertasImportadas, array $elemento): void
    {
        $this->traza->categoria('transacciones', 'Transacciones', $this->metaElemento($elemento));

        $this->traza->paso('transacciones', [
            'orden' => 10,
            'tipo' => 'filtro',
            'titulo' => 'Universo de alertas',
            'descripcion' => 'Solo las alertas procedentes y vinculadas al periodo entran al cálculo. Las alertas no vinculadas o no procedentes se muestran en el detalle para explicar por qué quedaron fuera.',
            'fuente' => [
                'tabla' => 'ebr_alertas',
                'campos' => ['patron', 'fecha_deteccion', 'procedio', 'no_poliza', 'no_cliente'],
                'filtros' => ['procedio' => true, 'vinculada' => true],
            ],
            'entrada' => ['importadas' => count($alertasImportadas), 'en_periodo' => count($alertasPeriodo), 'vinculadas' => count($alertas)],
            'formula' => 'Incluida = procedio ∧ vinculada',
            'calculo' => [
                ['concepto' => 'Alertas importadas', 'valor' => count($alertasImportadas)],
                ['concepto' => 'Alertas en periodo', 'valor' => count($alertasPeriodo)],
                ['concepto' => 'Alertas vinculadas', 'valor' => count($alertas)],
                ['concepto' => 'Alertas procedentes vinculadas', 'valor' => count(array_filter($alertas, fn ($a) => (bool) ($a['procedio'] ?? false)))],
            ],
            'salida' => $elemento['totales'],
        ]);

        foreach ($elemento['indicadores'] as $indicador) {
            $this->traza->paso('transacciones', [
                'orden' => 20,
                'tipo' => 'score',
                'titulo' => "Indicador {$indicador['codigo']} · {$indicador['nombre']}",
                'descripcion' => 'Se filtran las alertas procedentes cuyo patrón coincide. Se calculan contratos, clientes, operaciones y monto; el impacto es el máximo de esas métricas dividido entre el denominador, acotado a 100%.',
                'fuente' => ['tabla' => 'ebr_alertas', 'campos' => ['patron', 'no_poliza', 'no_cliente', 'num_operaciones', 'monto']],
                'entrada' => ['patrones' => $indicador['patrones'] ?? [$indicador['patron']]],
                'formula' => 'Impacto = min(1, max(contratos, clientes, operaciones, monto) / denominador); Score = min(5, puntaje × impacto)',
                'calculo' => [
                    ['concepto' => 'Alertas del patrón', 'valor' => $indicador['alertas']],
                    ['concepto' => 'Contratos únicos', 'valor' => $indicador['contratos']],
                    ['concepto' => 'Clientes únicos', 'valor' => $indicador['clientes']],
                    ['concepto' => 'Operaciones', 'valor' => $indicador['operaciones']],
                    ['concepto' => 'Monto MXN', 'valor' => $indicador['monto']],
                    ['concepto' => 'Métricas', 'valor' => $indicador['metricas']],
                    ['concepto' => 'Impacto', 'valor' => $indicador['impacto']],
                    ['concepto' => 'Puntaje', 'valor' => $indicador['puntaje']],
                    ['concepto' => 'Score', 'valor' => $indicador['inherente']],
                ],
                'salida' => [
                    'inherente' => $indicador['inherente'],
                    'nivel' => $indicador['nivel'],
                    'residual' => $indicador['residual'],
                ],
                'parametros' => ['denominador_alertas' => $this->config['transacciones']['denominador_alertas']],
            ]);
        }

        $this->traza->paso('transacciones', [
            'orden' => 60,
            'tipo' => 'agregacion',
            'titulo' => 'Suma y límite del elemento',
            'descripcion' => 'Los scores de los cuatro indicadores se suman y se acotan a 5.',
            'formula' => 'Elemento = min(5, Σ score_indicador)',
            'calculo' => array_map(fn ($i) => ['indicador' => $i['codigo'], 'score' => $i['inherente']], $elemento['indicadores']),
            'salida' => $this->metaElemento($elemento),
            'parametros' => ['puntajes' => array_column($this->config['transacciones']['indicadores'], 'puntaje', 'codigo')],
        ]);

        $this->detalleTransacciones($alertas, $alertasPeriodo, $alertasImportadas);
    }

    private function trazaMitigantes(array $mitigantes): void
    {
        $this->traza->categoria('mitigantes', 'Mitigantes', [
            'total_entidad' => $this->efectoMitigante($mitigantes, 'entidad'),
        ]);

        $this->traza->paso('mitigantes', [
            'orden' => 10,
            'tipo' => 'entrada',
            'titulo' => 'Catálogo de mitigantes',
            'descripcion' => 'Cada mitigante tiene un alcance, un porcentaje máximo y un nivel de efectividad. El efecto es el producto de ambos.',
            'fuente' => ['tabla' => 'ebr_parametros.mitigantes', 'campos' => ['id', 'nombre', 'scope', 'max', 'nivel']],
            'formula' => 'Efecto = máximo × efectividad(nivel)',
            'calculo' => $mitigantes,
            'salida' => ['total' => count($mitigantes)],
            'parametros' => ['niveles_efectividad' => $this->config['niveles_efectividad']],
        ]);

        $porScope = [];
        foreach ($mitigantes as $mitigante) {
            $scope = $mitigante['scope'] ?? 'sin_scope';
            $porScope[$scope] = ($porScope[$scope] ?? 0) + (float) $mitigante['efecto'];
        }

        $this->traza->paso('mitigantes', [
            'orden' => 20,
            'tipo' => 'mitigante',
            'titulo' => 'Efecto por alcance',
            'descripcion' => 'Los efectos del mismo alcance se suman y se acotan a 100%. El alcance entidad se aplica al resultado institucional; los demás se aplican al indicador o elemento correspondiente.',
            'formula' => 'Efecto_scope = min(1, Σ efectos del scope)',
            'calculo' => array_map(fn ($scope, $efecto) => ['scope' => $scope, 'efecto' => round($efecto, 6), 'efecto_acotado' => round(min(1, max(0, $efecto)), 6)], array_keys($porScope), $porScope),
            'salida' => [
                'producto_1_2' => $this->efectoMitigante($mitigantes, 'producto_1_2'),
                'cliente_actividad' => $this->efectoMitigante($mitigantes, 'cliente_actividad'),
                'cliente_elemento' => $this->efectoMitigante($mitigantes, 'cliente_elemento'),
                'entidad' => $this->efectoMitigante($mitigantes, 'entidad'),
            ],
        ]);

        $this->detalleMitigantes($mitigantes);
    }

    private function trazaInstitucion(array $institucion): void
    {
        $this->traza->categoria('institucion', 'Institución', [
            'inherente' => $institucion['inherente'] ?? null,
            'residual' => $institucion['residual'] ?? null,
            'residual_final' => $institucion['residual_final'] ?? null,
            'nivel' => $institucion['nivel'] ?? null,
        ]);

        $this->traza->paso('institucion', [
            'orden' => 10,
            'tipo' => 'agregacion',
            'titulo' => 'Consolidado de los cinco elementos',
            'descripcion' => 'Cada elemento se multiplica por su peso institucional. La suma de pesos debe ser 1.',
            'fuente' => ['tabla' => 'resultados de los cinco elementos', 'campos' => ['inherente', 'residual', 'peso']],
            'formula' => 'Inherente = Σ(peso_elemento × inherente_elemento); Residual = Σ(peso_elemento × residual_elemento)',
            'calculo' => $institucion['detalle'],
            'salida' => [
                'inherente' => $institucion['inherente'],
                'residual' => $institucion['residual'],
                'nivel_inherente' => $institucion['nivel_inherente'],
                'nivel_residual' => $institucion['nivel_residual'],
            ],
            'parametros' => ['pesos' => $this->config['institucion']['pesos']],
        ]);

        $this->traza->paso('institucion', [
            'orden' => 20,
            'tipo' => 'mitigante',
            'titulo' => 'Mitigante de entidad y resultado final',
            'descripcion' => 'El mitigante de entidad reduce el riesgo residual consolidado. El resultado final se acota a cero y se clasifica con la escala de niveles.',
            'formula' => 'Residual final = max(0, Residual × (1 − mitigante_entidad)); Nivel = escala(Residual final)',
            'calculo' => [
                ['concepto' => 'Residual consolidado', 'valor' => $institucion['residual']],
                ['concepto' => 'Mitigante entidad', 'valor' => $institucion['mitigante_entidad']],
                ['concepto' => 'Residual final', 'valor' => $institucion['residual_final']],
                ['concepto' => 'Nivel', 'valor' => $institucion['nivel']],
            ],
            'salida' => [
                'residual_final' => $institucion['residual_final'],
                'nivel' => $institucion['nivel'],
            ],
            'parametros' => ['escala' => $this->config['escala']],
        ]);

        $this->traza->detalle('institucion', ['clave', 'elemento', 'peso', 'inherente', 'nivel', 'residual', 'nivel_residual'], $institucion['detalle'] ?? []);
    }

    private function metaElemento(array $elemento): array
    {
        return [
            'inherente' => $elemento['inherente'] ?? null,
            'nivel' => $elemento['nivel'] ?? null,
            'residual' => $elemento['residual'] ?? null,
            'nivel_residual' => $elemento['nivel_residual'] ?? null,
            'mitigante' => $elemento['mitigante'] ?? 0,
        ];
    }

    private function conteosEdadPersonasFisicas(array $polizas, array $siniestros): array
    {
        $polizasTipo = array_filter($polizas, fn ($p) => ($p['tipo_persona'] ?? '') === 'Persona Física');
        $siniestrosTipo = array_filter($siniestros, fn ($s) => ($s['tipo_persona'] ?? '') === 'Persona Física');

        return $this->conteosBucketCliente(
            array_values($polizasTipo),
            array_values($siniestrosTipo),
            $this->config['clientes']['pf'],
            'edad'
        );
    }

    private function conteosBucketCliente(array $polizas, array $siniestros, array $cfg, string $clave): array
    {
        $indicador = collect($cfg['indicadores'])->firstWhere('clave', $clave);
        $totalBuckets = count($indicador['escala'] ?? []);

        $conteos = [];
        for ($indice = 0; $indice < $totalBuckets; $indice++) {
            $conteos[$indice] = [
                'clientes' => [],
                'ops_in' => 0,
                'ops_out' => 0,
                'monto_in' => 0.0,
                'monto_out' => 0.0,
            ];
        }

        foreach ($polizas as $poliza) {
            $indice = $this->indicesCliente($poliza)[$clave] ?? max(0, $totalBuckets - 1);
            $cliente = (string) ($poliza['no_cliente'] ?? $poliza['no_poliza'] ?? '');
            $conteos[$indice]['clientes'][$cliente] = true;
            $conteos[$indice]['ops_in'] += (int) ($poliza['num_operaciones_entrada'] ?? 1);
            $conteos[$indice]['monto_in'] += $this->montoMxn($poliza, 'prima_total');
        }

        foreach ($siniestros as $siniestro) {
            $indice = $this->indicesCliente($siniestro)[$clave] ?? max(0, $totalBuckets - 1);
            $conteos[$indice]['ops_out'] += (int) ($siniestro['num_operaciones_salida'] ?? 1);
            $conteos[$indice]['monto_out'] += $this->montoMxn($siniestro, 'monto_pagado');
        }

        return $conteos;
    }

    private function filasBuckets(array $indicador, array $metricas, array $conteos): array
    {
        $filas = [];

        foreach ($indicador['buckets'] as $indice => $bucket) {
            $conteo = $conteos[$indice] ?? [];
            $clientes = count($conteo['clientes'] ?? []);

            $filas[] = [
                'rango' => $bucket['etiqueta'],
                'puntaje' => $bucket['puntaje'],
                'clientes_pct' => $this->dividir($clientes, (float) ($metricas['clientes'] ?? 0)),
                'clientes_conteo' => $clientes,
                'ops_in_pct' => $this->dividir((float) ($conteo['ops_in'] ?? 0), (float) ($metricas['ops_in'] ?? 0)),
                'ops_in_conteo' => (int) ($conteo['ops_in'] ?? 0),
                'ops_out_pct' => $this->dividir((float) ($conteo['ops_out'] ?? 0), (float) ($metricas['ops_out'] ?? 0)),
                'ops_out_conteo' => (int) ($conteo['ops_out'] ?? 0),
                'monto_in_pct' => $this->dividir((float) ($conteo['monto_in'] ?? 0), (float) ($metricas['monto_in'] ?? 0)),
                'monto_in_conteo' => round((float) ($conteo['monto_in'] ?? 0), 2),
                'monto_out_pct' => $this->dividir((float) ($conteo['monto_out'] ?? 0), (float) ($metricas['monto_out'] ?? 0)),
                'monto_out_conteo' => round((float) ($conteo['monto_out'] ?? 0), 2),
            ];
        }

        return $filas;
    }

    private function muestraClientes(array $polizas, array $siniestros): array
    {
        $filas = [];
        foreach ($polizas as $poliza) {
            $indices = $this->indicesCliente($poliza);
            $tipo = $poliza['tipo_persona'] ?? 'Persona Física';
            $cfg = $tipo === 'Persona Moral' ? $this->config['clientes']['pm'] : $this->config['clientes']['pf'];
            $filas[] = [
                'no_cliente' => $poliza['no_cliente'] ?? null,
                'tipo_persona' => $tipo,
                'edad' => $poliza['edad'] ?? null,
                'rango_edad' => $tipo === 'Persona Física' ? $this->etiquetaCliente($cfg, 'edad', $indices['edad'] ?? null) : '',
                'rango_antiguedad' => $tipo === 'Persona Moral' ? $this->etiquetaCliente($cfg, 'antiguedad', $indices['antiguedad'] ?? null) : '',
                'rango_duracion' => $this->etiquetaCliente($cfg, 'duracion', $indices['duracion'] ?? null),
                'rango_domicilio' => $this->etiquetaCliente($cfg, 'domicilio', $indices['domicilio'] ?? null),
                'rango_actividad' => $this->etiquetaCliente($cfg, 'actividad', $indices['actividad'] ?? null),
                'rango_listas' => $this->etiquetaCliente($cfg, 'listas', $indices['listas'] ?? null),
            ];
        }

        return array_slice($filas, 0, 25);
    }

    private function muestraPaises(array $polizas, array $siniestros): array
    {
        $filas = [];
        foreach (array_merge($polizas, $siniestros) as $fila) {
            $pais = $this->paisNombre($fila['pais_nacionalidad'] ?? 'México');
            $estado = $this->estadoNombre($fila['estado'] ?? '');
            $catalogo = $this->estados[$estado] ?? null;
            $filas[] = [
                'origen' => isset($fila['no_siniestro']) ? 'Siniestro' : 'Póliza',
                'no_poliza' => $fila['no_poliza'] ?? null,
                'pais' => $pais,
                'pais_score' => $this->scorePais($pais),
                'estado' => $estado,
                'score_paz' => $catalogo['score_paz'] ?? 3,
                'score_frontera' => $catalogo['score_frontera'] ?? 3,
            ];
        }

        return array_slice($filas, 0, 25);
    }

    private function muestraCanales(array $polizas, array $siniestros): array
    {
        $filas = [];
        foreach (array_merge($polizas, $siniestros) as $fila) {
            $filas[] = [
                'origen' => isset($fila['no_siniestro']) ? 'Siniestro' : 'Póliza',
                'no_poliza' => $fila['no_poliza'] ?? null,
                'agente' => $fila['agente'] ?? null,
                'canal_importado' => $fila['canal'] ?? null,
                'canal_asignado' => $this->canalNormalizado($fila),
            ];
        }

        return array_slice($filas, 0, 25);
    }

    private function etiquetaCliente(array $cfg, string $clave, ?int $indice): string
    {
        if ($indice === null) {
            return 'No definido';
        }

        return $cfg['etiquetas'][$clave][$indice] ?? ('Escala '.($indice + 1));
    }

    private function detalleProductos(array $polizas, array $siniestros): void
    {
        $filas = [];
        foreach ($polizas as $poliza) {
            $filas[] = [
                'origen' => 'Póliza',
                'row_hash' => $poliza['row_hash'] ?? null,
                'no_poliza' => $poliza['no_poliza'] ?? null,
                'id_operacion' => $poliza['id_operacion'] ?? null,
                'no_cliente' => $poliza['no_cliente'] ?? null,
                'producto' => $poliza['producto'] ?? null,
                'ramo' => $poliza['ramo'] ?? null,
                'grupo_asignado' => $this->grupoProducto($poliza),
                'ops_in' => (int) ($poliza['num_operaciones_entrada'] ?? 1),
                'monto_in_mxn' => round($this->montoMxn($poliza, 'prima_total'), 2),
                'ops_out' => 0,
                'monto_out_mxn' => 0,
                'fecha' => $poliza['fecha_emision'] ?? null,
            ];
        }
        foreach ($siniestros as $siniestro) {
            $grupo = $siniestro['grupo_producto'] ?? 'Otro';
            if (! in_array($grupo, $this->config['productos']['grupos'], true)) {
                $grupo = 'Otro';
            }
            $filas[] = [
                'origen' => 'Siniestro',
                'row_hash' => $siniestro['row_hash'] ?? null,
                'no_poliza' => $siniestro['no_poliza'] ?? null,
                'id_operacion' => $siniestro['id_operacion'] ?? null,
                'no_cliente' => $siniestro['no_cliente'] ?? null,
                'producto' => $siniestro['producto'] ?? null,
                'ramo' => $siniestro['ramo'] ?? null,
                'grupo_asignado' => $grupo,
                'ops_in' => 0,
                'monto_in_mxn' => 0,
                'ops_out' => (int) ($siniestro['num_operaciones_salida'] ?? 1),
                'monto_out_mxn' => round($this->montoMxn($siniestro, 'monto_pagado'), 2),
                'fecha' => $siniestro['fecha_pago'] ?? null,
            ];
        }

        $this->traza->detalle('productos', [
            'origen', 'row_hash', 'no_poliza', 'id_operacion', 'no_cliente', 'producto', 'ramo', 'grupo_asignado',
            'ops_in', 'monto_in_mxn', 'ops_out', 'monto_out_mxn', 'fecha',
        ], $filas);
    }

    private function detalleClientes(array $polizas, array $siniestros): void
    {
        $filas = [];
        $columnas = [
            'origen', 'row_hash', 'no_poliza', 'id_operacion', 'no_cliente', 'tipo_persona', 'edad', 'rango_edad',
            'antiguedad_empresa_anios', 'rango_antiguedad', 'antiguedad_relacion_anios', 'rango_duracion',
            'estado', 'rango_domicilio', 'actividad_nivel_riesgo', 'rango_actividad', 'categoria_pld', 'rango_listas',
            'canal', 'grupo_producto', 'ops_in', 'monto_in_mxn', 'ops_out', 'monto_out_mxn',
        ];

        foreach (array_merge($polizas, $siniestros) as $fila) {
            $tipo = $fila['tipo_persona'] ?? 'Persona Física';
            $cfg = $tipo === 'Persona Moral' ? $this->config['clientes']['pm'] : $this->config['clientes']['pf'];
            $indices = $this->indicesCliente($fila);
            $esSiniestro = isset($fila['no_siniestro']);

            $filas[] = [
                'origen' => $esSiniestro ? 'Siniestro' : 'Póliza',
                'row_hash' => $fila['row_hash'] ?? null,
                'no_poliza' => $fila['no_poliza'] ?? null,
                'id_operacion' => $fila['id_operacion'] ?? null,
                'no_cliente' => $fila['no_cliente'] ?? null,
                'tipo_persona' => $tipo,
                'edad' => $fila['edad'] ?? null,
                'rango_edad' => $tipo === 'Persona Física' ? $this->etiquetaCliente($cfg, 'edad', $indices['edad'] ?? null) : '',
                'antiguedad_empresa_anios' => $fila['antiguedad_empresa_anios'] ?? null,
                'rango_antiguedad' => $tipo === 'Persona Moral' ? $this->etiquetaCliente($cfg, 'antiguedad', $indices['antiguedad'] ?? null) : '',
                'antiguedad_relacion_anios' => $fila['antiguedad_relacion_anios'] ?? null,
                'rango_duracion' => $this->etiquetaCliente($cfg, 'duracion', $indices['duracion'] ?? null),
                'estado' => $fila['estado'] ?? null,
                'rango_domicilio' => $this->etiquetaCliente($cfg, 'domicilio', $indices['domicilio'] ?? null),
                'actividad_nivel_riesgo' => $fila['actividad_nivel_riesgo'] ?? null,
                'rango_actividad' => $this->etiquetaCliente($cfg, 'actividad', $indices['actividad'] ?? null),
                'categoria_pld' => $fila['categoria_pld'] ?? null,
                'rango_listas' => $this->etiquetaCliente($cfg, 'listas', $indices['listas'] ?? null),
                'canal' => $fila['canal'] ?? null,
                'grupo_producto' => $fila['grupo_producto'] ?? null,
                'ops_in' => $esSiniestro ? 0 : (int) ($fila['num_operaciones_entrada'] ?? 1),
                'monto_in_mxn' => $esSiniestro ? 0 : round($this->montoMxn($fila, 'prima_total'), 2),
                'ops_out' => $esSiniestro ? (int) ($fila['num_operaciones_salida'] ?? 1) : 0,
                'monto_out_mxn' => $esSiniestro ? round($this->montoMxn($fila, 'monto_pagado'), 2) : 0,
            ];
        }

        $this->traza->detalle('clientes', $columnas, $filas);
    }

    private function detallePaises(array $polizas, array $siniestros): void
    {
        $filas = [];
        foreach (array_merge($polizas, $siniestros) as $fila) {
            $pais = $this->paisNombre($fila['pais_nacionalidad'] ?? 'México');
            $estado = $this->estadoNombre($fila['estado'] ?? '');
            $catalogo = $this->estados[$estado] ?? null;
            $esSiniestro = isset($fila['no_siniestro']);

            $filas[] = [
                'origen' => $esSiniestro ? 'Siniestro' : 'Póliza',
                'row_hash' => $fila['row_hash'] ?? null,
                'no_poliza' => $fila['no_poliza'] ?? null,
                'no_cliente' => $fila['no_cliente'] ?? null,
                'pais_importado' => $fila['pais_nacionalidad'] ?? null,
                'pais_normalizado' => $pais,
                'pais_score' => $this->scorePais($pais),
                'estado_importado' => $fila['estado'] ?? null,
                'estado_normalizado' => $estado,
                'score_paz' => $catalogo['score_paz'] ?? 3,
                'score_frontera' => $catalogo['score_frontera'] ?? 3,
                'score_estado' => $catalogo ? round(((float) $catalogo['score_paz'] * 0.6) + ((float) $catalogo['score_frontera'] * 0.4), 6) : 3,
                'ops_in' => $esSiniestro ? 0 : (int) ($fila['num_operaciones_entrada'] ?? 1),
                'monto_in_mxn' => $esSiniestro ? 0 : round($this->montoMxn($fila, 'prima_total'), 2),
                'ops_out' => $esSiniestro ? (int) ($fila['num_operaciones_salida'] ?? 1) : 0,
                'monto_out_mxn' => $esSiniestro ? round($this->montoMxn($fila, 'monto_pagado'), 2) : 0,
            ];
        }

        $this->traza->detalle('paises', [
            'origen', 'row_hash', 'no_poliza', 'no_cliente', 'pais_importado', 'pais_normalizado', 'pais_score',
            'estado_importado', 'estado_normalizado', 'score_paz', 'score_frontera', 'score_estado',
            'ops_in', 'monto_in_mxn', 'ops_out', 'monto_out_mxn',
        ], $filas);
    }

    private function detalleCanales(array $polizas, array $siniestros): void
    {
        $filas = [];
        foreach (array_merge($polizas, $siniestros) as $fila) {
            $esSiniestro = isset($fila['no_siniestro']);
            $filas[] = [
                'origen' => $esSiniestro ? 'Siniestro' : 'Póliza',
                'row_hash' => $fila['row_hash'] ?? null,
                'no_poliza' => $fila['no_poliza'] ?? null,
                'no_cliente' => $fila['no_cliente'] ?? null,
                'agente' => $fila['agente'] ?? null,
                'canal_importado' => $fila['canal'] ?? null,
                'canal_asignado' => $this->canalNormalizado($fila),
                'ops_in' => $esSiniestro ? 0 : (int) ($fila['num_operaciones_entrada'] ?? 1),
                'monto_in_mxn' => $esSiniestro ? 0 : round($this->montoMxn($fila, 'prima_total'), 2),
                'ops_out' => $esSiniestro ? (int) ($fila['num_operaciones_salida'] ?? 1) : 0,
                'monto_out_mxn' => $esSiniestro ? round($this->montoMxn($fila, 'monto_pagado'), 2) : 0,
            ];
        }

        $this->traza->detalle('canales', [
            'origen', 'row_hash', 'no_poliza', 'no_cliente', 'agente', 'canal_importado', 'canal_asignado',
            'ops_in', 'monto_in_mxn', 'ops_out', 'monto_out_mxn',
        ], $filas);
    }

    private function detalleTransacciones(array $alertas, array $alertasPeriodo, array $alertasImportadas): void
    {
        $vinculadas = [];
        foreach ($alertas as $alerta) {
            $vinculadas[(string) ($alerta['id'] ?? '')] = $alerta;
        }
        $enPeriodo = [];
        foreach ($alertasPeriodo as $alerta) {
            $enPeriodo[(string) ($alerta['id'] ?? '')] = $alerta;
        }

        $filas = [];
        foreach ($alertasImportadas as $alerta) {
            $id = (string) ($alerta['id'] ?? '');
            $vinculada = isset($vinculadas[$id]);
            $periodo = isset($enPeriodo[$id]);
            $procedio = filter_var($alerta['procedio'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $incluida = $vinculada && $procedio;
            $motivo = $incluida
                ? ($periodo ? 'Incluida' : 'Incluida (vinculada; fuera del periodo)')
                : (! $periodo ? 'Fuera del periodo' : (! $vinculada ? 'Sin póliza o cliente vinculado' : 'No procedente'));

            $filas[] = [
                'id' => $alerta['id'] ?? null,
                'row_hash' => $alerta['row_hash'] ?? null,
                'patron' => $alerta['patron'] ?? null,
                'no_poliza' => $alerta['no_poliza'] ?? null,
                'no_cliente' => $alerta['no_cliente'] ?? null,
                'fecha_deteccion' => $alerta['fecha_deteccion'] ?? null,
                'monto' => $alerta['monto'] ?? null,
                'num_operaciones' => $alerta['num_operaciones'] ?? null,
                'procedio' => $procedio,
                'en_periodo' => $periodo,
                'vinculada' => $vinculada,
                'incluida' => $incluida,
                'motivo' => $motivo,
            ];
        }

        $this->traza->detalle('transacciones', [
            'id', 'row_hash', 'patron', 'no_poliza', 'no_cliente', 'fecha_deteccion', 'monto', 'num_operaciones',
            'procedio', 'en_periodo', 'vinculada', 'incluida', 'motivo',
        ], $filas);
    }

    private function detalleMitigantes(array $mitigantes): void
    {
        $this->traza->detalle('mitigantes', [
            'id', 'nombre', 'scope', 'max', 'nivel', 'efectividad', 'efecto',
        ], $mitigantes);
    }

    private function clientesUnicos(array $polizas): array
    {
        $clientes = [];
        foreach ($polizas as $poliza) {
            $clientes[(string) ($poliza['no_cliente'] ?? $poliza['no_poliza'])] = true;
        }

        return $clientes;
    }

    private function polizasUnicas(array $polizas): array
    {
        $unicas = [];
        foreach ($polizas as $poliza) {
            $unicas[(string) ($poliza['no_poliza'] ?? '')] = true;
        }

        return $unicas;
    }

    private function montoMxn(array $fila, string $campo): float
    {
        $monto = (float) ($fila[$campo] ?? 0);
        $tipoCambio = (float) ($fila['tipo_cambio'] ?? 1);

        return $monto * ($tipoCambio > 0 ? $tipoCambio : 1);
    }

    private function metricaMayor(array $scores): string
    {
        $mayor = null;
        $valor = -1.0;
        foreach ($scores as $metrica => $score) {
            if ((float) $score > $valor) {
                $valor = (float) $score;
                $mayor = $metrica;
            }
        }

        return $mayor ?? 'clientes';
    }

    private function dividir(float|int $a, float|int $b): float
    {
        return $b > 0 ? (float) $a / (float) $b : 0.0;
    }

    private function limitar5(float $valor): float
    {
        return max(0, min(5, $valor));
    }

    private function nivel(float $score): string
    {
        $escala = $this->config['escala'];
        if ($score > $escala['muy_alto']) {
            return 'Muy Alto Riesgo';
        }
        if ($score > $escala['alto']) {
            return 'Alto Riesgo';
        }
        if ($score > $escala['medio']) {
            return 'Medio Riesgo';
        }

        return 'Bajo Riesgo';
    }

    private function normalizar(?string $texto): string
    {
        $texto = trim((string) $texto);
        $texto = mb_strtolower($texto, 'UTF-8');
        $texto = strtr($texto, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);

        $resultado = preg_replace('/\s+/', ' ', $texto);

        return $resultado === null ? '' : $resultado;
    }

    private function advertencia(string $mensaje): void
    {
        $this->advertencias[] = $mensaje;
    }
}
