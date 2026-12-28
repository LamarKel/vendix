<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HoraDominicanaTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function venta(string $fecha, array $extra = []): int
    {
        return DB::table('ventas')->insertGetId([
            'empresa_id' => $this->empresaDefault->id, 'fecha' => $fecha, 'created_at' => $fecha, 'updated_at' => $fecha,
            'subtotal' => 100, 'total' => 100, 'moneda' => 'DOP', 'forma_pago' => 'efectivo', 'estado' => 'emitida', ...$extra,
        ]);
    }

    private function compra(string $fecha, string $creada): int
    {
        $proveedor = DB::table('proveedores')->insertGetId(['empresa_id' => $this->empresaDefault->id, 'nombre' => 'P'.++$this->n, 'rnc' => '10100000'.$this->n, 'created_at' => $creada, 'updated_at' => $creada]);

        return DB::table('compras')->insertGetId([
            'empresa_id' => $this->empresaDefault->id, 'proveedor_id' => $proveedor, 'fecha' => $fecha, 'created_at' => $creada, 'updated_at' => $creada,
            'subtotal' => 1, 'total' => 1,
        ]);
    }

    private function convertir(): void
    {
        (require database_path('migrations/2026_12_27_020001_fechas_a_hora_dominicana.php'))->up();
    }

    public function test_la_aplicacion_y_la_base_usan_la_misma_hora(): void
    {
        $this->assertSame('America/Santo_Domingo', now()->getTimezone()->getName());
        $this->assertSame(now()->format('Y-m-d H'), Carbon::parse(DB::selectOne('select localtimestamp as t')->t)->format('Y-m-d H'));
        $this->assertSame('America/Santo_Domingo', DB::selectOne('show timezone')->TimeZone ?? array_values((array) DB::selectOne('show timezone'))[0]);
    }

    public function test_una_venta_de_noche_vuelve_a_su_dia(): void
    {
        $noche = $this->venta('2026-12-28 01:30:00');   // 9:30 p. m. del 27
        $tarde = $this->venta('2026-12-27 18:00:00');   // 2:00 p. m. del 27
        $this->convertir();

        $this->assertSame('2026-12-27 21:30:00', DB::table('ventas')->where('id', $noche)->value('fecha'));
        $this->assertSame('2026-12-27 21:30:00', DB::table('ventas')->where('id', $noche)->value('created_at'));
        $this->assertSame('2026-12-27 14:00:00', DB::table('ventas')->where('id', $tarde)->value('fecha'));
    }

    public function test_un_ecf_enviado_conserva_el_dia_declarado_y_su_firma(): void
    {
        $firmaLocal = $this->venta('2026-12-28 01:30:00', ['ecf_enviado_en' => '2026-12-28 01:30:05', 'ecf_fecha_firma' => '2026-12-27 21:30:06']);
        $firmaUtc = $this->venta('2026-12-27 15:00:00', ['ecf_enviado_en' => '2026-12-27 15:00:05', 'ecf_fecha_firma' => '2026-12-27 15:00:06']);
        $this->convertir();

        $a = DB::table('ventas')->find($firmaLocal);
        $this->assertSame(['2026-12-28 00:00:00', '2026-12-27 21:30:06', '2026-12-27 21:30:05'], [$a->fecha, $a->ecf_fecha_firma, $a->ecf_enviado_en]);
        $b = DB::table('ventas')->find($firmaUtc);
        $this->assertSame(['2026-12-27 11:00:00', '2026-12-27 11:00:06'], [$b->fecha, $b->ecf_fecha_firma]);
    }

    public function test_la_fecha_de_compra_escrita_a_mano_no_se_mueve(): void
    {
        $sistema = $this->compra('2026-12-28 01:00:00', '2026-12-28 01:02:00');
        $aMano = $this->compra('2026-12-20 00:00:00', '2026-12-28 01:02:00');
        $horaLocal = $this->compra('2026-12-27 21:00:00', '2026-12-28 01:02:00');
        $this->convertir();

        $this->assertSame('2026-12-27 21:00:00', DB::table('compras')->where('id', $sistema)->value('fecha'));
        $this->assertSame('2026-12-20 00:00:00', DB::table('compras')->where('id', $aMano)->value('fecha'));
        $this->assertSame('2026-12-27 21:00:00', DB::table('compras')->where('id', $horaLocal)->value('fecha'));
    }

    public function test_la_copia_del_respaldo_empieza_de_nuevo(): void
    {
        DB::table('respaldo_cursores')->insert(['tabla' => 'productos', 'cursor' => '2026-12-28 01:00:00|5']);
        $this->convertir();
        $this->assertSame(0, DB::table('respaldo_cursores')->count());
    }

    public function test_una_operacion_del_respaldo_en_utc_se_guarda_en_hora_local(): void
    {
        $cajero = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $nodo = \App\Models\NodoRespaldo::create(['empresa_id' => $this->empresaDefault->id, 'nombre' => 'PC', 'token_hash' => str_repeat('a', 64)]);
        $r = app(\App\Services\Respaldo\ReproductorRespaldo::class)->reproducir($nodo, [[
            'uuid' => (string) \Illuminate\Support\Str::uuid(), 'tipo' => 'abrir_caja',
            'payload' => ['arqueo_local_id' => 9_000_000_000_001, 'user_id' => $cajero->id, 'fondo_inicial' => '100', 'abierto_en' => '2026-12-28T01:30:00+00:00'],
        ]]);

        $this->assertTrue($r[0]['ok'] ?? false, json_encode($r));
        $this->assertSame('2026-12-27 21:30:00', DB::table('arqueos_caja')->sole()->abierto_en);
    }
}
