<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Respaldo local, fase 3: lo que se hace sin internet se anota como una OPERACIÓN pequeña (qué se
 * vendió, con qué NCF, a qué hora) y se sube al VPS, que la vuelve a ejecutar con sus propios
 * servicios (inventario, caja, e-CF). No se copian filas: el VPS lo recalcula todo.
 *
 * - respaldo_operaciones (en la PC de respaldo): pendientes por subir.
 * - respaldo_operaciones_recibidas (VPS): lo ya ejecutado, por uuid → subir dos veces no duplica.
 * - respaldo_ids (VPS): id que tuvo algo en el respaldo → id real en el VPS (cajas abiertas
 *   sin internet, para ligarles sus ventas).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('respaldo_operaciones', function (Blueprint $t) {
            $t->id();
            $t->uuid('uuid')->unique();
            $t->string('tipo', 30);
            $t->json('payload');
            $t->string('estado', 15)->default('pendiente'); // pendiente | subida | error
            $t->unsignedInteger('intentos')->default(0);
            $t->text('error')->nullable();
            $t->unsignedBigInteger('id_local')->nullable();
            $t->unsignedBigInteger('id_vps')->nullable();
            $t->timestamp('subida_en')->nullable();
            $t->timestamps();
            $t->index('estado');
        });

        Schema::create('respaldo_operaciones_recibidas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->unsignedBigInteger('nodo_respaldo_id')->index();
            $t->uuid('uuid')->unique();
            $t->string('tipo', 30);
            $t->unsignedBigInteger('id_vps')->nullable();
            $t->timestamps();
        });

        Schema::create('respaldo_ids', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('nodo_respaldo_id');
            $t->string('tabla', 64);
            $t->unsignedBigInteger('id_local');
            $t->unsignedBigInteger('id_vps');
            $t->timestamps();
            $t->unique(['nodo_respaldo_id', 'tabla', 'id_local']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('respaldo_ids');
        Schema::dropIfExists('respaldo_operaciones_recibidas');
        Schema::dropIfExists('respaldo_operaciones');
    }
};
