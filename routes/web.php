<?php

use App\Http\Controllers\AgentesController;
use App\Http\Controllers\AlertasController;
use App\Http\Controllers\BuzonPreocupantesController;
use App\Http\Controllers\ClientesController;
use App\Http\Controllers\ColaboradoresController;
use App\Http\Controllers\ConfiguracionCumplimientoController;
use App\Http\Controllers\ConsultaInusualidadController;
use App\Http\Controllers\CorreosController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\Ebr\EbrController;
use App\Http\Controllers\Ebr\EbrImportacionController;
use App\Http\Controllers\Ebr\EbrParametrosController;
use App\Http\Controllers\Ebr\EbrReporteController;
use App\Http\Controllers\Ebr\EbrTrazaController;
use App\Http\Controllers\ExportarLayoutController;
use App\Http\Controllers\ListaNegraController;
use App\Http\Controllers\ListasUIFController;
use App\Http\Controllers\LogsController;
use App\Http\Controllers\ParametriaPLDController;
use App\Http\Controllers\PerfilTransaccionalController;
use App\Http\Controllers\ReporteadorPLDController;
use App\Http\Controllers\ReporteOperacionesController;
use App\Http\Controllers\UsuariosController;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
*/

// Home & Dashboard
Route::get('/', function () {
    return redirect()->route('dashboard');
})->middleware(['auth', 'verified'])->name('home');

Route::get('/dashboard', [DashboardController::class, 'dashboard'])
    ->middleware(['auth', 'verified'])
    ->name('dashboard');

// Usuarios
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/usuarios', [UsuariosController::class, 'index'])->name('usuarios.index');
    Route::post('/usuarios', [UsuariosController::class, 'store'])->name('usuarios.store');
    Route::put('/usuarios/{id}', [UsuariosController::class, 'update'])->name('usuarios.update');
    Route::delete('/usuarios/{id}', [UsuariosController::class, 'destroy'])->name('usuarios.destroy');
});

// Perfil Transaccional
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/perfil-transaccional', [PerfilTransaccionalController::class, 'index'])->name('perfil-transaccional.index');
    Route::post('/perfil-transaccional/insert', [PerfilTransaccionalController::class, 'insert'])->name('perfil-transaccional.insert');
    Route::post('/perfil-transaccional/buscar', [PerfilTransaccionalController::class, 'buscar'])->name('perfil-transaccional.buscar');
    Route::post('/perfil-transaccional/ejecutar', [PerfilTransaccionalController::class, 'ejecutar'])->name('perfil-transaccional.ejecutar');
});

Route::get('/perfil-transaccional-cliente', [PerfilTransaccionalController::class, 'perfilClienteView']);
Route::get('/perfil-transaccional-clientes-list', [PerfilTransaccionalController::class, 'listarClientes']);
Route::get('/perfil-transaccional-clientes-search', [PerfilTransaccionalController::class, 'buscarClientes']);
Route::post('/perfil-transaccional-cliente-buscar', [PerfilTransaccionalController::class, 'buscarPerfilCliente']);

// Alertas
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/alertas', [AlertasController::class, 'index'])->name('alertas.index');
    Route::put('/alertas/actualizar', [AlertasController::class, 'actualizarAlerta'])->name('alertas.actualizar');
    Route::post('/alertas/editar-dos', [AlertasController::class, 'editarAlertaDos'])->name('alertas.editar-dos');
    Route::get('/alertas/get-alertas', [AlertasController::class, 'getAlertas'])->name('alertas.get-alertas');
    Route::get('/alertas/download-csv', [AlertasController::class, 'downloadAlertasCsvByDateRange'])->name('alertas.download-csv');
    Route::get('/clientes/{id}/polizas', [AlertasController::class, 'getPolizasPorCliente'])->name('clientes.polizas');
    Route::delete('/alertas/evidencias', [AlertasController::class, 'eliminarEvidenciaDeAlerta'])->name('alertas.evidencias.eliminar');
});

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/alertas/{idAlerta}/detalles', [AlertasController::class, 'detalleAlerta'])->name('alertas.detalles');
});

// Buzón Preocupantes
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/buzon-preocupantes', [BuzonPreocupantesController::class, 'index'])->name('buzon-preocupantes.index');
    Route::post('/buzon-preocupantes/pasar-alertas', [BuzonPreocupantesController::class, 'pasarAlertas'])->name('buzon.pasarAlertas');
    Route::post('/buzon-preocupantes/guardar', [BuzonPreocupantesController::class, 'store'])->name('buzon.store');
});

// Listas Negra CNSF
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/lista-negra', [ListaNegraController::class, 'index'])->name('lista-negra.index');
    Route::get('/lista-negra/exportar', [ListaNegraController::class, 'exportCsv'])->name('lista-negra.exportar');
    Route::post('/lista-negra/insert', [ListaNegraController::class, 'insert'])->name('lista-negra.insert');
    Route::post('/lista-negra/update/{id}', [ListaNegraController::class, 'update'])->name('lista-negra.update');
    Route::post('/lista-negra/delete/{id}', [ListaNegraController::class, 'delete'])->name('lista-negra.delete');
    Route::get('/lista-negra/oficios/{id}', [ListaNegraController::class, 'getOficios'])->name('lista-negra.oficios');
});

// Reporte de Operaciones
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/reporte-operaciones', [ReporteOperacionesController::class, 'index'])->name('reporte-operaciones.index');
    Route::get('/reporte-operaciones/obtener', [ReporteOperacionesController::class, 'obtenerReporte'])->name('reporte-operaciones.obtener');
    Route::post('/reporte-operaciones/exportar', [ReporteOperacionesController::class, 'exportarCSV'])->name('reporte-operaciones.exportar');
    Route::post('/reporte-operaciones/reportar', [ReporteOperacionesController::class, 'reportar'])->name('reporte-operaciones.reportar');
});

// Parametria PLD
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/parametria-pld', [ParametriaPLDController::class, 'index'])->name('parametria-pld.index');
    Route::post('/parametria-pld/actualizar', [ParametriaPLDController::class, 'actualizar'])->name('parametria-pld.actualizar');
});

// Configuración del correo del oficial de cumplimiento
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/configuracion-cumplimiento', [ConfiguracionCumplimientoController::class, 'index'])->name('configuracion-cumplimiento.index');
    Route::post('/configuracion-cumplimiento/actualizar', [ConfiguracionCumplimientoController::class, 'actualizar'])->name('configuracion-cumplimiento.actualizar');
    Route::post('/configuracion-cumplimiento/entorno-desarrollo', [ConfiguracionCumplimientoController::class, 'actualizarEntorno'])->name('configuracion-cumplimiento.entorno');
});

// Logs de endpoints
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/logs', [LogsController::class, 'index'])->name('logs.index');
    Route::get('/logs/{id}', [LogsController::class, 'show'])->name('logs.show');
});

// Correos emitidos por el sistema
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/correos', [CorreosController::class, 'index'])->name('correos.index');
    Route::get('/correos/{id}', [CorreosController::class, 'show'])->name('correos.show');
    Route::post('/correos/{id}/reenviar', [CorreosController::class, 'reenviar'])->name('correos.reenviar');
});

// Listas UIF
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/listas-uif', [ListasUIFController::class, 'index'])->name('listas-uif.index');
    Route::get('/listas-uif/exportar', [ListasUIFController::class, 'exportarCSV'])->name('listas-uif.exportar');
    Route::post('/listas-uif/altaListas', [ListasUIFController::class, 'altaListasUIF'])->name('listas-uif.altaListas');
    Route::post('/listas-uif/bajaListas', [ListasUIFController::class, 'bajaListas'])->name('listas-uif.bajaListas');
    Route::post('/listas-uif/actualizaListas', [ListasUIFController::class, 'actualizaListas'])->name('listas-uif.actualizaListas');
    Route::get('/listas-uif/consultaListas', [ListasUIFController::class, 'getConsultaListas'])->name('listas-uif.consultaListas');
});

// Consulta Inusualidad
Route::get('/consulta-inusualidad', [ConsultaInusualidadController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('consulta-inusualidad.index');

// Exportar Layout PLD
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/exportar-layout', [ExportarLayoutController::class, 'index'])->name('exportar-layout.index');
    Route::get('/exportar-layout/exportar', [ExportarLayoutController::class, 'exportar'])->name('exportar-layout.exportar');
});

// Reporteador PLD
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/reporteador-pld', [ReporteadorPLDController::class, 'index'])->name('reporteador-pld.index');
    Route::get('/reporteador-pld/buscar', [ReporteadorPLDController::class, 'buscar'])->name('reporteador-pld.buscar');
    Route::get('/reporteador-pld/detalle', [ReporteadorPLDController::class, 'detalle'])->name('reporteador-pld.detalle');
    Route::get('/reporteador-pld/exportar', [ReporteadorPLDController::class, 'exportarCSV'])->name('reporteador-pld.exportar');
});

// Clientes
Route::get('/clientes', [ClientesController::class, 'index'])
    ->middleware(['auth', 'verified'])
    ->name('clientes.index');
Route::get('/clientes/exportar', [ClientesController::class, 'exportCsv'])
    ->middleware(['auth', 'verified'])
    ->name('clientes.exportar');
Route::get('/clientes/{id_cliente}/operaciones/exportar', [ClientesController::class, 'exportOperacionesCsv'])
    ->middleware(['auth', 'verified'])
    ->name('clientes.operaciones.exportar');
Route::get('/clientes/{id_cliente}/estadisticas/exportar', [ClientesController::class, 'exportEstadisticasCsv'])
    ->middleware(['auth', 'verified'])
    ->name('clientes.estadisticas.exportar');
Route::get('/clientes/ver-detalles/{id_cliente}', [ClientesController::class, 'verDetallesCliente'])
    ->middleware(['auth', 'verified'])
    ->name('clientes.ver-detalles');
Route::post('/clientes/{id_cliente}/activar', [ClientesController::class, 'activarCliente'])
    ->middleware(['auth', 'verified'])
    ->name('clientes.activar');

// Agentes
Route::prefix('agentes')->name('agentes.')->middleware(['auth', 'verified'])->group(function () {
    Route::get('/', [AgentesController::class, 'index'])->name('index');
    Route::post('/', [AgentesController::class, 'store'])->name('store');
    Route::get('/exportar', [AgentesController::class, 'exportCsv'])->name('exportar');
    Route::get('/plantilla', [AgentesController::class, 'descargarPlantillaCsv'])->name('plantilla');
    Route::post('/importar', [AgentesController::class, 'prevalidarImportacion'])->name('importar');
    Route::post('/importaciones/{importacion}/confirmar', [AgentesController::class, 'confirmarImportacion'])->name('importaciones.confirmar');
    Route::get('/importaciones/{importacion}/errores', [AgentesController::class, 'descargarErroresImportacion'])->name('importaciones.errores');
    Route::get('/{id_cliente}/operaciones/exportar', [AgentesController::class, 'exportOperacionesCsv'])->name('operaciones.exportar');
    Route::get('/{id_cliente}/estadisticas/exportar', [AgentesController::class, 'exportEstadisticasCsv'])->name('estadisticas.exportar');
    Route::get('/ver-detalles/{id_cliente}', [AgentesController::class, 'verDetallesCliente'])->name('ver-detalles');
    Route::put('/{id_cliente}', [AgentesController::class, 'update'])->name('update');
    Route::patch('/{id_cliente}/estatus', [AgentesController::class, 'alternarEstatus'])->name('estatus');
    Route::post('/{id_cliente}/activar', [AgentesController::class, 'activarCliente'])->name('activar');
});

// Colaboradores
Route::prefix('colaboradores')->name('colaboradores.')->middleware(['auth', 'verified'])->group(function () {
    Route::get('/', [ColaboradoresController::class, 'index'])->name('index');
    Route::post('/', [ColaboradoresController::class, 'store'])->name('store');
    Route::get('/exportar', [ColaboradoresController::class, 'exportCsv'])->name('exportar');
    Route::get('/plantilla', [ColaboradoresController::class, 'descargarPlantillaCsv'])->name('plantilla');
    Route::post('/importar', [ColaboradoresController::class, 'prevalidarImportacion'])->name('importar');
    Route::post('/importaciones/{importacion}/confirmar', [ColaboradoresController::class, 'confirmarImportacion'])->name('importaciones.confirmar');
    Route::get('/importaciones/{importacion}/errores', [ColaboradoresController::class, 'descargarErroresImportacion'])->name('importaciones.errores');
    Route::get('/{id_cliente}/operaciones/exportar', [ColaboradoresController::class, 'exportOperacionesCsv'])->name('operaciones.exportar');
    Route::get('/{id_cliente}/estadisticas/exportar', [ColaboradoresController::class, 'exportEstadisticasCsv'])->name('estadisticas.exportar');
    Route::get('/ver-detalles/{id_cliente}', [ColaboradoresController::class, 'verDetallesCliente'])->name('ver-detalles');
    Route::put('/{id_cliente}', [ColaboradoresController::class, 'update'])->name('update');
    Route::patch('/{id_cliente}/estatus', [ColaboradoresController::class, 'alternarEstatus'])->name('estatus');
    Route::post('/{id_cliente}/activar', [ColaboradoresController::class, 'activarCliente'])->name('activar');
});

// Utilidades del Sistema
Route::middleware(['auth', 'verified'])->group(function () {
    Route::post('/sistema/setup', function () {
        if (! app()->environment('local')) {
            abort(403, 'Acceso denegado');
        }
        try {
            // 1. Correr migraciones
            Artisan::call('migrate', ['--force' => true]);
            $migrateOutput = Artisan::output();

            // 2. Generar enlace simbólico storage
            $storagePath = public_path('storage');
            $targetPath = storage_path('app/public');
            $storageOutput = null;

            if (is_link($storagePath)) {
                if (readlink($storagePath) !== $targetPath) {
                    return response()->json([
                        'success' => false,
                        'migrate' => $migrateOutput,
                        'message' => "Migraciones OK, pero el enlace 'public/storage' apunta a '".readlink($storagePath)."', no a '$targetPath'.",
                    ], 500);
                }
                $storageOutput = "'public/storage' ya existe y apunta correctamente.";
            } elseif (file_exists($storagePath)) {
                return response()->json([
                    'success' => false,
                    'migrate' => $migrateOutput,
                    'message' => "'public/storage' ya existe pero no es un enlace simbólico. Eliminarlo manualmente y vuelve a intentar.",
                ], 500);
            } else {
                if (! file_exists($targetPath)) {
                    return response()->json([
                        'success' => false,
                        'migrate' => $migrateOutput,
                        'message' => "Migraciones OK, pero el directorio target '$targetPath' no existe.",
                    ], 500);
                }

                Artisan::call('storage:link');
                $storageOutput = Artisan::output() ?: 'Enlace simbólico creado exitosamente.';

                if (! is_link($storagePath)) {
                    return response()->json([
                        'success' => false,
                        'migrate' => $migrateOutput,
                        'message' => 'Migraciones OK, pero crear el enlace simbólico falló. Verifica permisos de archivo y rutas.',
                        'storage' => $storageOutput,
                    ], 500);
                }
            }

            return response()->json([
                'success' => true,
                'migrate' => $migrateOutput,
                'storage' => $storageOutput,
            ]);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    })->name('sistema.setup');

    Route::post('/migraciones/ejecutar', function () {
        if (! app()->environment('local')) {
            abort(403, 'Acceso denegado');
        }
        try {
            Artisan::call('migrate', ['--force' => true]);

            return response()->json(['success' => true, 'output' => Artisan::output()]);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    });

    Route::post('/storage-link', function () {
        if (! app()->environment('local')) {
            abort(403, 'Acceso denegado');
        }
        try {
            Artisan::call('storage:link');

            return response()->json(['success' => true, 'output' => Artisan::output()]);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    })->name('storage.link');

    Route::post('/limpiar-cache', function () {
        try {
            Artisan::call('cache:clear');
            Artisan::call('config:clear');
            Artisan::call('route:clear');
            Artisan::call('view:clear');

            return response()->json(['success' => true, 'output' => Artisan::output()]);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    })->name('limpiar.cache');

    Route::post('/key-generate', function () {
        if (! app()->environment('local')) {
            abort(403, 'Acceso denegado');
        }
        try {
            Artisan::call('key:generate');

            return response()->json(['success' => true, 'output' => Artisan::output()]);
        } catch (Exception $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    })->name('key.generate');
});

// EBR - Evaluación Basada en Riesgos
Route::prefix('ebr')->name('ebr.')->middleware(['auth', 'verified'])->group(function () {
    Route::get('/', [EbrController::class, 'index'])->name('index');
    Route::post('/', [EbrController::class, 'store'])->name('store');
    Route::get('/parametros', [EbrParametrosController::class, 'index'])->name('parametros.index');
    Route::post('/parametros', [EbrParametrosController::class, 'store'])->name('parametros.store');
    Route::put('/parametros/{parametro}', [EbrParametrosController::class, 'update'])->name('parametros.update');
    Route::post('/parametros/{parametro}/activar', [EbrParametrosController::class, 'activar'])->name('parametros.activar');
    Route::get('/plantillas/{tipo}', [EbrImportacionController::class, 'plantilla'])->name('plantilla');
    Route::get('/{ejercicio}/traza', [EbrTrazaController::class, 'index'])->name('traza.index');
    Route::get('/{ejercicio}/traza/export', [EbrTrazaController::class, 'export'])->name('traza.export');
    Route::get('/{ejercicio}/traza/{categoria}/detalle', [EbrTrazaController::class, 'detalle'])->name('traza.detalle');
    Route::get('/{ejercicio}', [EbrController::class, 'show'])->name('show');
    Route::put('/{ejercicio}/observaciones', [EbrController::class, 'actualizarObservaciones'])->name('observaciones');
    Route::put('/{ejercicio}/mitigantes', [EbrController::class, 'actualizarMitigantes'])->name('mitigantes');
    Route::put('/{ejercicio}/parametros', [EbrController::class, 'actualizarParametros'])->name('parametros.actualizar');
    Route::post('/{ejercicio}/importar/{tipo}', [EbrImportacionController::class, 'prevalidar'])->name('importar.prevalidar');
    Route::post('/{ejercicio}/local/importar', [EbrImportacionController::class, 'importarLocal'])->name('importar.local');
    Route::put('/{ejercicio}/fuente-datos', [EbrController::class, 'cambiarFuente'])->name('fuente-datos');
    Route::post('/{ejercicio}/importaciones/{importacion}/confirmar', [EbrImportacionController::class, 'confirmar'])->name('importar.confirmar');
    Route::get('/{ejercicio}/importaciones/{importacion}/errores', [EbrImportacionController::class, 'errores'])->name('importar.errores');
    Route::post('/{ejercicio}/calcular', [EbrController::class, 'calcular'])->name('calcular');
    Route::post('/{ejercicio}/cerrar', [EbrController::class, 'cerrar'])->name('cerrar');
    Route::post('/{ejercicio}/reabrir', [EbrController::class, 'reabrir'])->name('reabrir');
    Route::delete('/{ejercicio}', [EbrController::class, 'destroy'])->name('destroy');
    Route::get('/{ejercicio}/excel', [EbrReporteController::class, 'excel'])->name('excel');
    Route::get('/{ejercicio}/pdf', [EbrReporteController::class, 'pdf'])->name('pdf');
});

// Auth & Settings
require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
