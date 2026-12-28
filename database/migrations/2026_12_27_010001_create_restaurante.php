<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurante: áreas, mesas y comandas. La comanda es la cuenta abierta (de una mesa, para llevar o
 * delivery); al cobrarla se registra la venta con VentaService y queda ligada a ella.
 */
return new class extends Migration
{
    public function up(): void
    {
        $this->apartarRestauranteAnterior();

        Schema::create('areas_restaurante', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->string('nombre', 60);
            $t->unsignedSmallInteger('orden')->default(0);
            $t->boolean('activa')->default(true);
            // Lo que no es mesa en el plano: paredes, barra, caja, cocina... (ver PlanoService::ELEMENTOS).
            $t->jsonb('elementos')->default('[]');
            $t->timestamps();
            $t->unique(['empresa_id', 'nombre']);
        });

        Schema::create('mesas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->foreignId('area_restaurante_id')->constrained('areas_restaurante')->restrictOnDelete();
            $t->string('nombre', 20);
            $t->unsignedSmallInteger('capacidad')->default(4);
            // Posición y tamaño en el plano (unidades de Mesa::PLANO_ANCHO x PLANO_ALTO); x null = sin colocar.
            $t->string('forma', 20)->default('cuadrada'); // cuadrada | redonda
            $t->unsignedSmallInteger('x')->nullable();
            $t->unsignedSmallInteger('y')->nullable();
            $t->unsignedSmallInteger('ancho')->default(100);
            $t->unsignedSmallInteger('alto')->default(100);
            $t->unsignedSmallInteger('giro')->default(0);
            $t->boolean('activa')->default(true);
            $t->timestamps();
            $t->index('empresa_id');
            $t->index('area_restaurante_id');
        });

        // El nombre se puede volver a usar cuando la mesa anterior se quitó del plano.
        DB::statement('CREATE UNIQUE INDEX mesas_nombre_activa_unica ON mesas (area_restaurante_id, nombre) WHERE activa');

        Schema::create('comandas', function (Blueprint $t) {
            $t->id();
            $t->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $t->unsignedInteger('numero');
            $t->string('tipo', 20); // mesa | llevar | delivery
            $t->foreignId('mesa_id')->nullable()->constrained('mesas')->restrictOnDelete();
            $t->foreignId('mesero_id')->constrained('users')->restrictOnDelete();
            $t->unsignedSmallInteger('comensales')->default(1);
            $t->string('cliente_nombre', 120)->nullable();
            $t->string('telefono', 30)->nullable();
            $t->string('direccion', 255)->nullable();
            $t->string('estado', 20)->default('abierta');
            $t->decimal('total', 14, 2)->default(0);
            $t->unsignedSmallInteger('ultimo_envio')->default(0);
            $t->foreignId('venta_id')->nullable()->constrained('ventas')->restrictOnDelete();
            $t->timestamp('cerrada_en')->nullable();
            $t->foreignId('cerrada_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('motivo_cancelacion', 255)->nullable();
            $t->timestamps();
            $t->unique(['empresa_id', 'numero']);
            $t->index(['empresa_id', 'estado']);
            $t->index('venta_id');
        });

        // Una mesa solo puede tener una cuenta abierta: lo garantiza la base, no la pantalla.
        DB::statement("CREATE UNIQUE INDEX comandas_mesa_abierta_unica ON comandas (mesa_id) WHERE estado IN ('abierta', 'por_cobrar')");

        Schema::create('comanda_detalles', function (Blueprint $t) {
            $t->id();
            $t->foreignId('comanda_id')->constrained('comandas')->cascadeOnDelete();
            $t->foreignId('producto_id')->constrained('productos')->restrictOnDelete();
            $t->foreignId('presentacion_id')->nullable()->constrained('producto_presentaciones')->restrictOnDelete();
            $t->string('descripcion', 255);
            $t->decimal('cantidad', 12, 3);
            $t->decimal('precio_unitario', 14, 2);
            $t->string('nota', 150)->nullable();
            // Número del envío a cocina en que salió (1, 2, 3...); null = todavía no se ha enviado.
            $t->unsignedSmallInteger('envio')->nullable();
            $t->timestamp('enviado_en')->nullable();
            $t->timestamp('anulado_en')->nullable();
            $t->foreignId('anulado_por')->nullable()->constrained('users')->restrictOnDelete();
            $t->string('motivo_anulacion', 255)->nullable();
            $t->timestamps();
            $t->index('comanda_id');
            $t->index('producto_id');
        });

        // Un módulo sin fila cuenta como habilitado: las empresas que ya existen no son restaurantes.
        $ahora = now();
        DB::table('empresas')->orderBy('id')->pluck('id')->each(fn (int $id) => DB::table('empresa_modulos')->insertOrIgnore([
            'empresa_id' => $id, 'modulo' => 'restaurante', 'habilitado' => false,
            'created_at' => $ahora, 'updated_at' => $ahora,
        ]));
    }

    /**
     * Las bases creadas antes de separar Vendix de facturacion-ecf traen el restaurante viejo, con las
     * mismas tablas y otras columnas, que Vendix nunca usó. Vacías se quitan; con datos se guardan en
     * el esquema restaurante_anterior.
     */
    private function apartarRestauranteAnterior(): void
    {
        // De la hija a la madre.
        $viejas = array_values(array_filter(['comanda_detalles', 'comandas', 'mesas', 'areas_restaurante'], fn (string $t) => Schema::hasTable($t)));

        if ($viejas === []) {
            return;
        }

        // Migración posterior a la separación: aquí sigue trabajando facturacion-ecf.
        if (DB::table('migrations')->where('migration', '2026_11_26_000000_fechas_a_hora_local')->exists()) {
            throw new RuntimeException('Esta base es de facturacion-ecf. Vendix necesita su propia base de datos: revisa DB_DATABASE en el .env.');
        }

        $conDatos = array_filter($viejas, fn (string $t) => DB::table($t)->exists()) !== [];

        if ($conDatos) {
            DB::statement('CREATE SCHEMA IF NOT EXISTS restaurante_anterior');
        }

        foreach ($viejas as $tabla) {
            $conDatos ? DB::statement("ALTER TABLE {$tabla} SET SCHEMA restaurante_anterior") : Schema::drop($tabla);
        }
    }

    public function down(): void
    {
        DB::table('empresa_modulos')->where('modulo', 'restaurante')->delete();
        Schema::dropIfExists('comanda_detalles');
        Schema::dropIfExists('comandas');
        Schema::dropIfExists('mesas');
        Schema::dropIfExists('areas_restaurante');
    }
};
