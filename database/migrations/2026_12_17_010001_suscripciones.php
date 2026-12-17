<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            // null = sin control de pago (pago único, demos).
            $table->date('suscripcion_vence_en')->nullable();
            $table->decimal('suscripcion_precio', 12, 2)->nullable();
            $table->timestamp('suscripcion_suspendida_en')->nullable();
            $table->string('suscripcion_motivo')->nullable();
        });

        Schema::create('pagos_suscripcion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->decimal('monto', 12, 2)->nullable();
            $table->unsignedSmallInteger('meses');
            $table->date('desde');
            $table->date('hasta');
            $table->string('nota')->nullable();
            $table->foreignId('registrado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['empresa_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pagos_suscripcion');

        Schema::table('empresas', function (Blueprint $table) {
            $table->dropColumn(['suscripcion_vence_en', 'suscripcion_precio', 'suscripcion_suspendida_en', 'suscripcion_motivo']);
        });
    }
};
