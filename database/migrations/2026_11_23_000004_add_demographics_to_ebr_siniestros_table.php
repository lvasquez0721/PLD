<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ebr_polizas', function (Blueprint $table) {
            if (! Schema::hasColumn('ebr_polizas', 'estado_operacion')) {
                $table->string('estado_operacion', 120)->nullable()->after('estado');
            }
        });

        Schema::table('ebr_siniestros', function (Blueprint $table) {
            if (! Schema::hasColumn('ebr_siniestros', 'tipo_persona')) {
                $table->string('tipo_persona', 20)->nullable()->after('canal');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'edad')) {
                $table->decimal('edad', 5, 2)->nullable()->after('tipo_persona');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'antiguedad_relacion_anios')) {
                $table->decimal('antiguedad_relacion_anios', 6, 2)->nullable()->after('edad');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'antiguedad_empresa_anios')) {
                $table->decimal('antiguedad_empresa_anios', 6, 2)->nullable()->after('antiguedad_relacion_anios');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'ocupacion_giro')) {
                $table->string('ocupacion_giro', 255)->nullable()->after('antiguedad_empresa_anios');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'actividad_nivel_riesgo')) {
                $table->unsignedTinyInteger('actividad_nivel_riesgo')->nullable()->after('ocupacion_giro');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'actividad_agrupada')) {
                $table->string('actividad_agrupada', 120)->nullable()->after('actividad_nivel_riesgo');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'categoria_pld')) {
                $table->string('categoria_pld', 120)->nullable()->after('actividad_agrupada');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'lista_riesgo')) {
                $table->unsignedTinyInteger('lista_riesgo')->nullable()->after('categoria_pld');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'agente')) {
                $table->string('agente', 255)->nullable()->after('lista_riesgo');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'pais_nacionalidad')) {
                $table->string('pais_nacionalidad', 120)->nullable()->after('agente');
            }
            if (! Schema::hasColumn('ebr_siniestros', 'estado_operacion')) {
                $table->string('estado_operacion', 120)->nullable()->after('pais_nacionalidad');
            }
        });
    }

    public function down(): void
    {
        Schema::table('ebr_siniestros', function (Blueprint $table) {
            $table->dropColumn([
                'tipo_persona',
                'edad',
                'antiguedad_relacion_anios',
                'antiguedad_empresa_anios',
                'ocupacion_giro',
                'actividad_nivel_riesgo',
                'actividad_agrupada',
                'categoria_pld',
                'lista_riesgo',
                'agente',
                'pais_nacionalidad',
                'estado_operacion',
            ]);
        });

        Schema::table('ebr_polizas', function (Blueprint $table) {
            $table->dropColumn('estado_operacion');
        });
    }
};
