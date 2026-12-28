<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurante, segunda etapa: extras con precio, combos y recetas (ingredientes que salen del
 * inventario al vender).
 */
return new class extends Migration
{
    public function up(): void
    {
        // Ingrediente: lleva inventario y se compra, pero no se vende solo.
        Schema::table('productos', function (Blueprint $t) {
            $t->boolean('es_insumo')->default(false)->after('tipo');
            $t->index(['empresa_id', 'es_insumo']);
        });

        // De qué está hecho un producto: tipo "combo" (productos que trae) o "receta" (ingredientes).
        Schema::create('producto_componentes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $t->string('tipo', 10);
            $t->foreignId('componente_id')->constrained('productos')->restrictOnDelete();
            // Receta: solo para ese tamaño del plato (null = para todos).
            $t->foreignId('presentacion_id')->nullable()->constrained('producto_presentaciones')->cascadeOnDelete();
            // Combo: qué tamaño del producto trae (null = la presentación base).
            $t->foreignId('componente_presentacion_id')->nullable()->constrained('producto_presentaciones')->restrictOnDelete();
            $t->decimal('cantidad', 12, 3);
            $t->string('unidad', 20)->default('unidad');
            $t->timestamps();
            $t->index('empresa_id');
            $t->index(['producto_id', 'tipo']);
            $t->index('componente_id');
        });

        Schema::create('grupos_extras', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->string('nombre', 60);
            $t->unsignedSmallInteger('minimo')->default(0);
            $t->unsignedSmallInteger('maximo')->nullable();
            $t->boolean('activo')->default(true);
            $t->timestamps();
            $t->unique(['empresa_id', 'nombre']);
        });

        Schema::create('opciones_extra', function (Blueprint $t) {
            $t->id();
            $t->foreignId('grupo_extra_id')->constrained('grupos_extras')->cascadeOnDelete();
            $t->string('nombre', 60);
            $t->decimal('precio', 14, 2)->default(0);
            // Lo que rebaja del inventario al venderse (opcional).
            $t->foreignId('producto_id')->nullable()->constrained('productos')->restrictOnDelete();
            $t->decimal('cantidad', 12, 3)->nullable();
            $t->string('unidad', 20)->nullable();
            $t->unsignedSmallInteger('orden')->default(0);
            $t->boolean('activa')->default(true);
            $t->timestamps();
            $t->index('grupo_extra_id');
            $t->index('producto_id');
        });

        Schema::create('grupo_extra_producto', function (Blueprint $t) {
            $t->foreignId('grupo_extra_id')->constrained('grupos_extras')->cascadeOnDelete();
            $t->foreignId('producto_id')->constrained('productos')->cascadeOnDelete();
            $t->primary(['grupo_extra_id', 'producto_id']);
            $t->index('producto_id');
        });

        // Copia de lo elegido al pedir: cambiar el menú no cambia una cuenta abierta.
        Schema::table('comanda_detalles', function (Blueprint $t) {
            $t->jsonb('extras')->nullable()->after('nota');
            $t->jsonb('incluye')->nullable()->after('extras');
        });

        // Lo que cada línea vendida sacó del inventario por combo, receta o extra. Anular y devolver
        // reponen esto, no la receta de hoy.
        Schema::create('detalle_venta_consumos', function (Blueprint $t) {
            $t->id();
            $t->foreignId('detalle_venta_id')->constrained('detalle_ventas')->cascadeOnDelete();
            $t->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $t->decimal('cantidad', 14, 3);
            $t->timestamps();
            $t->index('detalle_venta_id');
            $t->index('producto_id');
        });

        // Línea de la venta que se devuelve: el mismo plato puede ir dos veces con extras distintos.
        Schema::table('detalle_ventas', function (Blueprint $t) {
            $t->foreignId('detalle_original_id')->nullable()->constrained('detalle_ventas')->nullOnDelete();
            $t->index('detalle_original_id');
        });
    }

    public function down(): void
    {
        Schema::table('detalle_ventas', fn (Blueprint $t) => $t->dropConstrainedForeignId('detalle_original_id'));
        Schema::dropIfExists('detalle_venta_consumos');
        Schema::table('comanda_detalles', fn (Blueprint $t) => $t->dropColumn(['extras', 'incluye']));
        Schema::dropIfExists('grupo_extra_producto');
        Schema::dropIfExists('opciones_extra');
        Schema::dropIfExists('grupos_extras');
        Schema::dropIfExists('producto_componentes');
        Schema::table('productos', function (Blueprint $t) {
            $t->dropIndex(['empresa_id', 'es_insumo']);
            $t->dropColumn('es_insumo');
        });
    }
};
