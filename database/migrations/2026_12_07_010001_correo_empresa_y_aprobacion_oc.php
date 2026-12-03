<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Correo propio de cada empresa (Gmail con contraseña de aplicación, o cualquier SMTP) para
 * mandar órdenes de compra a los proveedores, y registro de a quién/cuándo se envió la OC.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresa_configuracion', function (Blueprint $t) {
            $t->string('correo_usuario', 190)->nullable();
            $t->text('correo_clave')->nullable(); // cifrada (cast encrypted)
            $t->string('correo_host', 190)->nullable();
            $t->unsignedSmallInteger('correo_puerto')->nullable();
        });

        Schema::table('ordenes_compra', function (Blueprint $t) {
            $t->foreignId('solicitada_por')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamp('solicitada_en')->nullable();
            $t->string('enviada_a', 255)->nullable();
            $t->timestamp('enviada_en')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('ordenes_compra', function (Blueprint $t) {
            $t->dropConstrainedForeignId('solicitada_por');
            $t->dropColumn(['solicitada_en', 'enviada_a', 'enviada_en']);
        });
        Schema::table('empresa_configuracion', fn (Blueprint $t) => $t->dropColumn(['correo_usuario', 'correo_clave', 'correo_host', 'correo_puerto']));
    }
};
