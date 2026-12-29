<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\EstadoComanda;
use App\Enums\FormaPago;
use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Exceptions\VentaInvalidaException;
use App\Filament\Pages\Mesas;
use App\Models\AreaRestaurante;
use App\Models\ArqueoCaja;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\Role;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\ComandaService;
use App\Services\Dgii\EcfBuilder;
use App\Services\RolesEmpresaService;
use App\Support\ComprobanteVenta;
use App\Support\DocumentoComanda;
use App\Support\FacturaImpresa;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use ReflectionMethod;
use RuntimeException;
use Tests\TestCase;

/** Cuenta separada (cada quien lo suyo, con artículos compartidos) y una factura pagada entre varios. */
class DividirCuentaTest extends TestCase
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

    /** Una pizza (900) y tres cervezas (600), ya en cocina. */
    private function cuenta(bool $enviar = true): Comanda
    {
        $c = $this->servicio->abrirMesa($this->empresa, $this->mesa->id, $this->admin, 3);
        foreach ([$this->pizza, $this->cerveza, $this->cerveza, $this->cerveza] as $p) {
            $this->servicio->agregar($this->empresa, $c->id, $this->admin, $p->id);
        }
        if ($enviar) {
            $this->servicio->enviar($this->empresa, $c->id, $this->admin);
        }

        return $c->fresh();
    }

    /** Pizza entre los tres; cervezas: una de la 1 y dos de la 3. */
    private function reparto(Comanda $c): array
    {
        [$pizza, $cerveza] = $c->detalles()->pluck('id')->all();

        return [['linea' => $pizza, 'cuentas' => [1, 2, 3]], ['linea' => $cerveza, 'cuentas' => [1]], ['linea' => $cerveza, 'cuentas' => [3]], ['linea' => $cerveza, 'cuentas' => [3]]];
    }

    private function pago(array $extra = []): array
    {
        return ['forma_pago' => 'efectivo', 'efectivo' => '2000', 'comprobante' => ComprobanteVenta::SIN_COMPROBANTE, ...$extra];
    }

    public function test_cada_quien_lo_suyo_con_un_plato_compartido(): void
    {
        $c = $this->cuenta();
        $this->servicio->dividir($this->empresa, $c->id, $this->admin, $this->reparto($c));
        $c->refresh();
        $this->assertSame([1 => '499.70', 2 => '299.70', 3 => '700.60'], $this->servicio->totalesPorCuenta($c));
        $this->assertSame('1500.00', (string) $c->total);

        $papel = DocumentoComanda::cuenta($c, 2);
        $this->assertSame(['Mesa 1 - Cuenta 2', '299.70', '1/3'], [$papel->titulo, $papel->total, $papel->lineas[0]['cantidad']]);

        // Se cobra la 2 y luego la 1: cada una con su factura; la mesa sigue ocupada.
        $dos = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['cuenta' => 2]))['venta'];
        $this->assertSame('299.70', (string) $dos->total);
        $this->assertSame($c->id, $this->mesa->fresh()->cuenta()?->id);
        $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['cuenta' => 1, 'forma_pago' => 'tarjeta']));
        $c->refresh();
        $this->assertFalse($c->dividida(), 'Con una sola por cobrar ya no hay división.');
        $this->assertSame('700.60', (string) $c->total);

        // La cocina siempre ve el pedido entero.
        $this->assertSame([['1', 'Pizza'], ['3', 'Cerveza']], array_map(fn ($l) => [$l['cantidad'], $l['descripcion']], DocumentoComanda::cocinaPorArea($c, 1, true)[0]->lineas));

        $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago());
        $this->assertNull($this->mesa->fresh()->cuenta());
        $this->assertSame(3, Venta::count());
        $this->assertSame('1500.00', bcadd((string) Venta::sum('total'), '0', 2));
        $this->assertSame('7.000', (string) $this->cerveza->fresh()->stock);
        $this->assertSame(3, Comanda::where('estado', EstadoComanda::COBRADA)->whereNotNull('venta_id')->count());

        $r = app(ArqueoCajaService::class)->resumen(app(ArqueoCajaService::class)->arqueoAbiertoDe($this->admin->id, $this->empresa));
        $this->assertSame('1500.30', $r['efectivo_esperado']);
    }

    public function test_reparto_incompleto_viejo_o_manipulado_no_pasa(): void
    {
        $c = $this->cuenta();
        $bueno = $this->reparto($c);
        $otraEmpresa = Empresa::factory()->create();

        foreach ([
            [], array_slice($bueno, 0, 3), [...$bueno, $bueno[1]], [...array_slice($bueno, 0, 3), ['linea' => 999999, 'cuentas' => [1]]],
            [...array_slice($bueno, 0, 3), ['linea' => $bueno[3]['linea'], 'cuentas' => []]], [...array_slice($bueno, 0, 3), ['linea' => $bueno[3]['linea'], 'cuentas' => [99, -1, 'x']]],
            [...array_slice($bueno, 0, 3), 'x'], array_map(fn ($r) => [...$r, 'cuentas' => [2]], $bueno),
        ] as $malo) {
            $this->falla(fn () => $this->servicio->dividir($this->empresa, $c->id, $this->admin, $malo));
        }
        $this->falla(fn () => $this->servicio->dividir($otraEmpresa, $c->id, $this->admin, $bueno));
        $this->assertSame(2, $c->detalles()->count());

        $this->servicio->dividir($this->empresa, $c->id, $this->admin, $bueno);
        $this->falla(fn () => $this->servicio->dividir($this->empresa, $c->id, $this->admin, $bueno));
        $this->falla(fn () => $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['cuenta' => 9])));
        $this->falla(fn () => $this->servicio->anularLinea($this->empresa, $c->id, $this->admin, $c->detalles()->where('cantidad', '<', 1)->first()->id, 'se cayó'));
    }

    private function falla(callable $intento): void
    {
        try {
            $intento();
        } catch (RuntimeException|VentaInvalidaException) {
            $this->assertSame(0, Venta::count());

            return;
        }
        $this->fail('Debió rechazarse.');
    }

    public function test_quitar_la_division_deja_todo_como_estaba(): void
    {
        $c = $this->cuenta();
        $this->servicio->dividir($this->empresa, $c->id, $this->admin, $this->reparto($c));
        $this->servicio->quitarDivision($this->empresa, $c->id, $this->admin);
        $c->refresh();
        $this->assertSame([['1.000', 1], ['3.000', 1]], $c->detalles->map(fn ($d) => [(string) $d->cantidad, $d->cuenta])->all());
        $this->assertSame([1, '1500.00'], [$c->cuentas, (string) $c->total]);

        // Si alguien la juntó mientras la caja cobraba «la 2», no se cobra todo por error.
        $this->falla(fn () => $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['cuenta' => 2, 'forma_pago' => 'tarjeta'])));
    }

    public function test_piden_mas_despues_de_dividir_y_no_se_divide_sin_enviar(): void
    {
        $c = $this->cuenta(false);
        $this->falla(fn () => $this->servicio->dividir($this->empresa, $c->id, $this->admin, $this->reparto($c)));
        $this->servicio->enviar($this->empresa, $c->id, $this->admin);
        $this->servicio->dividir($this->empresa, $c->id, $this->admin, $this->reparto($c));
        $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['cuenta' => 1]));

        $this->servicio->agregar($this->empresa, $c->id, $this->admin, $this->cerveza->id);
        $this->assertSame([1 => '200.00', 2 => '299.70', 3 => '700.60'], $this->servicio->totalesPorCuenta($c->fresh()));
        $r = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['cuenta' => 1]));
        $this->assertSame(['200.00', 2], [(string) $r['venta']->total, $r['envio']]);
        $this->assertSame(['Cerveza'], array_column(DocumentoComanda::cocinaPorArea($c->fresh(), 2)[0]->lineas, 'descripcion'));
    }

    public function test_una_factura_pagada_entre_varios(): void
    {
        $c = $this->cuenta();
        $pagos = [['forma' => 'efectivo', 'monto' => 500, 'recibido' => 1000], ['forma' => 'tarjeta', 'monto' => 500], ['forma' => 'transferencia', 'monto' => 500]];

        foreach ([[], array_slice($pagos, 0, 2), [...$pagos, $pagos[1]], [...array_slice($pagos, 0, 2), ['forma' => 'mixto', 'monto' => 500]],
            [...array_slice($pagos, 1), ['forma' => 'efectivo', 'monto' => 500, 'recibido' => 100]], [...$pagos, ['forma' => 'efectivo', 'monto' => -5]], ['x', ...$pagos]] as $malos) {
            $this->falla(fn () => $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['forma_pago' => 'varios', 'pagos' => $malos])));
        }

        $venta = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['forma_pago' => 'varios', 'pagos' => $pagos]))['venta']->fresh();
        $this->assertSame(FormaPago::MIXTO, $venta->forma_pago);
        $this->assertSame(['1000.00', '500.00', '500.00', '500.00'], [(string) $venta->monto_efectivo, (string) $venta->monto_tarjeta, (string) $venta->monto_transferencia, (string) $venta->vuelto]);
        $this->assertSame(['Forma de pago' => 'Mixto', 'Efectivo' => 'RD$ 1,000.00', 'Tarjeta' => 'RD$ 500.00', 'Transferencia' => 'RD$ 500.00', 'Devuelta' => 'RD$ 500.00'], FacturaImpresa::pago($venta));

        $r = app(ArqueoCajaService::class)->resumen(app(ArqueoCajaService::class)->arqueoAbiertoDe($this->admin->id, $this->empresa));
        $this->assertSame(['1000.00', '500.00', '500.00'], [$r['efectivo_esperado'], bcadd($r['ventas_tarjeta'], '0', 2), bcadd($r['ventas_transferencia'], '0', 2)]);

        // Todos en efectivo: factura en efectivo, no mixta.
        $c = $this->cuenta();
        $venta = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['forma_pago' => 'varios', 'pagos' => array_fill(0, 3, ['forma' => 'efectivo', 'monto' => 500])]))['venta'];
        $this->assertSame([FormaPago::EFECTIVO, '1500.00'], [$venta->forma_pago, (string) $venta->monto_efectivo]);
    }

    public function test_el_ecf_declara_lo_compartido_con_dos_decimales(): void
    {
        $c = $this->cuenta();
        $this->servicio->dividir($this->empresa, $c->id, $this->admin, $this->reparto($c));
        $venta = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['cuenta' => 2]))['venta'];
        $item = (new ReflectionMethod(EcfBuilder::class, 'item'))->invoke(app(EcfBuilder::class), $venta->detalles()->with('producto')->first(), 0);
        $this->assertSame(['0.33', '299.70'], [$item['CantidadItem'], $item['MontoItem']]);
        $this->assertEqualsWithDelta(299.70, (float) $item['CantidadItem'] * (float) $item['PrecioUnitarioItem'], 0.005);
    }

    public function test_en_la_pantalla(): void
    {
        $c = $this->cuenta();
        $p = Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->assertSee('Dividir cuenta')
            ->call('abrirDivision')->assertSet('dividiendo', true)->assertSee('Cada quien lo suyo');
        $this->assertCount(4, $p->instance()->unidadesPorDividir($c->load('detalles')));

        $p->call('dividir', [])->assertSet('dividiendo', true)
            ->call('dividir', $this->reparto($c))->assertSet('dividiendo', false)->assertSee('Quitar división')->assertSee('299.70')
            ->call('abrirCobro')->assertSet('cobrando', false)
            ->call('abrirCobro', 7)->assertSet('cobrando', false)
            ->call('imprimirCuenta', 2)->assertDispatched('abrir-ticket', fn ($e, array $d) => str_contains($d['url'], 'cuenta=2'))
            ->call('abrirCobro', 2)->assertSet('cobrando', true)
            ->call('cobrar', $this->pago())->assertSet('comandaId', $c->id)->assertSet('cobrando', false)
            ->call('quitarDivision')->call('cobrarEntre', 2)->assertSet('cobrando', true)->assertSet('personasCobro', 2)
            ->call('cobrar', $this->pago(['forma_pago' => 'varios', 'pagos' => [['forma' => 'tarjeta', 'monto' => '600.30'], ['forma' => 'efectivo', 'monto' => '600']]]))
            ->assertSet('comandaId', null);
        $this->assertSame(2, Venta::count());
        $this->get(route('comandas.imprimir', [$c, 'cuenta', 'cuenta' => 9]))->assertNotFound();
    }

    public function test_mesero_divide_pero_no_cobra(): void
    {
        $mesero = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $mesero->assignRole('Mesero');
        $c = $this->cuenta();
        $this->actingAs($mesero);
        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('abrirDivision')->assertDontSee('Cobrar entre')
            ->call('dividir', $this->reparto($c))->call('abrirCobro', 1)->assertSet('cobrando', false)
            ->call('cobrarEntre', 3)->assertSet('cobrando', false);
        $this->assertSame(3, $c->fresh()->cuentas);
    }

    public function test_el_administrador_decide_quien_divide(): void
    {
        $cajera = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $cajera->assignRole('Cajera');
        $rol = Role::where('empresa_id', $this->empresa->id)->where('name', 'Cajera')->sole();
        $rol->revokePermissionTo('comandas.dividir');
        $c = $this->cuenta();
        $this->actingAs($cajera->fresh());
        app(ArqueoCajaService::class)->abrir('0', $cajera->id, $this->empresa);

        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->assertSee('Imprimir cuenta')->assertDontSee('Dividir cuenta')
            ->call('abrirDivision')->assertSet('dividiendo', false)
            ->call('dividir', $this->reparto($c))->call('abrirCobro')->assertSet('cobrando', true)->assertDontSee('Entre varias personas')
            ->call('cobrar', $this->pago(['forma_pago' => 'varios', 'pagos' => [['forma' => 'tarjeta', 'monto' => 1500]]]));
        $this->assertSame([1, 0], [$c->fresh()->cuentas, Venta::count()]);

        // Lo que otro ya dividió sí lo cobra, pero no lo puede juntar.
        $this->servicio->dividir($this->empresa, $c->id, $this->admin, $this->reparto($c));
        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->assertDontSee('Quitar división')
            ->call('quitarDivision')->call('abrirCobro', 2)->call('cobrar', $this->pago());
        $this->assertSame([3, 1], [$c->fresh()->cuentas, Venta::count()]);

        $rol->givePermissionTo('comandas.dividir');
        $this->actingAs($cajera->fresh());
        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->assertSee('Quitar división');
    }

    public function test_la_actualizacion_conserva_a_quien_ya_podia(): void
    {
        DB::table('permissions')->where('name', 'comandas.dividir')->delete();
        (require database_path('migrations/2026_12_29_000005_permiso_dividir_cuenta.php'))->up();
        $con = Role::where('empresa_id', $this->empresa->id)->whereHas('permissions', fn ($q) => $q->where('name', 'comandas.dividir'))->orderBy('name')->pluck('name')->all();
        $this->assertSame(['Administrador', 'Cajera', 'Mesero', 'Vendedor'], $con);
    }

    public function test_numero_de_aprobacion_de_la_tarjeta(): void
    {
        $c = $this->cuenta();
        $total = (float) $c->fresh()->total;
        $venta = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['forma_pago' => 'varios', 'pagos' => [
            ['forma' => 'tarjeta', 'monto' => 100, 'aprobacion' => '012345'],
            ['forma' => 'tarjeta', 'monto' => 100, 'aprobacion' => 'a9b7'],
            ['forma' => 'efectivo', 'monto' => $total - 200, 'aprobacion' => '777'],
        ]]))['venta']->fresh();

        $this->assertSame('012345, A9B7', $venta->aprobacion_tarjeta);
        $this->assertSame('012345, A9B7', FacturaImpresa::pago($venta)['Aprobación']);

        // En el cierre sale para cuadrar con el verifone.
        $arqueo = ArqueoCaja::sole();
        $servicio = app(ArqueoCajaService::class);
        $html = view('arqueos-caja.arqueo', ['arqueo' => $arqueo, 'empresa' => $this->empresa, 'r' => $servicio->resumen($arqueo), 'tarjetas' => $servicio->cobrosConTarjeta($arqueo)])->render();
        $this->assertStringContainsString('012345, A9B7', $html);
        $this->assertStringContainsString('200.00', $html);
    }

    public function test_no_deja_guardar_el_numero_de_la_tarjeta(): void
    {
        $c = $this->cuenta();
        $this->falla(fn () => $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['forma_pago' => 'tarjeta', 'aprobacion' => '4111111111111111'])));
        $this->assertSame(0, Venta::count());

        // Es opcional, y en efectivo no se guarda.
        $venta = $this->servicio->cobrar($this->empresa, $c->id, $this->admin, $this->pago(['aprobacion' => '123']))['venta'];
        $this->assertNull($venta->fresh()->aprobacion_tarjeta);
    }
}
