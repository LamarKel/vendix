<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Despacho de ferretería: la venta se cobra primero; la mercancía sale después, por partes, con
 * un conduce por cada salida (retira el cliente en el patio o se le lleva en camión).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ventas', function (Blueprint $t) {
            // null = se entregó en el mostrador (no pasa por despacho).
            $t->string('estado_despacho', 20)->nullable();
            $t->index(['empresa_id', 'estado_despacho']);
        });

        Schema::create('despachos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('venta_id')->constrained('ventas')->restrictOnDelete();
            $t->unsignedInteger('secuencia');
            $t->string('tipo', 20)->default('retiro'); // retiro | envio
            $t->string('recibe', 150)->nullable();
            $t->string('chofer', 150)->nullable();
            $t->string('vehiculo', 100)->nullable();
            $t->string('direccion', 255)->nullable();
            $t->text('notas')->nullable();
            $t->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $t->timestamps();
            $t->unique(['empresa_id', 'secuencia']);
            $t->index('venta_id');
        });

        Schema::create('detalle_despachos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('despacho_id')->constrained('despachos')->cascadeOnDelete();
            $t->foreignId('detalle_venta_id')->constrained('detalle_ventas')->restrictOnDelete();
            $t->decimal('cantidad', 14, 3);
            $t->timestamps();
            $t->index('despacho_id');
            $t->index('detalle_venta_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('detalle_despachos');
        Schema::dropIfExists('despachos');
        Schema::table('ventas', function (Blueprint $t) {
            $t->dropIndex(['empresa_id', 'estado_despacho']);
            $t->dropColumn('estado_despacho');
        });
    }
};
