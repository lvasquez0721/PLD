<?php

namespace App\Services\PLD;

use App\Models\CatFormaPagos;
use App\Models\CatParametriaPLD;
use App\Models\TbAlertas;
use App\Models\TbOperaciones;
use App\Models\TbPagosAlertas;
use Illuminate\Support\Facades\Log;

/**
 * Fábrica compartida de alertas de operación. Mantiene exactamente la
 * estructura y reglas que usa el flujo actual de OperacionesController.
 */
class AlertaOperacionService
{
    public function crear(
        TbOperaciones $operacion,
        $cliente,
        array $alertaData,
        array $evidencias,
        $pagosOperacion = [],
        $resultadoAnalisis = null,
        $idFormaPago = null
    ): TbAlertas {
        $nombreCliente = TbAlertas::nombreParaCliente($cliente);
        $nombreAgente = $operacion->NombreAgente.' '.$operacion->APaternoAgente.' '.$operacion->AMaternoAgente;

        $alerta = new TbAlertas;
        $alerta->Folio = null;
        $alerta->Patron = $alertaData['patron'];
        $alerta->IDCliente = $cliente?->IDCliente ?? $operacion->IDCliente;
        $alerta->Cliente = $nombreCliente;
        $alerta->Poliza = $operacion->FolioPoliza ?? null;
        $fechaEmision = $operacion->FechaEmision ?? $operacion->created_at;
        $alerta->FechaDeteccion = $fechaEmision;
        $alerta->IDOperacion = $operacion->IDOperacion;
        $alerta->HoraDeteccion = now()->format('H:i:s');
        $alerta->FechaOperacion = $fechaEmision;
        $alerta->HoraOperacion = now()->format('H:i:s');
        $alerta->MontoOperacion = $operacion->PrimaTotal;
        $alerta->RFCAgente = $operacion->RFCAgente ?? null;
        $alerta->Agente = $nombreAgente ?? null;
        $alerta->Estatus = $this->determinarEstatus($alertaData, $operacion);
        $alerta->Descripcion = $alertaData['descripcion'];
        $alerta->Razones = $alertaData['razones'];
        $alerta->Evidencias = '';
        $alerta->IDReporteOP = null;
        $formaPagoAlerta = CatFormaPagos::where('IDFormaPago', $idFormaPago ?? $operacion->IDFormaPago)->first();
        $alerta->InstrumentoMonetario = $formaPagoAlerta->FormaPago ?? null;

        $alerta->save();

        Log::info('[crearAlerta] Reporte regulatorio (dummy) invocado.', [
            'operacion_id' => $operacion->IDOperacion,
            'cliente_id' => $operacion->IDCliente,
            'patron' => $alertaData['patron'],
            'evidencias' => $evidencias,
            'pagos_operacion_count' => count($pagosOperacion),
        ]);

        if ($resultadoAnalisis !== null) {
            $reportesRegulatoriosService = new ReportesRegulatorios;
            $reportesRegulatoriosService->insertarReporte($operacion, $cliente, $alerta, $evidencias, $pagosOperacion, $resultadoAnalisis);
        }

        foreach ($pagosOperacion as $pago) {
            $formaPagoPago = CatFormaPagos::where('IDFormaPago', $pago->IDFormaPago ?? $idFormaPago ?? $operacion->IDFormaPago)->first();
            $pagoAlerta = new TbPagosAlertas;
            $pagoAlerta->IDOperacionPago = $pago->IDOperacionPago;
            $pagoAlerta->IDRegistroAlerta = $alerta->IDRegistroAlerta;
            $pagoAlerta->InstrumentoMonetario = $formaPagoPago->FormaPago ?? null;
            $pagoAlerta->save();
        }

        return $alerta;
    }

    public function determinarEstatus(array $alertaData, $operacion = null): string
    {
        $patron = $alertaData['patron'] ?? '';

        if (in_array($patron, [
            AnalisisPagosService::PATRON_FRACCIONADO,
            AnalisisPagosService::PATRON_CANCELACION,
            AnalisisPagosService::PATRON_MONTO_INUSUAL,
            'Nuevo',
        ], true)) {
            return AnalisisPagosService::ESTATUS_GENERADO;
        }

        if (is_string($patron) && in_array(strtolower(trim($patron)), ['monto inusual', 'inusual'], true)) {
            return AnalisisPagosService::ESTATUS_GENERADO;
        }

        if ($patron === AnalisisPagosService::PATRON_MONTO_RELEVANTE) {
            return 'Por reportar';
        }

        if ($patron === AnalisisPagosService::PATRON_PPE) {
            return AnalisisPagosService::ESTATUS_GENERADO;
        }

        if ($operacion) {
            $montoMinimoUSD = CatParametriaPLD::getMontoMinimoAlerta();
            $primaTotalUSD = app(AnalisisPagosService::class)->convertirAUSD((float) $operacion->PrimaTotal, $operacion->IDMoneda, null, $operacion->FechaEmision);

            if ($primaTotalUSD !== null && $primaTotalUSD < $montoMinimoUSD) {
                return AnalisisPagosService::ESTATUS_CERRADO;
            }
        }

        return AnalisisPagosService::ESTATUS_GENERADO;
    }
}
