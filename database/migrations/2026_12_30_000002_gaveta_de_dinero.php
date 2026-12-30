<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('impresoras', fn (Blueprint $table) => $table->boolean('abre_gaveta')->default(false));
        // Aperturas a mano, sin cobro de por medio: las ve el dueño en el arqueo.
        Schema::table('arqueos_caja', fn (Blueprint $table) => $table->unsignedInteger('gaveta_sin_venta')->default(0));
    }

    public function down(): void
    {
        Schema::table('impresoras', fn (Blueprint $table) => $table->dropColumn('abre_gaveta'));
        Schema::table('arqueos_caja', fn (Blueprint $table) => $table->dropColumn('gaveta_sin_venta'));
    }
};
