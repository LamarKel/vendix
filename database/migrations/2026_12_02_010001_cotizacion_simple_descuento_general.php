<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Cotización simplificada: un solo descuento general (de la tabla descuentos, marcado para
 * cotizaciones) en vez de descuentos por línea. Cada descuento dice dónde se puede usar.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('descuentos', function (Blueprint $table) {
            $table->boolean('en_pos')->default(true)->after('porcentaje');
            $table->boolean('en_cotizaciones')->default(false)->after('en_pos');
        });

        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->foreignId('descuento_id')->nullable()->after('notas')->constrained('descuentos')->restrictOnDelete();
            $table->decimal('descuento_porcentaje', 5, 2)->default(0)->after('descuento_id');
            $table->index('descuento_id');
        });
    }

    public function down(): void
    {
        Schema::table('cotizaciones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('descuento_id');
            $table->dropColumn('descuento_porcentaje');
        });

        Schema::table('descuentos', function (Blueprint $table) {
            $table->dropColumn(['en_pos', 'en_cotizaciones']);
        });
    }
};
