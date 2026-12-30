<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** El turno de Mesas se abre en una caja registradora: el dueño necesita la pantalla para crearlas. */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement("UPDATE empresa_modulos m SET habilitado = true, updated_at = now()
            FROM empresas e WHERE e.id = m.empresa_id AND e.perfil = 'restaurante' AND m.modulo = 'ventas_cajas' AND NOT m.habilitado");
    }

    public function down(): void {}
};
