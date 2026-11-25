<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sit_lote_registros', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lote_id')->constrained('sit_lotes')->cascadeOnDelete();
            $table->unsignedInteger('indice');
            $table->string('id_externo', 255)->nullable()->index();
            $table->unsignedBigInteger('id_local')->nullable();
            $table->string('accion', 20);
            $table->char('payload_hash', 64)->nullable();
            $table->json('errores')->nullable();
            $table->json('warnings')->nullable();
            $table->json('datos')->nullable();
            $table->timestamps();

            $table->unique(['lote_id', 'indice']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sit_lote_registros');
    }
};
