<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Municipio y provincia del emisor: la Representación Impresa de un e-CF los exige en el bloque
 * del emisor (Informe Técnico e-CF, DGII, 18.2.1).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->string('municipio', 100)->nullable()->after('direccion');
            $table->string('provincia', 100)->nullable()->after('municipio');
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['municipio', 'provincia']);
        });
    }
};
