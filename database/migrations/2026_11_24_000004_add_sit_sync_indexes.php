<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Índices no destructivos para las búsquedas de la sincronización SIT.
     * No cambian columnas, tipos ni datos existentes.
     */
    public function up(): void
    {
        $this->crearIndiceSiNoExiste('tbClientes', 'tbclientes_rfc_index', 'CREATE INDEX tbclientes_rfc_index ON tbClientes (RFC)');
        $this->crearIndiceSiNoExiste('catIDClientesSistema', 'catidclientessistema_idsistema_ncliente_index', 'CREATE INDEX catidclientessistema_idsistema_ncliente_index ON catIDClientesSistema (IDSistema, NCliente)');
        $this->crearIndiceSiNoExiste('tbAlertas', 'tbalertas_idoperacion_patron_index', 'CREATE INDEX tbalertas_idoperacion_patron_index ON tbAlertas (IDOperacion, Patron)');
        $this->crearIndiceSiNoExiste('tbAlertas', 'tbalertas_idcliente_patron_index', 'CREATE INDEX tbalertas_idcliente_patron_index ON tbAlertas (IDCliente, Patron)');
        $this->crearIndiceSiNoExiste('tbPagosAlertas', 'tbpagosalerta_idregistroalerta_idoperacionpago_index', 'CREATE INDEX tbpagosalerta_idregistroalerta_idoperacionpago_index ON tbPagosAlertas (IDRegistroAlerta, IDOperacionPago)');
    }

    public function down(): void
    {
        $this->eliminarIndiceSiExiste('tbClientes', 'tbclientes_rfc_index');
        $this->eliminarIndiceSiExiste('catIDClientesSistema', 'catidclientessistema_idsistema_ncliente_index');
        $this->eliminarIndiceSiExiste('tbAlertas', 'tbalertas_idoperacion_patron_index');
        $this->eliminarIndiceSiExiste('tbAlertas', 'tbalertas_idcliente_patron_index');
        $this->eliminarIndiceSiExiste('tbPagosAlertas', 'tbpagosalerta_idregistroalerta_idoperacionpago_index');
    }

    private function crearIndiceSiNoExiste(string $tabla, string $indice, string $sql): void
    {
        if (! Schema::hasTable($tabla) || $this->existeIndice($tabla, $indice)) {
            return;
        }

        try {
            DB::statement($sql);
        } catch (Throwable $e) {
            // Si el índice ya existe o el motor no permite crearlo, no se bloquea la migración.
            Log::warning("[SIT sync] No se pudo crear el índice {$indice} en {$tabla}: ".$e->getMessage());
        }
    }

    private function eliminarIndiceSiExiste(string $tabla, string $indice): void
    {
        if (! Schema::hasTable($tabla) || ! $this->existeIndice($tabla, $indice)) {
            return;
        }

        try {
            DB::statement("DROP INDEX `{$indice}` ON `{$tabla}`");
        } catch (Throwable $e) {
            Log::warning("[SIT sync] No se pudo eliminar el índice {$indice} en {$tabla}: ".$e->getMessage());
        }
    }

    private function existeIndice(string $tabla, string $indice): bool
    {
        return DB::table('information_schema.statistics')
            ->where('table_schema', DB::getDatabaseName())
            ->where('table_name', $tabla)
            ->where('index_name', $indice)
            ->exists();
    }
};
