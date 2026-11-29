<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery de colmado/minimarket: el motorista abre un turno con un fondo de cambio que sale de
 * la caja, se le asignan ventas, y al final cuadra (fondo + efectivo cobrado = lo que entrega).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('turnos_delivery', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('motorista_id')->constrained('users')->restrictOnDelete();
            $t->foreignId('abierto_por')->constrained('users')->restrictOnDelete();
            $t->foreignId('arqueo_caja_id')->nullable()->constrained('arqueos_caja')->restrictOnDelete();
            $t->decimal('fondo', 14, 2)->default(0);
            $t->string('estado', 20)->default('abierto');
            $t->timestamp('abierto_en');
            $t->timestamp('cerrado_en')->nullable();
            $t->foreignId('cerrado_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('arqueo_cierre_id')->nullable()->constrained('arqueos_caja')->restrictOnDelete();
            $t->decimal('efectivo_esperado', 14, 2)->nullable();
            $t->decimal('efectivo_contado', 14, 2)->nullable();
            $t->decimal('diferencia', 14, 2)->nullable();
            $t->json('conteo_billetes')->nullable();
            $t->text('notas')->nullable();
            $t->timestamps();
            $t->index(['empresa_id', 'estado']);
            $t->index('motorista_id');
        });

        // Un solo turno abierto por motorista.
        DB::statement("CREATE UNIQUE INDEX turnos_delivery_un_abierto ON turnos_delivery (motorista_id) WHERE estado = 'abierto'");

        Schema::create('entregas_delivery', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('venta_id')->unique()->constrained('ventas')->restrictOnDelete();
            $t->foreignId('turno_delivery_id')->constrained('turnos_delivery')->restrictOnDelete();
            $t->string('estado', 20)->default('pendiente');
            $t->string('cliente_nombre', 150)->nullable();
            $t->string('telefono', 30)->nullable();
            $t->string('direccion', 255);
            $t->boolean('cobra_motorista')->default(false);
            $t->timestamp('salio_en')->nullable();
            $t->timestamp('entregado_en')->nullable();
            $t->timestamps();
            $t->index('turno_delivery_id');
            $t->index(['empresa_id', 'estado']);
        });

        Schema::table('users', function (Blueprint $t) {
            $t->boolean('es_motorista')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('es_motorista'));
        Schema::dropIfExists('entregas_delivery');
        Schema::dropIfExists('turnos_delivery');
    }
};
