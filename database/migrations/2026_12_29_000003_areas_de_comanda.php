<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Dónde sale cada cosa de la comanda: Cocina, Barra... con su impresora. Se elige por categoría o por producto. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('areas_comanda', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->string('nombre', 30);
            // Vacía = la impresora de comandas de siempre (Cocina y, si no hay, Facturación).
            $t->foreignId('impresora_id')->nullable()->constrained('impresoras')->nullOnDelete();
            $t->boolean('activa')->default(true);
            $t->timestamps();
            $t->unique(['empresa_id', 'nombre']);
        });

        foreach (['categorias', 'productos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $t) {
                $t->foreignId('area_comanda_id')->nullable()->index()->constrained('areas_comanda')->nullOnDelete();
                $t->boolean('sin_comanda')->default(false);
            });
        }
    }

    public function down(): void
    {
        foreach (['categorias', 'productos'] as $tabla) {
            Schema::table($tabla, function (Blueprint $t) {
                $t->dropConstrainedForeignId('area_comanda_id');
                $t->dropColumn('sin_comanda');
            });
        }

        Schema::dropIfExists('areas_comanda');
    }
};
