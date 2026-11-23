<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ebr_parametros', function (Blueprint $table) {
            $table->id();
            $table->string('version', 40)->unique();
            $table->string('nombre', 120);
            $table->boolean('activo')->default(false);
            $table->date('vigente_desde')->nullable();
            $table->json('valores');
            $table->text('notas')->nullable();
            $table->foreignId('creado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['activo', 'vigente_desde']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ebr_parametros');
    }
};
