<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

class CreateSitToken extends Command
{
    protected $signature = 'sit:token
                            {usuario : Usuario o correo del usuario dedicado a SIT}
                            {--name=SIT : Nombre del token}
                            {--revoke : Revoca los tokens previos con el mismo nombre antes de crear uno nuevo}';

    protected $description = 'Crea o rota el token Sanctum con habilidad sit:sync para la integración SIT.';

    public function handle(): int
    {
        $identificador = (string) $this->argument('usuario');
        $nombreToken = (string) $this->option('name');

        $user = User::query()
            ->where('usuario', $identificador)
            ->orWhere('email', $identificador)
            ->first();

        if (! $user) {
            $this->error("No se encontró un usuario con usuario o correo '{$identificador}'.");

            return self::FAILURE;
        }

        if ($this->option('revoke')) {
            $revocados = $user->tokens()->where('name', $nombreToken)->delete();
            $this->info("Tokens revocados: {$revocados}");
        }

        $token = $user->createToken($nombreToken, [(string) config('sit_sync.ability', 'sit:sync')]);

        if (! $user->hasRole('Servidor')) {
            $this->warn('El usuario no tiene el rol "Servidor". El token funciona por la habilidad sit:sync, pero se recomienda asignarle ese rol.');
        }

        $this->info('Token creado correctamente. Guárdalo ahora; no se volverá a mostrar:');
        $this->line($token->plainTextToken);

        return self::SUCCESS;
    }
}
