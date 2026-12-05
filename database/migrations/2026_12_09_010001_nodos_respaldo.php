<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Respaldo local (modo contingencia): el VPS es la fuente principal; cada tienda puede tener una PC
 * de respaldo que copia del VPS lo necesario para vender y, si se va el internet, factura con un
 * bloque de NCF reservado de antemano.
 *
 * - nodos_respaldo (VPS): las PC de respaldo registradas, con su token (solo el hash).
 * - bloques_ncf_respaldo (VPS y copia local): números de NCF reservados para un nodo.
 * - respaldo_cursores (solo se usa en el nodo): hasta dónde va la copia de cada tabla.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nodos_respaldo', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('sucursal_id')->nullable()->constrained('sucursales')->restrictOnDelete();
            $t->string('nombre', 100);
            $t->string('token_hash', 64)->unique();
            $t->boolean('activo')->default(true);
            $t->timestamp('ultimo_contacto_en')->nullable();
            $t->string('ultima_ip', 45)->nullable();
            $t->timestamps();
            $t->index('empresa_id');
        });

        Schema::create('bloques_ncf_respaldo', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->unsignedBigInteger('nodo_respaldo_id')->index();
            $t->string('tipo_comprobante', 10);
            $t->string('prefijo', 5);
            $t->unsignedBigInteger('desde');
            $t->unsignedBigInteger('hasta');
            $t->unsignedBigInteger('usado_hasta')->nullable();
            $t->date('vencimiento')->nullable();
            $t->string('estado', 20)->default('abierto');
            $t->timestamps();
            $t->index(['empresa_id', 'tipo_comprobante']);
        });

        Schema::create('respaldo_cursores', function (Blueprint $t) {
            $t->string('tabla', 64)->primary();
            $t->string('cursor', 64)->nullable();
            $t->timestamp('sincronizado_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('respaldo_cursores');
        Schema::dropIfExists('bloques_ncf_respaldo');
        Schema::dropIfExists('nodos_respaldo');
    }
};
