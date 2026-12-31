<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Enums\TipoPromocion;
use App\Filament\Pages\Mesas;
use App\Filament\Resources\PromocionResource;
use App\Filament\Resources\PromocionResource\Pages\CreatePromocion;
use App\Models\AreaRestaurante;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\Promocion;
use App\Models\User;
use App\Services\ArqueoCajaService;
use App\Services\ComandaService;
use App\Services\PromocionService;
use App\Services\RolesEmpresaService;
use App\Support\ComprobanteVenta;
use App\Support\DocumentoComanda;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Ofertas en una mesa: rondas, días y horas, y cómo las explica la cuenta. */
class PromocionesRestauranteTest extends TestCase
{
    use RefreshDatabase;

    private ComandaService $servicio;

    private Empresa $empresa;

    private User $admin;

    private Mesa $mesa;

    private Producto $pizza;

    private Producto $cerveza;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->empresa = $this->empresaDefault;
        $this->empresa->update(['perfil' => PerfilEmpresa::RESTAURANTE]);
        $this->empresa->config()->update(['permite_ventas_sin_comprobante' => true]);
        app(RolesEmpresaService::class)->sembrarRolesBase($this->empresa);
        setPermissionsTeamId($this->empresa->id);
        $this->admin = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $this->admin->assignRole('Administrador');
        $this->actingAs($this->admin);
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);
        $this->servicio = app(ComandaService::class);

        $salon = AreaRestaurante::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Salón']);
        $this->mesa = Mesa::create(['empresa_id' => $this->empresa->id, 'area_restaurante_id' => $salon->id, 'nombre' => '1']);
        $this->pizza = $this->producto('PIZ', 'Pizza', 900);
        $this->cerveza = $this->producto('CER', 'Cerveza', 200, ['controla_stock' => true, 'stock' => 10]);
        app(ArqueoCajaService::class)->abrir('500', $this->admin->id, $this->empresa);
    }

    private function producto(string $codigo, string $nombre, float $precio, array $extra = []): Producto
    {
        return Producto::create(['empresa_id' => $this->empresa->id, 'codigo' => $codigo, 'nombre' => $nombre, 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 10, 'precio' => $precio, 'tasa_itbis' => TasaItbis::EXENTO, 'controla_stock' => false, 'activo' => true, ...$extra]);
    }

    private function pago(array $extra = []): array
    {
        return ['forma_pago' => 'efectivo', 'efectivo' => '2000', 'comprobante' => ComprobanteVenta::SIN_COMPROBANTE, ...$extra];
    }

    private function oferta(TipoPromocion $tipo, ?float $valor, array $extra = [], ?Producto $producto = null): Promocion
    {
        $p = Promocion::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Oferta '.$tipo->value, 'tipo' => $tipo, 'valor' => $valor,
            'fecha_inicio' => now()->toDateString(), 'fecha_fin' => now()->toDateString(), 'activa' => true, ...$extra]);
        $p->productos()->attach(($producto ?? $this->cerveza)->id);

        return $p;
    }

    private function mesa(): Comanda
    {
        return $this->servicio->abrirMesa($this->empresa, $this->mesa->id, $this->admin, 2);
    }

    private function ronda(Comanda $c, Producto ...$productos): void
    {
        foreach ($productos as $p) {
            $this->servicio->agregar($this->empresa, $c->id, $this->admin, $p->id);
        }
        $this->servicio->enviar($this->empresa, $c->id, $this->admin);
    }

    public function test_el_2x1_cuenta_las_rondas_de_la_mesa_y_la_factura_cobra_lo_mismo(): void
    {
        $this->oferta(TipoPromocion::DOS_POR_UNO, null);
        $c = $this->mesa();
        $this->ronda($c, $this->cerveza);
        $this->assertSame('200.00', $c->fresh()->total);
        $this->ronda($c, $this->cerveza);
        $this->assertSame('200.00', $c->fresh()->total);
        $this->ronda($c, $this->cerveza);
        $this->assertSame('400.00', $c->fresh()->total);

        $venta = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago())['venta'];
        $this->assertSame('400.00', $venta->total);
        $this->assertSame('200.00', (string) $venta->detalles->first()->descuento);
    }

    public function test_la_gratis_del_2x1_es_la_mas_barata(): void
    {
        $this->oferta(TipoPromocion::DOS_POR_UNO, null);
        [$lineas] = app(PromocionService::class)->aplicar([
            ['producto_id' => $this->cerveza->id, 'cantidad' => 1, 'precio_unitario' => '250.00'],
            ['producto_id' => $this->cerveza->id, 'cantidad' => 2, 'precio_unitario' => '200.00'],
            ['producto_id' => $this->cerveza->id, 'cantidad' => 1, 'precio_unitario' => '225.00'],
        ], $this->empresa);

        $this->assertSame([0.0, 400.0, 0.0], array_map(fn (array $l) => (float) ($l['descuento'] ?? 0), $lineas));
    }

    public function test_vale_la_hora_en_que_se_pidio_y_no_la_del_cobro(): void
    {
        $this->travelTo('2026-12-30 17:30:00'); // miércoles
        $this->oferta(TipoPromocion::PORCENTAJE, 50, ['dias' => [3], 'hora_inicio' => '17:00', 'hora_fin' => '19:00']);
        $c = $this->mesa();
        $this->ronda($c, $this->cerveza);

        $this->travelTo('2026-12-30 19:30:00');
        $this->ronda($c, $this->cerveza);
        $this->assertSame('300.00', $c->fresh()->total);
        $this->assertSame('300.00', $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago())['venta']->total);
    }

    public function test_dos_ofertas_del_mismo_producto_a_distinta_hora(): void
    {
        $this->travelTo('2026-12-30 12:00:00');
        $this->oferta(TipoPromocion::PORCENTAJE, 10, ['nombre' => 'Mediodia', 'hora_inicio' => '11:00', 'hora_fin' => '14:00']);
        $this->oferta(TipoPromocion::PORCENTAJE, 50, ['nombre' => 'Happy', 'hora_inicio' => '17:00', 'hora_fin' => '19:00']);
        $c = $this->mesa();
        $this->ronda($c, $this->cerveza);
        $this->travelTo('2026-12-30 18:00:00');
        $this->ronda($c, $this->cerveza);

        $t = $this->servicio->totales($c->fresh());
        $this->assertEquals(['Happy' => '100.00', 'Mediodia' => '20.00'], $t['ofertas']);
        $this->assertSame('280.00', $t['total']);
    }

    public function test_dias_y_horas_incluso_pasando_la_medianoche(): void
    {
        $p = $this->oferta(TipoPromocion::PORCENTAJE, 10, ['fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31', 'dias' => [5], 'hora_inicio' => '22:00', 'hora_fin' => '02:00'])->fresh();
        foreach (['2026-12-18 21:59' => false, '2026-12-18 22:00' => true, '2026-12-19 01:59' => true, '2026-12-19 02:00' => false, '2026-12-18 01:00' => false, '2026-12-19 23:00' => false] as $hora => $vale) {
            $this->assertSame($vale, $p->aplicaEn(now()->parse($hora)), $hora);
        }
        $this->assertSame('Vie, 10:00 p. m. a 2:00 a. m.', $p->cuandoTexto());

        // Último día de vigencia: la madrugada siguiente todavía es de esa noche.
        $p->update(['dias' => null]);
        $this->travelTo('2027-01-01 01:00:00');
        [, $aplicadas] = app(PromocionService::class)->aplicar([['producto_id' => $this->cerveza->id, 'cantidad' => 1, 'precio_unitario' => '200.00']], $this->empresa);
        $this->assertCount(1, $aplicadas);
        $this->assertSame([], app(PromocionService::class)->aplicar([['producto_id' => $this->cerveza->id, 'cantidad' => 1, 'precio_unitario' => '200.00']], $this->empresa, now()->addHours(2))[1]);
    }

    public function test_la_cuenta_y_la_pantalla_explican_la_oferta(): void
    {
        $this->pizza->update(['tasa_itbis' => TasaItbis::DIECIOCHO]);
        $this->oferta(TipoPromocion::PORCENTAJE, 20, ['nombre' => 'Martes de pizza'], $this->pizza);
        $c = $this->mesa();
        $this->ronda($c, $this->pizza);

        $doc = DocumentoComanda::cuenta($c->fresh());
        $this->assertSame('900.00', $doc->lineas[0]['importe']);
        $this->assertSame('-180.00', $doc->resumen['Oferta Martes de pizza']);
        $this->assertSame(str_replace(',', '', $doc->total), $c->fresh()->total);

        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->assertSee('Martes de pizza')->assertSee('180.00');
        $this->assertSame([$this->pizza->id => 'Martes de pizza'], Livewire::test(Mesas::class)->instance()->ofertasDeHoy());
    }

    public function test_dividida_el_2x1_cuenta_dentro_de_cada_cuenta(): void
    {
        $this->oferta(TipoPromocion::DOS_POR_UNO, null);
        $c = $this->mesa();
        $this->ronda($c, $this->cerveza, $this->cerveza, $this->cerveza);
        $id = $c->detalles()->value('id');
        $this->servicio->dividir($this->empresa, $c->id, $this->admin, [
            ['linea' => $id, 'cuentas' => [1]], ['linea' => $id, 'cuentas' => [1]], ['linea' => $id, 'cuentas' => [2]],
        ]);

        $c = $c->fresh();
        $this->assertSame([1 => '200.00', 2 => '200.00'], $this->servicio->totalesPorCuenta($c));
        $this->assertSame('400.00', $c->total);
    }

    public function test_si_apagan_la_oferta_con_la_mesa_abierta_el_cobro_ensena_lo_que_cobra(): void
    {
        $oferta = $this->oferta(TipoPromocion::PORCENTAJE, 50);
        $c = $this->mesa();
        $this->ronda($c, $this->cerveza);
        $this->assertSame('100.00', $c->fresh()->total);
        $oferta->update(['activa' => false]);

        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('abrirCobro')->assertSet('cobrando', true);
        $this->assertSame('200.00', $c->fresh()->total);
    }

    public function test_se_crea_un_happy_hour_desde_la_pantalla(): void
    {
        $this->get(PromocionResource::getUrl('create'))->assertOk();
        $datos = ['nombre' => 'Happy hour', 'tipo' => '2x1', 'fecha_inicio' => '2026-12-01', 'fecha_fin' => '2026-12-31', 'dias' => ['4', '5'], 'productos' => [$this->cerveza->id], 'activa' => true];
        Livewire::test(CreatePromocion::class)->fillForm([...$datos, 'hora_inicio' => '17:00'])->call('create')->assertHasFormErrors(['hora_fin']);
        Livewire::test(CreatePromocion::class)->fillForm([...$datos, 'hora_inicio' => '17:00', 'hora_fin' => '19:00'])->call('create')->assertHasNoFormErrors();

        $this->assertSame('Jue, Vie, 5:00 p. m. a 7:00 p. m.', Promocion::first()->cuandoTexto());
    }

    public function test_la_oferta_de_otra_empresa_no_se_aplica(): void
    {
        $otra = Empresa::factory()->create();
        $this->oferta(TipoPromocion::PORCENTAJE, 50, ['empresa_id' => $otra->id]);
        $c = $this->mesa();
        $this->ronda($c, $this->cerveza);
        $this->assertSame('200.00', $c->fresh()->total);
    }
}
