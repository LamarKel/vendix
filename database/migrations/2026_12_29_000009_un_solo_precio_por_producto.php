<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * El precio de la presentación base y el del producto son el mismo. Donde no coincidían: si la base
 * estaba en 0 toma el del producto; si no, manda la base, que es lo que la caja venía cobrando.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE producto_presentaciones pp SET precio = p.precio, updated_at = now()
            FROM productos p WHERE p.id = pp.producto_id AND pp.es_base AND pp.precio = 0 AND p.precio > 0 AND p.tipo_venta <> 'pesado'");
        DB::statement("UPDATE productos p SET precio = pp.precio, updated_at = now()
            FROM producto_presentaciones pp WHERE p.id = pp.producto_id AND pp.es_base AND pp.precio > 0 AND pp.precio <> p.precio AND p.tipo_venta <> 'pesado'");
    }

    public function down(): void {}
};
