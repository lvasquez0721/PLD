<?php

use App\Models\Ebr\EbrEjercicio;
use App\Models\User;
use App\Services\Ebr\ParametrosEbr;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function parametrosEbrUsuario(): User
{
    $role = Role::firstOrCreate(['name' => 'Administrador', 'guard_name' => 'web']);

    $user = User::forceCreate([
        'usuario' => 'parametros-ebr',
        'nombre' => 'Parámetros',
        'apellido_p' => 'EBR',
        'apellido_m' => '',
        'email' => 'parametros-ebr@example.test',
        'password' => 'password',
        'email_verified_at' => now(),
    ]);

    $user->assignRole($role);

    return $user;
}

function parametrosEbrEjercicio(array $overrides = []): EbrEjercicio
{
    return EbrEjercicio::create(array_merge([
        'anio' => 2025,
        'nombre' => 'EBR 2025',
        'fecha_inicio' => '2025-01-01',
        'fecha_fin' => '2025-12-31',
        'estado' => 'borrador',
        'version_metodologia' => '2025',
        'parametros' => app(ParametrosEbr::class)->desdeConfig(),
    ], $overrides));
}

test('crea una version de parametros con los valores por defecto', function () {
    $user = parametrosEbrUsuario();
    $valores = app(ParametrosEbr::class)->desdeConfig();

    $this->actingAs($user)
        ->post(route('ebr.parametros.store'), [
            'version' => '2026.1',
            'nombre' => 'Metodología EBR 2026.1',
            'vigente_desde' => '2026-01-01',
            'activo' => true,
            'valores' => $valores,
        ])
        ->assertSessionHasNoErrors();

    $this->assertDatabaseHas('ebr_parametros', [
        'version' => '2026.1',
        'activo' => true,
    ]);
});

test('actualiza los parametros del ejercicio y marca recalculo', function () {
    $user = parametrosEbrUsuario();
    $ejercicio = parametrosEbrEjercicio(['resultados' => ['elementos' => []]]);
    $parametros = $ejercicio->parametros;
    $parametros['institucion']['pesos']['productos'] = 0.25;

    $this->actingAs($user)
        ->put(route('ebr.parametros.actualizar', $ejercicio), [
            'parametros' => $parametros,
        ])
        ->assertSessionHasNoErrors();

    $ejercicio->refresh();

    expect($ejercicio->parametros['institucion']['pesos']['productos'])->toBe(0.25)
        ->and($ejercicio->requiere_recalculo)->toBeTrue();
});

test('no permite modificar parametros de un ejercicio cerrado', function () {
    $user = parametrosEbrUsuario();
    $ejercicio = parametrosEbrEjercicio(['estado' => 'cerrado']);
    $parametros = $ejercicio->parametros;
    $parametros['institucion']['pesos']['productos'] = 0.25;

    $this->actingAs($user)
        ->put(route('ebr.parametros.actualizar', $ejercicio), [
            'parametros' => $parametros,
        ])
        ->assertSessionHas('toast');

    expect($ejercicio->fresh()->parametros['institucion']['pesos']['productos'])->toBe(0.2);
});

test('muestra la pagina de versiones de parametros', function () {
    $user = parametrosEbrUsuario();

    $this->actingAs($user)
        ->get(route('ebr.parametros.index'))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Ebr/Parametros')
            ->has('versiones')
            ->has('parametrosDefault')
            ->has('activo')
        );
});

test('rechaza porcentajes fuera de rango', function () {
    $user = parametrosEbrUsuario();
    $ejercicio = parametrosEbrEjercicio();
    $parametros = $ejercicio->parametros;
    $parametros['institucion']['pesos']['productos'] = 2;

    $this->actingAs($user)
        ->put(route('ebr.parametros.actualizar', $ejercicio), [
            'parametros' => $parametros,
        ])
        ->assertSessionHasErrors('parametros');
});
