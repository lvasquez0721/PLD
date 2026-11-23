<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebr_ejercicios', function (Blueprint $table) {
            $table->foreignId('parametros_version_id')
                ->nullable()
                ->after('version_metodologia')
                ->constrained('ebr_parametros')
                ->nullOnDelete();
            $table->json('parametros')->nullable()->after('parametros_version_id');
            $table->string('hash_calculo', 64)->nullable()->after('parametros');
            $table->boolean('requiere_recalculo')->default(false)->after('hash_calculo');
        });
    }

    public function down(): void
    {
        Schema::table('ebr_ejercicios', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parametros_version_id');
            $table->dropColumn(['parametros', 'hash_calculo', 'requiere_recalculo']);
        });
    }
};
