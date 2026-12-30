<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Impresión sin diálogo desde la tablet: tablets vinculadas y cola de papeles (App\Services\Impresion\ColaImpresionService). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tablets_impresion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->string('nombre', 100);
            $table->string('token_hash', 64)->unique();
            $table->boolean('activa')->default(true);
            $table->timestamp('ultimo_contacto_en')->nullable();
            $table->string('ultima_ip', 45)->nullable();
            $table->string('version', 20)->nullable();
            $table->timestamps();
            $table->index('empresa_id');
        });

        Schema::create('trabajos_impresion', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('impresora_id')->constrained('impresoras')->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('tablet_impresion_id')->nullable()->constrained('tablets_impresion')->nullOnDelete();
            $table->string('titulo', 150);
            $table->text('datos'); // ESC/POS en base64
            $table->string('estado', 20)->default('pendiente');
            $table->unsignedInteger('intentos')->default(0);
            $table->string('error', 255)->nullable();
            $table->timestamp('disponible_en');
            $table->timestamp('vence_en');
            $table->timestamp('tomado_en')->nullable();
            $table->timestamp('impreso_en')->nullable();
            $table->timestamps();
            $table->index(['empresa_id', 'estado', 'disponible_en']);
            $table->index('impresora_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('trabajos_impresion');
        Schema::dropIfExists('tablets_impresion');
    }
};
