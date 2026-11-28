<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entradas y salidas de efectivo de la gaveta que no son ventas (gastos, pago a un suplidor,
 * retiro del dueño, cambio/sencillo que entra). Afectan el efectivo esperado al cerrar la caja.
 * También se guarda el conteo de billetes del cierre.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('movimientos_caja', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('arqueo_caja_id')->constrained('arqueos_caja')->restrictOnDelete();
            $table->foreignId('user_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('autorizado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->string('tipo', 10);      // entrada | salida
            $table->string('motivo', 30);
            $table->decimal('monto', 14, 2);
            $table->string('concepto', 255);
            $table->timestamps();

            $table->index('empresa_id');
            $table->index('arqueo_caja_id');
        });

        Schema::table('arqueos_caja', function (Blueprint $table) {
            $table->decimal('total_entradas_efectivo', 14, 2)->default(0)->after('total_devoluciones_efectivo');
            $table->decimal('total_salidas_efectivo', 14, 2)->default(0)->after('total_entradas_efectivo');
            $table->json('conteo_billetes')->nullable()->after('efectivo_contado');
        });
    }

    public function down(): void
    {
        Schema::table('arqueos_caja', function (Blueprint $table) {
            $table->dropColumn(['total_entradas_efectivo', 'total_salidas_efectivo', 'conteo_billetes']);
        });
        Schema::dropIfExists('movimientos_caja');
    }
};
