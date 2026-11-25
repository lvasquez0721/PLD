<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebr_ejercicios', function (Blueprint $table) {
            if (! Schema::hasColumn('ebr_ejercicios', 'fuente_datos')) {
                $table->enum('fuente_datos', ['insumos', 'local'])
                    ->default('insumos')
                    ->after('estado');
            }
        });

        Schema::table('ebr_importaciones', function (Blueprint $table) {
            if (! Schema::hasColumn('ebr_importaciones', 'origen')) {
                $table->enum('origen', ['insumos', 'local'])
                    ->default('insumos')
                    ->after('tipo');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ebr_importaciones', function (Blueprint $table) {
            if (Schema::hasColumn('ebr_importaciones', 'origen')) {
                $table->dropColumn('origen');
            }
        });

        Schema::table('ebr_ejercicios', function (Blueprint $table) {
            if (Schema::hasColumn('ebr_ejercicios', 'fuente_datos')) {
                $table->dropColumn('fuente_datos');
            }
        });
    }
};
