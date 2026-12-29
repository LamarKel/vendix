<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Al cerrar se cuenta y luego se ve lo esperado, con opción de contar otra vez: queda lo que dio el primer conteo. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('arqueos_caja', fn (Blueprint $table) => $table->decimal('primera_diferencia', 14, 2)->nullable());
    }

    public function down(): void
    {
        Schema::table('arqueos_caja', fn (Blueprint $table) => $table->dropColumn('primera_diferencia'));
    }
};
