<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Número de factura propio de cada empresa (el id es global a la instalación) y WhatsApp del negocio. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', fn (Blueprint $t) => $t->string('whatsapp', 20)->nullable()->after('telefono'));
        Schema::table('ventas', fn (Blueprint $t) => $t->unsignedInteger('numero')->nullable()->after('empresa_id'));

        // Lo ya vendido se numera en el orden en que se registró.
        DB::statement('UPDATE ventas SET numero = n.numero FROM (SELECT id, ROW_NUMBER() OVER (PARTITION BY empresa_id ORDER BY id) AS numero FROM ventas) n WHERE n.id = ventas.id');

        Schema::table('ventas', fn (Blueprint $t) => $t->unique(['empresa_id', 'numero']));
    }

    public function down(): void
    {
        Schema::table('ventas', function (Blueprint $t) {
            $t->dropUnique(['empresa_id', 'numero']);
            $t->dropColumn('numero');
        });
        Schema::table('empresas', fn (Blueprint $t) => $t->dropColumn('whatsapp'));
    }
};
