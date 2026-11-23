<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ebr_trazas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ejercicio_id')->constrained('ebr_ejercicios')->cascadeOnDelete();
            $table->string('categoria', 40);
            $table->foreignId('parametros_version_id')
                ->nullable()
                ->constrained('ebr_parametros')
                ->nullOnDelete();
            $table->string('hash_calculo', 64);
            $table->json('contenido');
            $table->json('archivos')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['ejercicio_id', 'categoria', 'hash_calculo'], 'ebr_trazas_unica');
            $table->index(['ejercicio_id', 'categoria', 'created_at'], 'ebr_trazas_consulta');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebr_trazas');
    }
};
