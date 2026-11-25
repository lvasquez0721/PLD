<?php

use App\Models\Ebr\EbrAlerta;
use App\Models\Ebr\EbrEjercicio;
use App\Models\Ebr\EbrImportacion;
use App\Models\Ebr\EbrPoliza;
use App\Models\User;
use App\Services\Ebr\DatosLocalesEbr;
use App\Services\Ebr\ImportadorEbr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function ebrLocalUsuario(): User
{
    $role = Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);

    $user = User::forceCreate([
        'usuario' => 'local-ebr',
        'nombre' => 'Local',
        'apellido_p' => 'EBR',
        'apellido_m' => '',
        'email' => 'local-ebr@example.test',
        'password' => 'password',
        'email_verified_at' => now(),
    ]);

    $user->assignRole($role);

    return $user;
}

function ebrLocalEjercicio(array $overrides = []): EbrEjercicio
{
    return EbrEjercicio::create(array_merge([
        'anio' => 2026,
        'nombre' => 'EBR 2026',
        'fecha_inicio' => '2026-01-01',
        'fecha_fin' => '2026-12-31',
        'estado' => 'borrador',
        'fuente_datos' => 'local',
        'version_metodologia' => '2025',
        'mitigantes' => config('ebr.mitigantes'),
    ], $overrides));
}

function ebrLocalCatalogos(): array
{
    DB::table('catTipoPersona')->insertOrIgnore([
        ['IDTipoPersona' => 1, 'TipoPersona' => 'Persona Física', 'created_at' => now(), 'updated_at' => now()],
        ['IDTipoPersona' => 2, 'TipoPersona' => 'Persona Moral', 'created_at' => now(), 'updated_at' => now()],
    ]);

    $ocupacionId = DB::table('catOcupacionesGiros')->insertGetId([
        'CVE_GIRO' => '0100008',
        'OcupacionGiro' => 'Agricultor',
        'NivelRiesgo' => 'Bajo',
    ]);

    return ['ocupacion' => $ocupacionId];
}

function ebrLocalCliente(array $overrides = []): int
{
    $catalogos = ebrLocalCatalogos();

    return DB::table('tbClientes')->insertGetId(array_merge([
        'RFC' => 'XAXX010101000',
        'CURP' => 'XAXX010101HDFXXX01',
        'Nombre' => 'Juan',
        'ApellidoPaterno' => 'Pérez',
        'ApellidoMaterno' => 'López',
        'RazonSocial' => null,
        'IDTipoPersona' => 1,
        'IDOcupacionGiro' => $catalogos['ocupacion'],
        'FechaNacimiento' => '1980-05-10',
        'FechaConstitucion' => null,
        'CoincideEnListasNegras' => 0,
        'EsPPEActivo' => 0,
        'IDNacionalidad' => 1,
        'IDEstadoNacimiento' => 1,
        'Activo' => 1,
        'TipoPersona' => 'Cliente',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides), 'IDCliente');
}

function ebrLocalOperacion(int $clienteId, array $overrides = []): int
{
    return DB::table('tbOperaciones')->insertGetId(array_merge([
        'IDCliente' => $clienteId,
        'IDMoneda' => 'MXN',
        'FolioPoliza' => 'POL-LOCAL-1',
        'FolioEndoso' => null,
        'FechaEmision' => '2026-03-15',
        'FechaInicioVigencia' => '2026-03-15',
        'FechaFinVigencia' => '2027-03-14',
        'PrimaTotal' => 1000,
        'GastosEmision' => 0,
        'NombreAgente' => null,
        'APaternoAgente' => null,
        'AMaternoAgente' => null,
        'RazonSocialAgente' => '',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides), 'IDOperacion');
}

function ebrLocalPago(int $operacionId, int $clienteId, array $overrides = []): void
{
    DB::table('tbOperacionesPagos')->insert(array_merge([
        'IDOperacion' => $operacionId,
        'IDCliente' => $clienteId,
        'Monto' => 500,
        'IDMoneda' => 'MXN',
        'TipoCambio' => 1,
        'FechaPago' => '2026-03-20',
        'folioPoliza' => 'POL-LOCAL-1',
        'created_at' => now(),
        'updated_at' => now(),
    ], $overrides));
}

function ebrLocalPrepararDatos(): array
{
    $clienteId = ebrLocalCliente();

    DB::table('tbClientesDomicilio')->insert([
        'IDCliente' => $clienteId,
        'Calle' => 'Calle 1',
        'IDEstado' => 22,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    $emision = ebrLocalOperacion($clienteId);
    $endoso = ebrLocalOperacion($clienteId, [
        'FolioEndoso' => 'END-LOCAL-1',
        'FechaEmision' => '2026-06-15',
        'PrimaTotal' => 500,
    ]);
    $fueraPeriodo = ebrLocalOperacion($clienteId, [
        'FolioPoliza' => 'POL-2025',
        'FechaEmision' => '2025-12-31',
    ]);

    ebrLocalPago($emision, $clienteId);
    ebrLocalPago($emision, $clienteId, ['Monto' => 300]);

    DB::table('tbAlertas')->insert([
        'Patron' => 'Fraccionado',
        'IDCliente' => $clienteId,
        'Cliente' => 'Juan Pérez López',
        'Poliza' => 'POL-LOCAL-1',
        'IDOperacion' => $emision,
        'FechaDeteccion' => '2026-04-10',
        'MontoOperacion' => 5000,
        'InstrumentoMonetario' => 'Transferencia',
        'Agente' => 'Agente Local',
        'Estatus' => 'Enviado',
        'Descripcion' => 'Pago fraccionado',
        'Razones' => 'Dos exhibiciones',
        'IDMoneda' => 'MXN',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    DB::table('tbAlertas')->insert([
        'Patron' => 'Monto',
        'IDCliente' => $clienteId,
        'Cliente' => 'Juan Pérez López',
        'Poliza' => 'POL-2025',
        'IDOperacion' => $fueraPeriodo,
        'FechaDeteccion' => '2025-12-01',
        'MontoOperacion' => 1000,
        'Estatus' => 'Enviado',
        'IDMoneda' => 'MXN',
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return compact('clienteId', 'emision', 'endoso', 'fueraPeriodo');
}

test('extrae clientes y alertas locales del periodo y reimporta sin duplicar', function () {
    $ejercicio = ebrLocalEjercicio();
    ebrLocalPrepararDatos();

    $datos = app(DatosLocalesEbr::class);
    $resumen = $datos->resumen($ejercicio);

    expect($resumen['operaciones'])->toBe(2)
        ->and($resumen['alertas'])->toBe(1);

    $filasClientes = $datos->clientes($ejercicio);
    expect($filasClientes)->toHaveCount(2);

    $importacionClientes = app(ImportadorEbr::class)->importarLocal($ejercicio, 'clientes', $filasClientes, null);
    expect($importacionClientes->estado)->toBe('importado')
        ->and($importacionClientes->origen)->toBe('local');

    $emision = EbrPoliza::where('folio_endoso', null)->where('no_poliza', 'POL-LOCAL-1')->first();
    $endoso = EbrPoliza::where('folio_endoso', 'END-LOCAL-1')->first();

    expect($emision)->not->toBeNull()
        ->and($emision->tipo_movimiento)->toBe('Emisión')
        ->and($emision->estado)->toBe('Querétaro')
        ->and($emision->canal)->toBe('Interno')
        ->and($emision->agente)->toBe('0-Agente Directo')
        ->and($emision->categoria_pld)->toBe('Sin coincidencia en listas')
        ->and($emision->grupo_producto)->toBe('Otro')
        ->and((float) $emision->prima_total)->toBe(1000.0)
        ->and($emision->num_operaciones_entrada)->toBe(2)
        ->and((float) $emision->edad)->toBeGreaterThan(45.0)
        ->and($endoso)->not->toBeNull()
        ->and($endoso->tipo_movimiento)->toBe('Endoso')
        ->and($endoso->folio_endoso)->toBe('END-LOCAL-1');

    $filasAlertas = $datos->alertas($ejercicio);
    expect($filasAlertas)->toHaveCount(1);

    $importacionAlertas = app(ImportadorEbr::class)->importarLocal($ejercicio, 'alertas', $filasAlertas, null);
    expect($importacionAlertas->estado)->toBe('importado');

    $alerta = EbrAlerta::first();
    expect($alerta)->not->toBeNull()
        ->and($alerta->patron)->toBe('Fraccionado')
        ->and($alerta->no_poliza)->toBe('POL-LOCAL-1')
        ->and($alerta->procedio)->toBeTrue()
        ->and($alerta->moneda)->toBe('MXN')
        ->and($alerta->num_operaciones)->toBe(2);

    app(ImportadorEbr::class)->importarLocal($ejercicio, 'clientes', $filasClientes, null);
    app(ImportadorEbr::class)->importarLocal($ejercicio, 'alertas', $filasAlertas, null);

    expect(EbrPoliza::count())->toBe(2)
        ->and(EbrAlerta::count())->toBe(1)
        ->and(EbrImportacion::where('origen', 'local')->count())->toBe(4);
});

test('marca como importacion local el origen y conserva moneda extranjera', function () {
    $ejercicio = ebrLocalEjercicio();
    $clienteId = ebrLocalCliente(['RFC' => 'ABC010101AB1', 'CURP' => null]);
    ebrLocalOperacion($clienteId, [
        'FolioPoliza' => 'POL-USD',
        'IDMoneda' => 'USD',
        'FechaEmision' => '2026-02-01',
        'PrimaTotal' => 100,
    ]);

    $filas = app(DatosLocalesEbr::class)->clientes($ejercicio);
    app(ImportadorEbr::class)->importarLocal($ejercicio, 'clientes', $filas, null);

    $poliza = EbrPoliza::where('no_poliza', 'POL-USD')->first();

    expect($poliza->moneda)->toBe('USD')
        ->and((float) $poliza->tipo_cambio)->toBe(1.0)
        ->and(EbrImportacion::where('tipo', 'clientes')->first()->origen)->toBe('local');
});

test('importa clientes y alertas locales desde el controlador', function () {
    $user = ebrLocalUsuario();
    $ejercicio = ebrLocalEjercicio();
    ebrLocalPrepararDatos();

    $this->actingAs($user)
        ->post(route('ebr.importar.local', $ejercicio))
        ->assertRedirect(route('ebr.show', $ejercicio))
        ->assertSessionHas('toast');

    expect(EbrPoliza::count())->toBe(2)
        ->and(EbrAlerta::count())->toBe(1)
        ->and(EbrImportacion::where('origen', 'local')->count())->toBe(2);
});

test('no permite importar local si la fuente es insumos', function () {
    $user = ebrLocalUsuario();
    $ejercicio = ebrLocalEjercicio(['fuente_datos' => 'insumos']);
    ebrLocalPrepararDatos();

    $this->actingAs($user)
        ->post(route('ebr.importar.local', $ejercicio))
        ->assertSessionHas('toast');

    expect(EbrPoliza::count())->toBe(0)
        ->and(EbrAlerta::count())->toBe(0);
});

test('crea el ejercicio con fuente local y permite cambiarla mientras esta en borrador', function () {
    $user = ebrLocalUsuario();

    $this->actingAs($user)
        ->post(route('ebr.store'), [
            'anio' => 2027,
            'fecha_inicio' => '2027-01-01',
            'fecha_fin' => '2027-12-31',
            'fuente_datos' => 'local',
        ])
        ->assertSessionHasNoErrors();

    $ejercicio = EbrEjercicio::where('anio', 2027)->first();
    expect($ejercicio->fuente_datos)->toBe('local');

    $this->actingAs($user)
        ->put(route('ebr.fuente-datos', $ejercicio), ['fuente_datos' => 'insumos'])
        ->assertSessionHas('toast');

    expect($ejercicio->fresh()->fuente_datos)->toBe('insumos');
});
