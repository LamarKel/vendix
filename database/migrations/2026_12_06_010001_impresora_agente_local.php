<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Impresora conectada a la PC de la caja e impresa por el agente local (sin diálogo). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('impresoras', function (Blueprint $t) {
            // Nombre de la impresora en Windows; vacío = la predeterminada de esa PC.
            $t->string('nombre_sistema', 150)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('impresoras', fn (Blueprint $t) => $t->dropColumn('nombre_sistema'));
    }
};
