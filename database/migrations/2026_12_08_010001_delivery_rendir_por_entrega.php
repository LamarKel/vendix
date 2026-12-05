<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Delivery: el dueño puede exigir que el motorista rinda el dinero de cada entrega al volver,
 * en vez de quedarse con todo hasta el cuadre del final del turno.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresa_configuracion', function (Blueprint $t) {
            $t->boolean('delivery_rendir_cada_entrega')->default(false);
        });

        Schema::table('entregas_delivery', function (Blueprint $t) {
            $t->timestamp('rendido_en')->nullable();
            $t->foreignId('rendido_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->foreignId('rendido_arqueo_id')->nullable()->constrained('arqueos_caja')->restrictOnDelete();
            $t->decimal('rendido_esperado', 14, 2)->nullable();
            $t->decimal('rendido_monto', 14, 2)->nullable();
            $t->decimal('rendido_diferencia', 14, 2)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('entregas_delivery', function (Blueprint $t) {
            $t->dropConstrainedForeignId('rendido_por');
            $t->dropConstrainedForeignId('rendido_arqueo_id');
            $t->dropColumn(['rendido_en', 'rendido_esperado', 'rendido_monto', 'rendido_diferencia']);
        });
        Schema::table('empresa_configuracion', fn (Blueprint $t) => $t->dropColumn('delivery_rendir_cada_entrega'));
    }
};
