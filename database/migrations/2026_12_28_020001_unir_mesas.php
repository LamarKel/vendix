<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Mesas unidas: además de la suya, una cuenta puede ocupar otras mesas. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mesas', function (Blueprint $t) {
            $t->foreignId('unida_comanda_id')->nullable()->constrained('comandas')->nullOnDelete();
            $t->index('unida_comanda_id');
        });
    }

    public function down(): void
    {
        Schema::table('mesas', fn (Blueprint $t) => $t->dropConstrainedForeignId('unida_comanda_id'));
    }
};
