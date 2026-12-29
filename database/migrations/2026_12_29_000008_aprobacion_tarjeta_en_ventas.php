<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Número de aprobación del voucher (varios, separados por coma, si pagaron con más de una tarjeta). */
    public function up(): void
    {
        Schema::table('ventas', fn (Blueprint $table) => $table->string('aprobacion_tarjeta', 300)->nullable());
    }

    public function down(): void
    {
        Schema::table('ventas', fn (Blueprint $table) => $table->dropColumn('aprobacion_tarjeta'));
    }
};
