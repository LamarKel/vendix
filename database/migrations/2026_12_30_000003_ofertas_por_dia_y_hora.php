<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('promociones', function (Blueprint $table) {
            $table->json('dias')->nullable(); // 1 = lunes ... 7 = domingo; null = todos
            $table->time('hora_inicio')->nullable();
            $table->time('hora_fin')->nullable();
        });

        // La oferta vale por la hora en que se pidió, aunque se cobre después.
        Schema::table('comanda_detalles', fn (Blueprint $table) => $table->timestamp('pedido_en')->nullable());
        DB::statement('UPDATE comanda_detalles SET pedido_en = created_at');
    }

    public function down(): void
    {
        Schema::table('promociones', fn (Blueprint $table) => $table->dropColumn(['dias', 'hora_inicio', 'hora_fin']));
        Schema::table('comanda_detalles', fn (Blueprint $table) => $table->dropColumn('pedido_en'));
    }
};
