<?php

namespace Tests\Feature;

use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoProducto;
use App\Models\ArqueoCaja;
use App\Models\BloqueNcfRespaldo;
use App\Models\NodoRespaldo;
use App\Models\Producto;
use App\Models\SecuenciaNcf;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\Respaldo\ImportadorRespaldo;
use App\Services\Respaldo\ReproductorRespaldo;
use App\Services\VentaService;
use App\Support\Respaldo\OperacionesRespaldo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as PeticionHttp;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class RespaldoOperacionesTest extends TestCase
{
    use RefreshDatabase;

    private User $cajero;

    private Producto $producto;

    protected function setUp(): void
    {
        parent::setUp();
        $this->cajero = User::factory()->create(['empresa_id' => $this->empresaDefault->id]);
        $this->producto = Producto::create(['empresa_id' => $this->empresaDefault->id, 'codigo' => 'RO-1', 'nombre' => 'Arroz',
            'tipo' => TipoProducto::PRODUCTO, 'costo' => 50, 'precio' => 100, 'tasa_itbis' => TasaItbis::DIECIOCHO,
            'controla_stock' => true, 'stock' => 1, 'activo' => true]);
        SecuenciaNcf::create(['empresa_id' => $this->empresaDefault->id, 'tipo_comprobante' => TipoComprobante::FACTURA_CONSUMO_FISICA,
            'prefijo' => 'B02', 'secuencia_desde' => 1, 'secuencia_actual' => 1, 'secuencia_hasta' => 1000,
            'vencimiento' => now()->addYear(), 'activa' => true]);
    }

    private function enRespaldo(): void
    {
        config(['respaldo.modo' => 'respaldo', 'respaldo.nube_url' => 'https://vps.test', 'respaldo.token' => 'x']);
        Cache::flush();
    }

    private function datosVenta(?int $arqueoId): array
    {
        return ['tipo_comprobante' => TipoComprobante::FACTURA_CONSUMO_FISICA->value, 'user_id' => $this->cajero->id,
            'forma_pago' => 'efectivo', 'arqueo_caja_id' => $arqueoId,
            'lineas' => [['producto_id' => $this->producto->id, 'cantidad' => 3]]];
    }

    public function test_sin_internet_la_venta_usa_el_bloque_apartado_y_queda_por_subir(): void
    {
        [$nodo] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');
        BloqueNcfRespaldo::create(['empresa_id' => $this->empresaDefault->id, 'nodo_respaldo_id' => $nodo->id,
            'tipo_comprobante' => TipoComprobante::FACTURA_CONSUMO_FISICA->value, 'prefijo' => 'B02', 'desde' => 500, 'hasta' => 501]);
        $this->enRespaldo();

        $venta = app(VentaService::class)->registrar($this->datosVenta(null), $this->empresaDefault);

        $this->assertStringEndsWith('00000500', $venta->ncf);
        $this->assertSame(1, (int) SecuenciaNcf::first()->secuencia_actual, 'La secuencia del VPS no se toca.');
        $op = DB::table('respaldo_operaciones')->first();
        $this->assertSame('venta', $op->tipo);
        $this->assertSame($venta->ncf, json_decode($op->payload, true)['ncf']);
        $this->assertSame(1, OperacionesRespaldo::pendientes());
    }

    public function test_sin_internet_se_abre_caja_con_id_aparte_pero_no_se_cierra(): void
    {
        $this->enRespaldo();
        DB::statement("SELECT setval(pg_get_serial_sequence('arqueos_caja', 'id'), ?, false)", [OperacionesRespaldo::ID_LOCAL_DESDE]);

        $arqueo = app(ArqueoCajaService::class)->abrir('1000', $this->cajero->id, $this->empresaDefault);

        $this->assertGreaterThanOrEqual(OperacionesRespaldo::ID_LOCAL_DESDE, $arqueo->id);
        $this->assertSame('abrir_caja', DB::table('respaldo_operaciones')->value('tipo'));

        $this->expectExceptionMessage('Sin internet no se puede cerrar la caja');
        app(ArqueoCajaService::class)->cerrar($arqueo, '1000', null, $this->cajero->id);
    }

    public function test_el_vps_reproduce_caja_y_venta_una_sola_vez_aunque_no_haya_stock(): void
    {
        [$nodo] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');
        $local = OperacionesRespaldo::ID_LOCAL_DESDE + 7;
        $ops = [
            ['uuid' => (string) Str::uuid(), 'tipo' => 'abrir_caja', 'payload' => ['arqueo_local_id' => $local, 'fondo_inicial' => '1000',
                'user_id' => $this->cajero->id, 'caja_id' => null, 'abierto_en' => now()->subHour()->toIso8601String()]],
            ['uuid' => (string) Str::uuid(), 'tipo' => 'venta', 'payload' => ['datos' => $this->datosVenta($local),
                'ncf' => 'B0200000500', 'fecha' => now()->subMinutes(30)->toIso8601String()]],
        ];

        $r = app(ReproductorRespaldo::class)->reproducir($nodo, $ops);

        $this->assertTrue($r[0]['ok'] && $r[1]['ok'], json_encode($r));
        $venta = Venta::find($r[1]['id_vps']);
        $this->assertSame('B0200000500', $venta->ncf);
        $this->assertSame((int) $r[0]['id_vps'], (int) $venta->arqueo_caja_id);
        $this->assertTrue($venta->fecha->lt(now()->subMinutes(29)));
        $this->assertSame(-2.0, (float) $this->producto->fresh()->stock, 'La mercancía ya salió: queda en negativo.');

        // Subir lo mismo otra vez no duplica nada.
        $r2 = app(ReproductorRespaldo::class)->reproducir($nodo, $ops);
        $this->assertSame($r[1]['id_vps'], $r2[1]['id_vps']);
        $this->assertSame(1, Venta::count());
        $this->assertSame(1, ArqueoCaja::count());
    }

    public function test_el_respaldo_sube_sus_pendientes_y_los_marca(): void
    {
        [$nodo] = NodoRespaldo::registrar($this->empresaDefault, 'Caja 1');
        $this->enRespaldo();
        OperacionesRespaldo::anotar('venta', ['datos' => $this->datosVenta(null), 'ncf' => 'B0200000900', 'fecha' => now()->toIso8601String()]);
        OperacionesRespaldo::anotar('venta', ['datos' => ['lineas' => []], 'ncf' => null, 'fecha' => now()->toIso8601String()]);

        Http::fake(function (PeticionHttp $p) use ($nodo) {
            config(['respaldo.modo' => 'nube']);
            $res = app(ReproductorRespaldo::class)->reproducir($nodo, $p['operaciones']);
            config(['respaldo.modo' => 'respaldo']);

            return Http::response(['resultados' => $res]);
        });

        [$subidas, $errores] = app(ImportadorRespaldo::class)->subirPendientes();

        $this->assertSame([1, 1], [$subidas, $errores]);
        $this->assertSame(['subida', 'error'], DB::table('respaldo_operaciones')->orderBy('id')->pluck('estado')->all());
        $this->assertSame(1, OperacionesRespaldo::pendientes());
    }

    public function test_sin_internet_solo_se_puede_vender(): void
    {
        $this->enRespaldo();
        Http::fake(['vps.test/*' => Http::response('', 500)]);
        $slug = $this->empresaDefault->slug;

        $this->get("/admin/{$slug}/productos")->assertRedirect("/admin/{$slug}/punto-de-venta?solo_venta=1");
        $this->get('/admin/login')->assertOk();
    }
}
