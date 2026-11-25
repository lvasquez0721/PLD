<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sit_referencias_externas', function (Blueprint $table) {
            $table->id();
            $table->string('entidad', 20);
            $table->string('id_externo', 255);
            $table->unsignedBigInteger('id_local');
            $table->char('hash_payload', 64)->nullable();
            $table->foreignId('ultimo_lote_id')->nullable()->constrained('sit_lotes')->nullOnDelete();
            $table->timestamps();

            $table->unique(['entidad', 'id_externo']);
            $table->index(['entidad', 'id_local']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sit_referencias_externas');
    }
};
