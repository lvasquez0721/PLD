<?php

use App\Models\Ebr\EbrEjercicio;
use App\Models\Ebr\EbrImportacion;
use App\Models\Ebr\EbrPoliza;
use App\Models\User;
use App\Services\Ebr\CalculadoraEbr;
use App\Services\Ebr\ParametrosEbr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function trazaEbrUsuario(): User
{
    $role = Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);

    $user = User::forceCreate([
        'usuario' => 'traza-ebr',
        'nombre' => 'Traza',
        'apellido_p' => 'EBR',
        'apellido_m' => '',
        'email' => 'traza-ebr@example.test',
        'password' => 'password',
        'email_verified_at' => now(),
    ]);

    $user->assignRole($role);

    return $user;
}

function trazaEbrEjercicio(array $overrides = []): EbrEjercicio
{
    return EbrEjercicio::create(array_merge([
        'anio' => 2025,
        'nombre' => 'EBR 2025',
        'fecha_inicio' => '2025-01-01',
        'fecha_fin' => '2025-12-31',
        'estado' => 'borrador',
        'version_metodologia' => '2025',
        'parametros' => app(ParametrosEbr::class)->desdeConfig(),
        'mitigantes' => config('ebr.mitigantes'),
    ], $overrides));
}

function trazaEbrPoliza(EbrEjercicio $ejercicio, array $overrides = []): EbrPoliza
{
    return EbrPoliza::create(array_merge([
        'ejercicio_id' => $ejercicio->id,
        'no_poliza' => 'POL-2025-000001',
        'id_operacion' => 'OP-2025-000001',
        'folio_endoso' => null,
        'tipo_movimiento' => 'Emisión',
        'no_cliente' => '1001',
        'tipo_persona' => 'Persona Física',
        'fecha_nacimiento' => '1980-05-10',
        'fecha_primera_relacion' => '2020-01-15',
        'edad' => 45,
        'antiguedad_relacion_anios' => 5,
        'actividad_nivel_riesgo' => 1,
        'estado' => 'Querétaro',
        'pais_nacionalidad' => 'México',
        'categoria_pld' => 'Sin coincidencia en listas',
        'lista_riesgo' => 1,
        'canal' => 'Interno',
        'grupo_producto' => 'Agrícola',
        'prima_total' => 1000,
        'moneda' => 'MXN',
        'tipo_cambio' => 1,
        'fecha_emision' => '2025-01-10',
        'num_operaciones_entrada' => 10,
        'excluida' => false,
    ], $overrides));
}

test('genera traza y detalle para las ocho categorias', function () {
    $ejercicio = trazaEbrEjercicio();
    trazaEbrPoliza($ejercicio);

    $resultado = app(CalculadoraEbr::class)->calcular($ejercicio);
    $traza = $resultado['traza'];
    $categorias = collect($traza['categorias']);

    expect($categorias)->toHaveCount(8)
        ->and($categorias->pluck('clave')->all())->toContain(
            'resumen',
            'productos',
            'clientes',
            'paises',
            'canales',
            'transacciones',
            'mitigantes',
            'institucion',
        )
        ->and($resultado['detalles'])->toHaveKey('clientes')
        ->and($resultado['detalles']['clientes']['filas'])->not->toBeEmpty();

    $clientes = $categorias->firstWhere('clave', 'clientes');
    $titulos = collect($clientes['pasos'])->pluck('titulo')->implode(' | ');

    expect($titulos)->toContain('Tabla de rangos de edad');
});

test('persiste una traza por categoria al calcular desde el controlador', function () {
    $user = trazaEbrUsuario();
    $ejercicio = trazaEbrEjercicio();
    trazaEbrPoliza($ejercicio);

    EbrImportacion::create([
        'ejercicio_id' => $ejercicio->id,
        'tipo' => 'clientes',
        'nombre_archivo' => 'clientes.csv',
        'total_filas' => 1,
        'filas_validas' => 1,
        'filas_error' => 0,
        'estado' => 'importado',
    ]);

    $this->actingAs($user)
        ->post(route('ebr.calcular', $ejercicio))
        ->assertRedirect(route('ebr.show', $ejercicio));

    $ejercicio->refresh();

    expect($ejercicio->hash_calculo)->not->toBeNull()
        ->and($ejercicio->trazas()->count())->toBe(8);

    $this->assertDatabaseHas('ebr_trazas', [
        'ejercicio_id' => $ejercicio->id,
        'categoria' => 'clientes',
    ]);

    $this->actingAs($user)
        ->get(route('ebr.traza.index', $ejercicio))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Ebr/Traza')
            ->where('categoriaActual', 'resumen')
            ->has('categorias', 8)
            ->has('traza.pasos')
        );
});
