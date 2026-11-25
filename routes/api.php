<?php

use App\Http\Controllers\AlertasController;
use App\Http\Controllers\Api\Sit\SitAlertasController;
use App\Http\Controllers\Api\Sit\SitClientesController;
use App\Http\Controllers\Api\Sit\SitLotesController;
use App\Http\Controllers\Api\Sit\SitOperacionesController;
use App\Http\Controllers\Api\Sit\SitPagosController;
use App\Http\Controllers\AuthControllerApi;
use App\Http\Controllers\CalculoInusualidadPrimaEmitidaController;
use App\Http\Controllers\ClientesControllerApi;
use App\Http\Controllers\ConfiguracionCumplimientoApiController;
use App\Http\Controllers\EstadosController;
use App\Http\Controllers\IDRRPLDController;
use App\Http\Controllers\IncisosController;
use App\Http\Controllers\ListaNegraCNSFController;
use App\Http\Controllers\ListasNegrasUIFController;
use App\Http\Controllers\OperacionesController;
use App\Http\Controllers\PagosPorCompensacionController;
use App\Http\Controllers\ParametriaController;
use App\Http\Controllers\ParametrosController;
use App\Http\Controllers\PerfilTransaccionalController;
use App\Http\Controllers\PolizasController;
use App\Http\Controllers\ReportesOpController;
use App\Http\Controllers\SolicitudesController;
use App\Http\Controllers\TipoCambioController;
use App\Http\Controllers\TotalPagosController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/user', function (Request $request) {
    return $request->user();
})->middleware('auth:sanctum');

Route::post('/login', [AuthControllerApi::class, 'login']);

/*
|--------------------------------------------------------------------------
| Sincronización masiva SIT
|--------------------------------------------------------------------------
|
| Endpoints exclusivos para SIT. Requieren token Sanctum con habilidad
| sit:sync. No sustituyen ni modifican los endpoints existentes de PLD.
|
*/
Route::prefix('sit')->middleware(['auth:sanctum', 'sit.sync', 'throttle:sit-sync'])->group(function () {
    Route::post('/clientes', [SitClientesController::class, 'store'])->name('sit.clientes.store');
    Route::post('/operaciones', [SitOperacionesController::class, 'store'])->name('sit.operaciones.store');
    Route::post('/pagos', [SitPagosController::class, 'store'])->name('sit.pagos.store');
    Route::post('/alertas', [SitAlertasController::class, 'store'])->name('sit.alertas.store');

    Route::get('/lotes', [SitLotesController::class, 'index'])->name('sit.lotes.index');
    Route::get('/lotes/{batchId}', [SitLotesController::class, 'show'])->name('sit.lotes.show');
    Route::get('/lotes/{batchId}/registros', [SitLotesController::class, 'registros'])->name('sit.lotes.registros');
    Route::get('/lotes/{batchId}/errores', [SitLotesController::class, 'errores'])->name('sit.lotes.errores');
});

// Rutas de OperacionesController
Route::post('/insertar/operacion', [OperacionesController::class, 'insertarOperacion'])->middleware('auth:sanctum');
Route::post('/insertar/operacion-pago', [OperacionesController::class, 'insertarOperacionPago'])->middleware('auth:sanctum');
Route::post('/cancelar/operacion', [OperacionesController::class, 'cancelarOperacion'])->middleware('auth:sanctum');
Route::post('/operaciones/rollback', [OperacionesController::class, 'rollbackOperacion'])->middleware('auth:sanctum');
Route::post('/pagos/rollback', [OperacionesController::class, 'rollbackPagos'])->middleware('auth:sanctum');
Route::post('/pago-individual/rollback', [OperacionesController::class, 'rollbackPagoIndividual'])->middleware('auth:sanctum');

// Ruta para inserción masiva de clientes
// Route::post('/clientes/masivo', [ClientesControllerApi::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/solicitudes/masivo', [SolicitudesController::class, 'storeMassive'])->middleware('auth:sanctum');

Route::post('/polizas/masivo', [PolizasController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/incisos/masivo', [IncisosController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/totalpagos/masivo', [TotalPagosController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/pagosporcompensacion/masivo', [PagosPorCompensacionController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/parametriapld/masivo', [ParametriaController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/calculoInusualidadPrimaEmitida/masivo', [CalculoInusualidadPrimaEmitidaController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/perfiltransaccional/masivo', [PerfilTransaccionalController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/parametros/masivo', [ParametrosController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/estados/masivo', [EstadosController::class, 'bulkInsert'])->middleware('auth:sanctum');

Route::post('/tipocambio/masivo', [TipoCambioController::class, 'storeMasivo'])->middleware('auth:sanctum');

Route::post('/idrrpld/masivo', [IDRRPLDController::class, 'bulkInsert'])->middleware('auth:sanctum');

Route::post('/alertas/masivo', [AlertasController::class, 'bulkInsert'])->middleware('auth:sanctum');

Route::post('/reportesop/masivo', [ReportesOpController::class, 'bulkInsert'])->middleware('auth:sanctum');

Route::post('/listanegracnsf/masivo', [ListaNegraCNSFController::class, 'bulkInsert'])->middleware('auth:sanctum');

Route::post('/listas-negras-uif/masivo', [ListasNegrasUIFController::class, 'bulkInsert'])->middleware('auth:sanctum');

// Ruta para guardar clientes generados desde el SIT
Route::post('/clientes/guardarCliente', [ClientesControllerApi::class, 'guardarCliente'])->middleware(['auth:sanctum']);
// Ruta para actualizar datos de cliente (PUT /clientes/{id})
Route::put('/clientes/{id}', [ClientesControllerApi::class, 'actualizarCliente'])->middleware(['auth:sanctum']);

// Configuración del correo del oficial de cumplimiento
Route::get('/configuracion/cumplimiento', [ConfiguracionCumplimientoApiController::class, 'getConfig'])->middleware(['auth:sanctum']);
Route::put('/configuracion/cumplimiento', [ConfiguracionCumplimientoApiController::class, 'actualizar'])->middleware(['auth:sanctum']);

// Ruta para obtener el listado de todos los clientes (GET /clientes)
// Route::get('/clientes', [ClientesControllerApi::class, 'index'])->middleware('auth:sanctum');

// Perfil Transaccional BICV-----------------------------------------------------------------------------------------------------------------------
// use App\Http\Controllers\PerfilTransaccionalController;
Route::post('/perfil-transaccional/buscar', [PerfilTransaccionalController::class, 'buscar']); // Buscar registros (por fecha, nombre, etc.)

// Listas Negras BICV-----------------------------------------------------------------------------------------------------------------------
use App\Http\Controllers\ListaNegraController;

Route::post('/lista-negra/buscar', [ListaNegraController::class, 'buscar']); // Buscar en la lista negra

// ------------------------------------------------------------------------------------------------------------------------------------------------

Route::post('/api-login', function (Request $request) {
    $request->validate([
        'usuario' => 'required|string',
        'contraseña' => 'required|string',
    ]);

    $credentials = [
        'usuario' => $request->usuario,
        'password' => $request->contraseña,
    ];

    if (Auth::attempt($credentials)) {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $token = $user->createToken('API Token')->plainTextToken;

        return response()->json([
            'success' => true,
            'user' => $user,
            'token' => $token,
        ]);
    }

    return response()->json([
        'success' => false,
        'message' => 'Credenciales incorrectas.',
    ], 401);
});

use App\Http\Controllers\ListasNegrasControllerApi;

// Ruta para consultar listas negras por IDCliente (Consulta cruzada UIF y CNSF)
Route::post('/listas-negras/consultar-por-cliente', [ListasNegrasControllerApi::class, 'getConsultaListasByIDCliente'])->middleware(['auth:sanctum']);

Route::post('/migraciones/ejecutar', function () {
    if (! app()->environment('local')) {
        abort(403, 'Acceso denegado');
    }
    try {
        Artisan::call('migrate', ['--force' => true]);

        return response()->json(['success' => true, 'output' => Artisan::output()]);
    } catch (\Exception $e) {
        return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
    }
});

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
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Excepción: '.$e->getMessage(),
        ], 500);
    }
});

Route::post('/storage-link', function () {
    try {
        // Validación previa: asegurarse que el target 'storage' existe y es accesible
        $storagePath = public_path('storage');
        $targetPath = storage_path('app/public');

        if (is_link($storagePath)) {
            // Ya existe un enlace simbólico, verificar que apunta correctamente
            if (readlink($storagePath) !== $targetPath) {
                return response()->json([
                    'success' => false,
                    'message' => "El enlace simbólico 'public/storage' existe pero apunta a '".readlink($storagePath)."', no a '$targetPath'.",
                ], 500);
            }

            return response()->json([
                'success' => true,
                'output' => "'public/storage' ya existe y apunta correctamente.",
            ]);
        } elseif (file_exists($storagePath)) {
            // Ya existe una carpeta/archivo (no link)
            return response()->json([
                'success' => false,
                'message' => "'public/storage' ya existe pero no es un enlace simbólico. Eliminarlo manualmente y vuelve a intentar.",
            ], 500);
        }

        if (! file_exists($targetPath)) {
            return response()->json([
                'success' => false,
                'message' => "El directorio target '$targetPath' no existe.",
            ], 500);
        }

        // Intentar crear el enlace simbólico usando Artisan
        Artisan::call('storage:link');

        if (is_link($storagePath) && readlink($storagePath) === $targetPath) {
            return response()->json([
                'success' => true,
                'output' => 'Enlace simbólico creado exitosamente.',
            ]);
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Intento de crear el enlace simbólico falló. Verifica permisos de archivo y rutas.',
            ], 500);
        }
    } catch (\Exception $e) {
        return response()->json([
            'success' => false,
            'message' => 'Excepción: '.$e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ], 500);
    }
});
