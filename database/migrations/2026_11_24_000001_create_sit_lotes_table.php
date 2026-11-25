<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sit_lotes', function (Blueprint $table) {
            $table->id();
            $table->string('batch_id', 64);
            $table->unsignedInteger('intento')->default(1);
            $table->string('entidad', 20)->index();
            $table->string('estado', 20)->default('recibido')->index();
            $table->string('modo', 20)->nullable();
            $table->char('payload_hash', 64);
            $table->unsignedInteger('recibidos')->default(0);
            $table->unsignedInteger('procesados')->default(0);
            $table->unsignedInteger('insertados')->default(0);
            $table->unsignedInteger('actualizados')->default(0);
            $table->unsignedInteger('omitidos')->default(0);
            $table->unsignedInteger('fallidos')->default(0);
            $table->json('errores_resumen')->nullable();
            $table->json('resumen')->nullable();
            $table->string('archivo_payload')->nullable();
            $table->foreignId('usuario_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('ip', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('iniciado_at')->nullable();
            $table->timestamp('finalizado_at')->nullable();
            $table->decimal('tiempo_ms', 10, 2)->nullable();
            $table->timestamps();

            $table->unique(['batch_id', 'intento']);
            $table->index(['entidad', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sit_lotes');
    }
};
