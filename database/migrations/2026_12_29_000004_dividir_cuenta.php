<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Cuenta separada: cada línea dice de qué cuenta es, y lo cobrado aparte queda en su propia comanda. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comandas', function (Blueprint $t) {
            // En cuántas cuentas está dividida (1 = sin dividir).
            $t->unsignedSmallInteger('cuentas')->default(1);
            // La cuenta de la mesa de donde salió una parte ya cobrada.
            $t->foreignId('dividida_de')->nullable()->index()->constrained('comandas')->restrictOnDelete();
        });

        Schema::table('comanda_detalles', fn (Blueprint $t) => $t->unsignedSmallInteger('cuenta')->default(1));
    }

    public function down(): void
    {
        Schema::table('comanda_detalles', fn (Blueprint $t) => $t->dropColumn('cuenta'));
        Schema::table('comandas', function (Blueprint $t) {
            $t->dropConstrainedForeignId('dividida_de');
            $t->dropColumn('cuentas');
        });
    }
};
