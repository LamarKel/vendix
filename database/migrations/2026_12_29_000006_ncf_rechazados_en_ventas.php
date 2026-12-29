<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Historial de e-NCF que la DGII rechazó en una venta. Un e-NCF rechazado no se puede volver a
 * usar: la venta se emite con un número nuevo (VentaService::reemitirRechazada()) y el anterior
 * queda aquí, con su motivo, para auditoría.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->json('ncf_rechazados')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $table) {
            $table->dropColumn('ncf_rechazados');
        });
    }
};
