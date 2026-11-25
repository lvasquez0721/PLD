<?php

use App\Models\Clientes\CatIDClientesSistema;
use App\Models\Clientes\TbClientes;
use App\Models\TbAlertas;
use App\Models\TbOperaciones;
use App\Models\TbOperacionesPagos;
use App\Models\TbPagosAlertas;
use App\Models\TbReporteRegulatorioPLD;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;

beforeEach(function () {
    config(['database.connections.mysql.database' => 'PLD-UAT']);
    DB::purge('mysql');
    DB::connection('mysql')->beginTransaction();
    Storage::fake('local');
});

afterEach(function () {
    DB::connection('mysql')->rollBack();
});

function usuarioSit(): User
{
    $user = new User;
    $user->id = 1;
    $user->usuario = 'sit-sync-test';
    $user->nombre = 'SIT Sync';
    $user->email = 'sit-sync-test@pld.local';
    $user->email_verified_at = now();

    return $user;
}

function payloadClienteSit(string $sufijo, array $overrides = []): array
{
    return [
        'batch_id' => 'TEST-SIT-CLI-'.$sufijo,
        'modo' => 'upsert',
        'evaluar_riesgo' => false,
        'registros' => [
            array_merge([
                'id_externo' => 'TEST-SIT-C-'.$sufijo,
                'RFC' => 'TSIT'.substr($sufijo, 0, 6).'A1',
                'nombre' => 'CLIENTE',
                'apellidoPaterno' => 'PRUEBA',
                'apellidoMaterno' => 'SIT',
                'razonSocial' => null,
                'IDTipoPersona' => 1,
                'CURP' => null,
                'IDOcupacionGiro' => null,
                'fechaNacimiento' => '1990-01-01',
                'fechaConstitucion' => null,
                'folioMercantil' => null,
                'IDNacionalidad' => 'MX',
                'IDEstadoNacimiento' => 9,
                'Preguntas' => null,
                'ingresosEstimados' => 1000,
                'Activo' => true,
                'domicilios' => [[
                    'calle' => 'CALLE PRUEBA',
                    'noExterior' => '1',
                    'noInterior' => null,
                    'colonia' => 'CENTRO',
                    'CP' => '06000',
                    'IDEstado' => 9,
                    'municipio' => 'CUAUHTEMOC',
                    'localidad' => 'CIUDAD DE MEXICO',
                    'telefono' => '5555555555',
                ]],
            ], $overrides),
        ],
    ];
}

it('inserta un cliente por el endpoint SIT y registra el mapeo externo', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $payload = payloadClienteSit('0001');

    $response = $this->postJson('/api/sit/clientes', $payload);

    $response->assertStatus(201)
        ->assertJsonPath('success', true)
        ->assertJsonPath('data.inserted', 1);

    $cliente = TbClientes::where('RFC', $payload['registros'][0]['RFC'])->first();

    expect($cliente)->not->toBeNull()
        ->and($cliente->TipoPersona)->toBe('Cliente');

    $mapeo = CatIDClientesSistema::where('NCliente', $payload['registros'][0]['id_externo'])->first();

    expect($mapeo)->not->toBeNull()
        ->and((int) $mapeo->IDCliente)->toBe((int) $cliente->IDCliente);
});

it('reenvía el mismo lote sin duplicar clientes', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $payload = payloadClienteSit('0002');

    $this->postJson('/api/sit/clientes', $payload)->assertStatus(201);
    $segundo = $this->postJson('/api/sit/clientes', $payload);

    $segundo->assertStatus(200)
        ->assertJsonPath('meta.replay', true);

    expect(TbClientes::where('RFC', $payload['registros'][0]['RFC'])->count())->toBe(1);
});

function clienteSitPorExterno(string $idExterno): ?TbClientes
{
    $mapeo = CatIDClientesSistema::where('NCliente', $idExterno)->first();

    return $mapeo ? TbClientes::find($mapeo->IDCliente) : null;
}

function payloadOperacionSit(string $sufijo, string $clienteExterno, array $overrides = []): array
{
    return [
        'batch_id' => 'TEST-SIT-OPS-'.$sufijo,
        'modo' => 'insert_only',
        'generar_alertas' => false,
        'registros' => [
            array_merge([
                'id_externo' => 'TEST-SIT-O-'.$sufijo,
                'cliente_id_externo' => $clienteExterno,
                'FolioPoliza' => 'TEST-SIT-POL-'.$sufijo,
                'FolioEndoso' => null,
                'FechaEmision' => '2026-11-10',
                'PrimaTotal' => 1000,
                'IDMoneda' => 'MXN',
                'FechaInicioVigencia' => '2026-11-10',
                'FechaFinVigencia' => '2027-11-10',
                'GastosEmision' => 0,
                'IDFormaPago' => 1,
                'IDTipoPago' => 4,
                'PagaTercero' => false,
                'EsEndosoCancelacion' => false,
                'beneficiarios' => [],
            ], $overrides),
        ],
    ];
}

function payloadPagoSit(string $sufijo, string $clienteExterno, string $operacionExterna, array $overrides = []): array
{
    return [
        'batch_id' => 'TEST-SIT-PAG-'.$sufijo,
        'modo' => 'insert_only',
        'generar_alertas' => false,
        'registros' => [
            array_merge([
                'id_externo' => 'TEST-SIT-P-'.$sufijo,
                'operacion_id_externo' => $operacionExterna,
                'cliente_id_externo' => $clienteExterno,
                'Monto' => 500,
                'IDMoneda' => 'MXN',
                'IDFormaPago' => 1,
                'TipoCambio' => 1,
                'FechaPago' => '2026-11-10',
                'PagaTercero' => false,
                'folioPoliza' => 'TEST-SIT-POL-'.$sufijo,
                'folioEndoso' => null,
            ], $overrides),
        ],
    ];
}

function payloadAlertaSit(string $sufijo, string $clienteExterno, ?string $operacionExterna = null, ?string $pagoExterno = null, array $overrides = []): array
{
    $registro = array_merge([
        'id_externo' => 'TEST-SIT-A-'.$sufijo,
        'Patron' => 'Fraccionado',
        'Estatus' => 'Generado',
        'cliente_id_externo' => $clienteExterno,
        'operacion_id_externo' => $operacionExterna,
        'Folio' => null,
        'Cliente' => null,
        'Poliza' => null,
        'FechaDeteccion' => '2026-11-10',
        'HoraDeteccion' => '12:00:00',
        'FechaOperacion' => '2026-11-10',
        'HoraOperacion' => '12:00:00',
        'MontoOperacion' => 1000,
        'InstrumentoMonetario' => 'Efectivo',
        'Descripcion' => 'Alerta de prueba SIT',
        'Razones' => 'Razones de prueba SIT',
        'Evidencias' => '',
        'IDMoneda' => 'MXN',
    ], $overrides);

    if ($pagoExterno !== null) {
        $registro['pagos'] = [[
            'pago_id_externo' => $pagoExterno,
            'InstrumentoMonetario' => 'Efectivo',
        ]];
    }

    return [
        'batch_id' => 'TEST-SIT-ALE-'.$sufijo,
        'modo' => 'upsert',
        'emitir_reporte' => false,
        'registros' => [$registro],
    ];
}

it('actualiza un cliente existente sin duplicarlo', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $primero = payloadClienteSit('1001');
    $this->postJson('/api/sit/clientes', $primero)->assertStatus(201);

    $segundo = payloadClienteSit('1001');
    $segundo['batch_id'] = 'TEST-SIT-CLI-1001-B';
    $segundo['registros'][0]['nombre'] = 'CLIENTE ACTUALIZADO';

    $response = $this->postJson('/api/sit/clientes', $segundo);

    $response->assertStatus(201)
        ->assertJsonPath('data.updated', 1)
        ->assertJsonPath('data.inserted', 0);

    expect(TbClientes::where('RFC', $primero['registros'][0]['RFC'])->count())->toBe(1)
        ->and(TbClientes::where('RFC', $primero['registros'][0]['RFC'])->value('Nombre'))->toBe('CLIENTE ACTUALIZADO');
});

it('inserta una operación relacionada con un cliente externo', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $cliente = payloadClienteSit('2001');
    $this->postJson('/api/sit/clientes', $cliente)->assertStatus(201);

    $operacion = payloadOperacionSit('2001', 'TEST-SIT-C-2001');
    $response = $this->postJson('/api/sit/operaciones', $operacion);

    $response->assertStatus(201)
        ->assertJsonPath('data.inserted', 1);

    $modelo = TbOperaciones::where('FolioPoliza', 'TEST-SIT-POL-2001')->first();

    expect($modelo)->not->toBeNull()
        ->and((float) $modelo->PrimaTotal)->toBe(1000.0)
        ->and($modelo->IDMoneda)->toBe('MXN');
});

it('inserta un pago relacionado con una operación externa', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $this->postJson('/api/sit/clientes', payloadClienteSit('3001'))->assertStatus(201);
    $this->postJson('/api/sit/operaciones', payloadOperacionSit('3001', 'TEST-SIT-C-3001'))->assertStatus(201);

    $response = $this->postJson('/api/sit/pagos', payloadPagoSit('3001', 'TEST-SIT-C-3001', 'TEST-SIT-O-3001', [
        'folioPoliza' => 'TEST-SIT-POL-3001',
        'Monto' => 500,
    ]));

    $response->assertStatus(201)
        ->assertJsonPath('data.inserted', 1);

    $operacion = TbOperaciones::where('FolioPoliza', 'TEST-SIT-POL-3001')->first();
    $pago = TbOperacionesPagos::where('IDOperacion', $operacion->IDOperacion)->first();

    expect($pago)->not->toBeNull()
        ->and((float) $pago->Monto)->toBe(500.0);
});

it('inserta una alerta con su vínculo a pagos', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $this->postJson('/api/sit/clientes', payloadClienteSit('4001'))->assertStatus(201);
    $this->postJson('/api/sit/operaciones', payloadOperacionSit('4001', 'TEST-SIT-C-4001'))->assertStatus(201);
    $this->postJson('/api/sit/pagos', payloadPagoSit('4001', 'TEST-SIT-C-4001', 'TEST-SIT-O-4001', [
        'folioPoliza' => 'TEST-SIT-POL-4001',
    ]))->assertStatus(201);

    $response = $this->postJson('/api/sit/alertas', payloadAlertaSit('4001', 'TEST-SIT-C-4001', 'TEST-SIT-O-4001', 'TEST-SIT-P-4001'));

    $response->assertStatus(201)
        ->assertJsonPath('data.inserted', 1);

    $operacion = TbOperaciones::where('FolioPoliza', 'TEST-SIT-POL-4001')->first();
    $alerta = TbAlertas::where('IDOperacion', $operacion->IDOperacion)->where('Patron', 'Fraccionado')->first();

    expect($alerta)->not->toBeNull()
        ->and($alerta->Estatus)->toBe('Generado');

    $pago = TbOperacionesPagos::where('IDOperacion', $operacion->IDOperacion)->first();

    expect(TbPagosAlertas::where('IDRegistroAlerta', $alerta->IDRegistroAlerta)->where('IDOperacionPago', $pago->IDOperacionPago)->exists())->toBeTrue();
});

it('omite operaciones y pagos duplicados sin actualizarlos', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $this->postJson('/api/sit/clientes', payloadClienteSit('5001'))->assertStatus(201);
    $this->postJson('/api/sit/operaciones', payloadOperacionSit('5001', 'TEST-SIT-C-5001'))->assertStatus(201);
    $this->postJson('/api/sit/pagos', payloadPagoSit('5001', 'TEST-SIT-C-5001', 'TEST-SIT-O-5001', [
        'folioPoliza' => 'TEST-SIT-POL-5001',
    ]))->assertStatus(201);

    $operacionDuplicada = payloadOperacionSit('5001', 'TEST-SIT-C-5001');
    $operacionDuplicada['batch_id'] = 'TEST-SIT-OPS-5001-B';
    $operacionDuplicada['registros'][0]['PrimaTotal'] = 9999;

    $this->postJson('/api/sit/operaciones', $operacionDuplicada)
        ->assertStatus(200)
        ->assertJsonPath('data.omitted', 1)
        ->assertJsonPath('warnings.0.code', 'DUPLICADO_OMITIDO');

    $pagoDuplicado = payloadPagoSit('5001', 'TEST-SIT-C-5001', 'TEST-SIT-O-5001', [
        'folioPoliza' => 'TEST-SIT-POL-5001',
    ]);
    $pagoDuplicado['batch_id'] = 'TEST-SIT-PAG-5001-B';

    $this->postJson('/api/sit/pagos', $pagoDuplicado)
        ->assertStatus(200)
        ->assertJsonPath('data.omitted', 1);

    $operacion = TbOperaciones::where('FolioPoliza', 'TEST-SIT-POL-5001')->first();

    expect((float) $operacion->PrimaTotal)->toBe(1000.0);
});

it('procesa parcialmente un lote con registros válidos e inválidos', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $payload = payloadClienteSit('6001');
    $payload['registros'][] = [
        'id_externo' => 'TEST-SIT-C-6001-BAD',
        'IDTipoPersona' => 1,
        'IDNacionalidad' => 'MX',
        'domicilios' => [],
    ];

    $response = $this->postJson('/api/sit/clientes', $payload);

    $response->assertStatus(207)
        ->assertJsonPath('success', false)
        ->assertJsonPath('data.inserted', 1)
        ->assertJsonPath('data.failed', 1);

    expect($response->json('errors.0.record_id'))->toBe('TEST-SIT-C-6001-BAD');
});

it('rechaza referencias inexistentes', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $response = $this->postJson('/api/sit/operaciones', payloadOperacionSit('7001', 'NO-EXISTE'));

    $response->assertStatus(422)
        ->assertJsonPath('errors.0.code', 'REFERENCIA_INEXISTENTE');
});

it('rechaza un pago que excede la prima', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $this->postJson('/api/sit/clientes', payloadClienteSit('8001'))->assertStatus(201);
    $this->postJson('/api/sit/operaciones', payloadOperacionSit('8001', 'TEST-SIT-C-8001'))->assertStatus(201);

    $response = $this->postJson('/api/sit/pagos', payloadPagoSit('8001', 'TEST-SIT-C-8001', 'TEST-SIT-O-8001', [
        'folioPoliza' => 'TEST-SIT-POL-8001',
        'Monto' => 1500,
    ]));

    $response->assertStatus(422)
        ->assertJsonPath('errors.0.code', 'PAGO_EXCEDE_PRIMA');
});

it('actualiza el ciclo de vida de una alerta existente', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $this->postJson('/api/sit/clientes', payloadClienteSit('9001'))->assertStatus(201);
    $this->postJson('/api/sit/operaciones', payloadOperacionSit('9001', 'TEST-SIT-C-9001'))->assertStatus(201);
    $this->postJson('/api/sit/alertas', payloadAlertaSit('9001', 'TEST-SIT-C-9001', 'TEST-SIT-O-9001'))->assertStatus(201);

    $segundo = payloadAlertaSit('9001', 'TEST-SIT-C-9001', 'TEST-SIT-O-9001', null, [
        'Estatus' => 'Enviado',
        'Descripcion' => 'Alerta actualizada',
    ]);
    $segundo['batch_id'] = 'TEST-SIT-ALE-9001-B';

    $response = $this->postJson('/api/sit/alertas', $segundo);

    $response->assertStatus(201)
        ->assertJsonPath('data.updated', 1);

    $operacion = TbOperaciones::where('FolioPoliza', 'TEST-SIT-POL-9001')->first();
    $alerta = TbAlertas::where('IDOperacion', $operacion->IDOperacion)->where('Patron', 'Fraccionado')->first();

    expect($alerta->Estatus)->toBe('Enviado')
        ->and($alerta->Descripcion)->toBe('Alerta actualizada');
});

it('rechaza solicitudes sin token o sin habilidad', function () {
    $payload = payloadClienteSit('AUTH1');

    $this->postJson('/api/sit/clientes', $payload)->assertStatus(401);

    Sanctum::actingAs(usuarioSit(), []);
    $this->postJson('/api/sit/clientes', $payload)->assertStatus(403);
});

it('detecta un batch_id reutilizado con payload distinto', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $payload = payloadClienteSit('BATCH1');
    $this->postJson('/api/sit/clientes', $payload)->assertStatus(201);

    $payload['registros'][0]['nombre'] = 'OTRO NOMBRE';

    $this->postJson('/api/sit/clientes', $payload)
        ->assertStatus(409)
        ->assertJsonPath('errors.0.code', 'BATCH_ID_CONFLICTO');
});

it('procesa un lote de 1000 clientes', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $registros = [];

    for ($i = 1; $i <= 1000; $i++) {
        $sufijo = str_pad((string) $i, 6, '0', STR_PAD_LEFT);

        $registros[] = [
            'id_externo' => 'TEST-SIT-VOL-'.$sufijo,
            'RFC' => 'TVOL'.$sufijo.'A1',
            'nombre' => 'CLIENTE VOLUMEN '.$i,
            'apellidoPaterno' => 'PRUEBA',
            'apellidoMaterno' => 'SIT',
            'razonSocial' => null,
            'IDTipoPersona' => 1,
            'CURP' => null,
            'IDOcupacionGiro' => null,
            'fechaNacimiento' => '1990-01-01',
            'fechaConstitucion' => null,
            'folioMercantil' => null,
            'IDNacionalidad' => 'MX',
            'IDEstadoNacimiento' => 9,
            'Preguntas' => null,
            'ingresosEstimados' => 1000,
            'Activo' => true,
            'domicilios' => [[
                'calle' => 'CALLE VOLUMEN',
                'noExterior' => (string) $i,
                'noInterior' => null,
                'colonia' => 'CENTRO',
                'CP' => '06000',
                'IDEstado' => 9,
                'municipio' => 'CUAUHTEMOC',
                'localidad' => 'CIUDAD DE MEXICO',
                'telefono' => '5555555555',
            ]],
        ];
    }

    $response = $this->postJson('/api/sit/clientes', [
        'batch_id' => 'TEST-SIT-VOL-1000',
        'modo' => 'upsert',
        'evaluar_riesgo' => false,
        'registros' => $registros,
    ]);

    $response->assertStatus(201)
        ->assertJsonPath('data.received', 1000)
        ->assertJsonPath('data.inserted', 1000)
        ->assertJsonPath('data.failed', 0);

    expect(TbClientes::where('RFC', 'like', 'TVOL%')->count())->toBe(1000);
});

it('rechaza content-type distinto de application/json', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $payload = payloadClienteSit('CT1');

    $response = $this->call(
        'POST',
        '/api/sit/clientes',
        [],
        [],
        [],
        ['CONTENT_TYPE' => 'text/plain', 'HTTP_ACCEPT' => 'application/json'],
        json_encode($payload)
    );

    $response->assertStatus(415)
        ->assertJsonPath('errors.0.code', 'CONTENT_TYPE_INVALIDO');
});

it('rechaza un lote que excede el máximo configurado de registros', function () {
    config(['sit_sync.max_registros' => 2]);
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $payload = payloadClienteSit('MAX1');
    $payload['registros'][] = $payload['registros'][0];
    $payload['registros'][] = $payload['registros'][0];

    $response = $this->postJson('/api/sit/clientes', $payload);

    $response->assertStatus(422)
        ->assertJsonPath('errors.0.field', 'registros');

    config(['sit_sync.max_registros' => 1000]);
});

it('emite el reporte regulatorio cuando la alerta se marca para reportar', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $this->postJson('/api/sit/clientes', payloadClienteSit('REP1'))->assertStatus(201);
    $this->postJson('/api/sit/operaciones', payloadOperacionSit('REP1', 'TEST-SIT-C-REP1'))->assertStatus(201);

    $payload = payloadAlertaSit('REP1', 'TEST-SIT-C-REP1', 'TEST-SIT-O-REP1', null, [
        'Estatus' => 'Por reportar',
        'Patron' => 'Monto',
        'Descripcion' => 'Operación por monto',
    ]);
    $payload['emitir_reporte'] = true;

    $response = $this->postJson('/api/sit/alertas', $payload);
    $response->assertStatus(201);

    $operacion = TbOperaciones::where('FolioPoliza', 'TEST-SIT-POL-REP1')->first();
    $alerta = TbAlertas::where('IDOperacion', $operacion->IDOperacion)->where('Patron', 'Monto')->first();

    expect($alerta)->not->toBeNull()
        ->and(TbReporteRegulatorioPLD::where('IDRegistroAlerta', $alerta->IDRegistroAlerta)->exists())->toBeTrue();
});

it('consulta el estado, registros y errores de un lote', function () {
    Sanctum::actingAs(usuarioSit(), ['sit:sync']);

    $payload = payloadClienteSit('CONS1');
    $payload['registros'][] = [
        'id_externo' => 'TEST-SIT-C-CONS1-BAD',
        'IDTipoPersona' => 1,
        'IDNacionalidad' => 'MX',
        'domicilios' => [],
    ];

    $this->postJson('/api/sit/clientes', $payload)->assertStatus(207);

    $batchId = $payload['batch_id'];

    $this->getJson('/api/sit/lotes?entidad=clientes')
        ->assertStatus(200)
        ->assertJsonPath('success', true);

    $this->getJson('/api/sit/lotes/'.$batchId)
        ->assertStatus(200)
        ->assertJsonPath('data.batch_id', $batchId)
        ->assertJsonPath('data.intentos.0.estado', 'parcial');

    $this->getJson('/api/sit/lotes/'.$batchId.'/registros')
        ->assertStatus(200)
        ->assertJsonPath('meta.total', 2);

    $this->getJson('/api/sit/lotes/'.$batchId.'/errores')
        ->assertStatus(200)
        ->assertJsonPath('meta.total_errores', 1)
        ->assertJsonPath('data.0.record_id', 'TEST-SIT-C-CONS1-BAD');
});
