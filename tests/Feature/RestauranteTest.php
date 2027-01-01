<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AnchoPapel;
use App\Enums\EstadoComanda;
use App\Enums\EstadoVenta;
use App\Enums\FormaPago;
use App\Enums\Modulo;
use App\Enums\ModuloImpresion;
use App\Enums\OrigenVenta;
use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoComanda;
use App\Enums\TipoConexionImpresora;
use App\Enums\TipoProducto;
use App\Filament\Pages\Mesas;
use App\Filament\Resources\AreaRestauranteResource\Pages\CreateAreaRestaurante;
use App\Filament\Resources\AreaRestauranteResource\Pages\EditAreaRestaurante;
use App\Filament\Resources\EmpresaResource\Pages\CreateEmpresa;
use App\Models\AreaRestaurante;
use App\Models\ArqueoCaja;
use App\Models\Cliente;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\Impresora;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\TrabajoImpresion;
use App\Models\TurnoDelivery;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\ComandaService;
use App\Services\DeliveryService;
use App\Services\Impresion\GavetaService;
use App\Services\Impresion\ImpresionComandaService;
use App\Services\ModulosEmpresaService;
use App\Services\PlanoService;
use App\Services\RolesEmpresaService;
use App\Support\ComprobanteVenta;
use App\Support\DocumentoComanda;
use Database\Seeders\RestauranteDemoSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class RestauranteTest extends TestCase
{
    use RefreshDatabase;

    private ComandaService $servicio;

    private Empresa $empresa;

    private User $admin;

    private User $mesero;

    private Mesa $mesa;

    private Producto $plato;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->empresa = $this->empresaDefault;
        $this->empresa->update(['perfil' => PerfilEmpresa::RESTAURANTE]);
        $this->empresa->config()->update(['permite_ventas_sin_comprobante' => true, 'aplica_itbis' => true, 'precio_incluye_itbis' => false, 'permite_stock_negativo' => false]);
        app(RolesEmpresaService::class)->sembrarRolesBase($this->empresa);
        setPermissionsTeamId($this->empresa->id);

        $this->admin = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $this->admin->assignRole('Administrador');
        $this->mesero = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $this->mesero->assignRole('Mesero');
        $this->actingAs($this->admin);

        $area = AreaRestaurante::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Salón']);
        $this->mesa = $this->crearMesa($area, '1');
        $this->plato = $this->crearProducto('HAM', 'Hamburguesa', 100);
        $this->servicio = app(ComandaService::class);
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);
    }

    private function crearMesa(AreaRestaurante $area, string $nombre): Mesa
    {
        return Mesa::create(['empresa_id' => $area->empresa_id, 'area_restaurante_id' => $area->id, 'nombre' => $nombre]);
    }

    private function crearProducto(string $codigo, string $nombre, float $precio, array $extra = []): Producto
    {
        return Producto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => $codigo, 'nombre' => $nombre, 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 10, 'precio' => $precio, 'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => false, 'activo' => true, ...$extra,
        ]);
    }

    private function abrirConPlatos(int $cantidad = 1): Comanda
    {
        $comanda = $this->servicio->abrirMesa($this->empresa, $this->mesa->id, $this->mesero, 2);
        for ($i = 0; $i < $cantidad; $i++) {
            $this->servicio->agregar($this->empresa, $comanda->id, $this->mesero, $this->plato->id);
        }

        return $comanda->fresh();
    }

    private function abrirCaja(): void
    {
        app(ArqueoCajaService::class)->abrir('500', $this->admin->id, $this->empresa);
    }

    private function pago(array $extra = []): array
    {
        return ['forma_pago' => FormaPago::EFECTIVO->value, 'efectivo' => '1000', 'comprobante' => ComprobanteVenta::SIN_COMPROBANTE, ...$extra];
    }

    public function test_una_mesa_solo_tiene_una_cuenta_abierta(): void
    {
        $this->abrirConPlatos();

        try {
            $this->servicio->abrirMesa($this->empresa, $this->mesa->id, $this->mesero);
            $this->fail('Abrió dos cuentas en la misma mesa.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ocupada', $e->getMessage());
        }

        // Y la base lo impide aunque alguien se salte el servicio.
        $this->expectException(UniqueConstraintViolationException::class);
        Comanda::create(['empresa_id' => $this->empresa->id, 'numero' => 99, 'tipo' => TipoComanda::MESA, 'mesa_id' => $this->mesa->id, 'mesero_id' => $this->mesero->id]);
    }

    public function test_el_mismo_plato_se_suma_y_el_total_lleva_itbis(): void
    {
        $comanda = $this->abrirConPlatos(2);

        $this->assertCount(1, $comanda->detalles);
        $this->assertSame('2', $comanda->detalles->first()->cantidadTexto());
        $this->assertSame('236.00', $comanda->total);
    }

    public function test_cada_envio_lleva_solo_lo_nuevo(): void
    {
        $comanda = $this->abrirConPlatos();
        $linea = $comanda->detalles->first();
        $this->servicio->anotar($this->empresa, $comanda->id, $this->mesero, $linea->id, 'sin cebolla');
        $this->assertSame(1, $this->servicio->enviar($this->empresa, $comanda->id, $this->mesero));
        $this->assertNull($this->servicio->enviar($this->empresa, $comanda->id, $this->mesero));

        $papas = $this->crearProducto('PAP', 'Papas', 50);
        $this->servicio->agregar($this->empresa, $comanda->id, $this->mesero, $papas->id);
        $this->assertSame(2, $this->servicio->enviar($this->empresa, $comanda->id, $this->mesero));

        $primero = DocumentoComanda::cocinaPorArea($comanda->fresh(), 1)[0];
        $segundo = DocumentoComanda::cocinaPorArea($comanda->fresh(), 2)[0];
        $this->assertSame([['cantidad' => '1', 'descripcion' => 'Hamburguesa', 'detalle' => [], 'nota' => 'sin cebolla', 'importe' => null]], $primero->lineas);
        $this->assertSame(['Papas'], array_column($segundo->lineas, 'descripcion'));

        $bytes = app(ImpresionComandaService::class)->bytes($primero, AnchoPapel::MM80);
        $this->assertStringContainsString('SIN CEBOLLA', $bytes);
        $this->assertStringContainsString('Mesa 1', $bytes);
    }

    public function test_la_comanda_deja_espacio_para_el_gancho_y_entre_articulos_y_la_cuenta_no(): void
    {
        $comanda = $this->servicio->abrirMesa($this->empresa, $this->mesa->id, $this->mesero);
        $papas = Producto::create(['empresa_id' => $this->empresa->id, 'codigo' => 'PAP2', 'nombre' => 'Papas', 'tipo' => TipoProducto::PRODUCTO, 'costo' => 10, 'precio' => 50, 'tasa_itbis' => TasaItbis::EXENTO, 'controla_stock' => false, 'activo' => true]);
        foreach ([$this->plato, $papas] as $p) {
            $this->servicio->agregar($this->empresa, $comanda->id, $this->mesero, $p->id);
        }
        $this->servicio->enviar($this->empresa, $comanda->id, $this->mesero);
        $avance = fn (int $lineas): string => "\x1bd".chr($lineas);
        $imprimir = fn (DocumentoComanda $d): string => app(ImpresionComandaService::class)->bytes($d, AnchoPapel::MM80);

        $cocina = $imprimir(DocumentoComanda::cocinaPorArea($comanda->fresh(), 1)[0]);
        $gancho = $avance(DocumentoComanda::LINEAS_PARA_EL_GANCHO);
        $this->assertLessThan(strpos($cocina, 'COMANDA'), strpos($cocina, $gancho));
        $this->assertStringContainsString("1 x Hamburguesa\n\x1d!\x00\x1bE\x00\n", $cocina);

        $this->assertStringNotContainsString($gancho, $imprimir(DocumentoComanda::cuenta($comanda->fresh())));
    }

    public function test_lo_enviado_no_se_quita_solo_se_anula_con_permiso_y_motivo(): void
    {
        $comanda = $this->abrirConPlatos(2);
        $linea = $comanda->detalles->first();
        $this->servicio->enviar($this->empresa, $comanda->id, $this->mesero);

        foreach ([
            fn () => $this->servicio->cambiarCantidad($this->empresa, $comanda->id, $this->admin, $linea->id, -1),
            fn () => $this->servicio->anularLinea($this->empresa, $comanda->id, $this->mesero, $linea->id, 'me equivoqué'),
            fn () => $this->servicio->anularLinea($this->empresa, $comanda->id, $this->admin, $linea->id, ' '),
            fn () => $this->servicio->cancelar($this->empresa, $comanda->id, $this->mesero, 'se fueron'),
        ] as $intento) {
            try {
                $intento();
                $this->fail('Quitó algo ya enviado a cocina.');
            } catch (RuntimeException) {
                $this->assertFalse($linea->fresh()->anulado());
            }
        }

        $this->servicio->anularLinea($this->empresa, $comanda->id, $this->admin, $linea->id, 'cliente se arrepintió');
        $this->assertSame($this->admin->id, $linea->fresh()->anulado_por);
        $this->assertSame('0.00', $comanda->fresh()->total);
    }

    public function test_cobrar_registra_la_venta_en_la_caja_y_libera_la_mesa(): void
    {
        $comanda = $this->abrirConPlatos(2);

        try {
            $this->servicio->cobrar($this->empresa, $comanda->id, $this->admin, $this->pago());
            $this->fail('Cobró sin caja abierta.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('caja', $e->getMessage());
        }

        $this->abrirCaja();
        $r = $this->servicio->cobrar($this->empresa, $comanda->id, $this->admin, $this->pago());

        $this->assertSame(1, $r['envio'], 'Lo que no se había enviado sale a cocina al cobrar.');
        $this->assertSame(OrigenVenta::RESTAURANTE, $r['venta']->origen);
        $this->assertSame('236.00', (string) $r['venta']->total);
        $this->assertSame('764.00', (string) $r['venta']->fresh()->vuelto);
        $this->assertSame($r['venta']->id, $comanda->fresh()->venta_id);
        $this->assertNull($this->mesa->fresh()->comandaViva);

        $arqueo = app(ArqueoCajaService::class)->arqueoAbiertoDe($this->admin->id, $this->empresa);
        $this->assertSame('736.00', app(ArqueoCajaService::class)->resumen($arqueo)['efectivo_esperado']);

        $this->expectExceptionMessage('ya está cobrada');
        $this->servicio->cobrar($this->empresa, $comanda->id, $this->admin, $this->pago());
    }

    public function test_un_cobro_que_no_cubre_no_registra_nada(): void
    {
        $this->abrirCaja();
        $comanda = $this->abrirConPlatos(2);

        foreach ([['efectivo' => '200'], ['efectivo' => '-5000'], ['forma_pago' => 'mixto', 'efectivo' => '0', 'tarjeta' => '5000'], ['forma_pago' => 'x']] as $malo) {
            try {
                $this->servicio->cobrar($this->empresa, $comanda->id, $this->admin, $this->pago($malo));
                $this->fail('Aceptó un pago inválido.');
            } catch (RuntimeException) {
                $this->assertSame(0, Venta::count());
            }
        }

        $this->assertSame(EstadoComanda::ABIERTA, $comanda->fresh()->estado);
        $this->assertNull($comanda->fresh()->detalles->first()->envio, 'El envío se revierte con el cobro.');

        $r = $this->servicio->cobrar($this->empresa, $comanda->id, $this->admin, $this->pago(['forma_pago' => 'mixto', 'efectivo' => '136', 'tarjeta' => '100']));
        $this->assertSame('100.00', (string) $r['venta']->monto_tarjeta);
        $this->assertNull($r['venta']->vuelto);
    }

    public function test_el_mesero_no_puede_cobrar(): void
    {
        $comanda = $this->abrirConPlatos();
        $this->expectExceptionMessage('No tienes permiso para cobrar');
        $this->servicio->cobrar($this->empresa, $comanda->id, $this->mesero, $this->pago());
    }

    public function test_la_existencia_cuenta_lo_pedido_en_otras_mesas(): void
    {
        $agua = $this->crearProducto('AGU', 'Agua', 40, ['controla_stock' => true, 'stock' => 2]);
        $comanda = $this->abrirConPlatos();
        $otra = $this->servicio->abrirOrden($this->empresa, TipoComanda::LLEVAR, $this->mesero, ['cliente_nombre' => 'Ana']);
        $this->servicio->agregar($this->empresa, $comanda->id, $this->mesero, $agua->id);
        $this->servicio->agregar($this->empresa, $otra->id, $this->mesero, $agua->id);

        $this->expectExceptionMessage('No queda suficiente');
        $this->servicio->agregar($this->empresa, $otra->id, $this->mesero, $agua->id);
    }

    public function test_los_tamanos_se_cobran_con_su_precio(): void
    {
        $refresco = $this->crearProducto('REF', 'Refresco', 60);
        $refresco->presentaciones()->updateOrCreate(['es_base' => true], ['empresa_id' => $this->empresa->id, 'nombre' => 'Pequeño', 'factor' => 1, 'precio' => 60, 'activa' => true]);
        $grande = $refresco->presentaciones()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Grande', 'factor' => 1, 'precio' => 110, 'es_base' => false, 'activa' => true]);

        $comanda = $this->servicio->abrirMesa($this->empresa, $this->mesa->id, $this->mesero);
        $linea = $this->servicio->agregar($this->empresa, $comanda->id, $this->mesero, $refresco->id, $grande->id);
        $this->assertSame('Refresco - Grande', $linea->descripcion);

        $this->abrirCaja();
        $venta = $this->servicio->cobrar($this->empresa, $comanda->id, $this->admin, $this->pago())['venta'];
        $this->assertSame('110.00', (string) $venta->detalles->first()->precio_unitario);
        $this->assertSame($grande->id, $venta->detalles->first()->presentacion_id);
    }

    public function test_mover_libera_la_mesa_anterior(): void
    {
        $dos = $this->crearMesa($this->mesa->area, '2');
        $comanda = $this->abrirConPlatos();
        $this->servicio->mover($this->empresa, $comanda->id, $this->mesero, $dos->id);

        $this->assertNull($this->mesa->fresh()->comandaViva);
        $this->assertSame($comanda->id, $dos->fresh()->comandaViva->id);
        $this->assertNotNull($this->servicio->abrirMesa($this->empresa, $this->mesa->id, $this->mesero));
    }

    public function test_unir_una_mesa_libre_la_ocupa_con_la_misma_cuenta(): void
    {
        $dos = $this->crearMesa($this->mesa->area, '2');
        $tres = $this->crearMesa($this->mesa->area, '3');
        $comanda = $this->abrirConPlatos();
        $this->servicio->unir($this->empresa, $comanda->id, $this->mesero, [$dos->id, $tres->id]);

        $this->assertSame('Mesa 1 + 2 + 3', $comanda->fresh()->titulo());
        $this->assertSame($comanda->id, $dos->fresh()->cuenta()->id);
        $this->servicio->enviar($this->empresa, $comanda->id, $this->mesero);
        $this->assertSame(['Monto bruto' => '100.00', 'ITBIS' => '18.00'], DocumentoComanda::cuenta($comanda->fresh())->resumen);
        $this->assertSame('Mesa 1 + 2 + 3', DocumentoComanda::cocinaPorArea($comanda->fresh(), 1)[0]->titulo);

        foreach ([fn () => $this->servicio->abrirMesa($this->empresa, $dos->id, $this->mesero), fn () => $this->servicio->mover($this->empresa, $comanda->id, $this->mesero, $tres->id)] as $malo) {
            try {
                $malo();
                $this->fail('Usó una mesa unida como si estuviera libre.');
            } catch (RuntimeException) {
                $this->addToAssertionCount(1);
            }
        }

        $this->servicio->separar($this->empresa, $comanda->id, $this->mesero, $tres->id);
        $this->assertNull($tres->fresh()->cuenta());

        $this->abrirCaja();
        $this->servicio->cobrar($this->empresa, $comanda->id, $this->admin, $this->pago());
        $this->assertNull($dos->fresh()->cuenta(), 'Al cobrar se liberan todas.');
        $nueva = $this->servicio->abrirMesa($this->empresa, $dos->id, $this->mesero);
        $this->assertSame('Mesa 2', $nueva->titulo());
        $this->assertSame('Mesa 1', $comanda->fresh()->titulo());
    }

    public function test_unir_dos_cuentas_junta_lo_pedido_y_se_cobra_una_vez(): void
    {
        $dos = $this->crearMesa($this->mesa->area, '2');
        $tres = $this->crearMesa($this->mesa->area, '3');
        $papas = $this->crearProducto('PAP', 'Papas', 50);
        $uno = $this->abrirConPlatos();
        $this->servicio->enviar($this->empresa, $uno->id, $this->mesero);
        $otra = $this->servicio->abrirMesa($this->empresa, $dos->id, $this->mesero, 3);
        $this->servicio->agregar($this->empresa, $otra->id, $this->mesero, $papas->id);
        $this->servicio->enviar($this->empresa, $otra->id, $this->mesero);
        $this->servicio->pedirCuenta($this->empresa, $otra->id, $this->mesero);
        $this->servicio->unir($this->empresa, $otra->id, $this->mesero, [$tres->id]);

        $this->servicio->unir($this->empresa, $uno->id, $this->mesero, [$dos->id]);
        $uno = $uno->fresh();
        $this->assertSame(['Mesa 1 + 2 + 3', '177.00', 5, 2], [$uno->titulo(), $uno->total, $uno->comensales, $uno->ultimo_envio]);
        $this->assertSame(['Papas'], array_column(DocumentoComanda::cocinaPorArea($uno, 2)[0]->lineas, 'descripcion'), 'Cada envío conserva lo suyo.');
        $this->assertSame([EstadoComanda::CANCELADA, "Unida a {$uno->etiquetaNumero()}"], [$otra->fresh()->estado, $otra->fresh()->motivo_cancelacion]);

        $this->abrirCaja();
        $this->assertSame('177.00', (string) $this->servicio->cobrar($this->empresa, $uno->id, $this->admin, $this->pago())['venta']->total);
        $this->assertSame(1, Venta::count());
        $this->assertSame(3, Mesa::libres()->count());
    }

    public function test_unir_no_acepta_mesas_ajenas_ni_ordenes_sin_mesa(): void
    {
        $dos = $this->crearMesa($this->mesa->area, '2');
        $ajena = Empresa::factory()->create();
        $mesaAjena = $this->crearMesa(AreaRestaurante::create(['empresa_id' => $ajena->id, 'nombre' => 'X']), '9');
        $comanda = $this->abrirConPlatos();
        $llevar = $this->servicio->abrirOrden($this->empresa, TipoComanda::LLEVAR, $this->mesero, ['cliente_nombre' => 'Ana']);

        foreach ([[$comanda, [$dos->id, $mesaAjena->id]], [$comanda, []], [$llevar, [$dos->id]]] as [$c, $ids]) {
            try {
                $this->servicio->unir($this->empresa, $c->id, $this->mesero, $ids);
                $this->fail('Unió lo que no debía.');
            } catch (RuntimeException) {
                $this->assertNull($dos->fresh()->cuenta(), 'O se unen todas o ninguna.');
            }
        }
    }

    public function test_unir_y_separar_desde_la_pantalla(): void
    {
        $dos = $this->crearMesa($this->mesa->area, '2');
        $this->abrirConPlatos();
        $pantalla = Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)
            ->callAction('unir', ['mesas' => [$dos->id]])->assertHasNoActionErrors()
            ->call('cerrarCuenta')->assertSee('con la 1')
            ->call('tocarMesa', $dos->id)->assertSee('Mesa 1 + 2');
        $pantalla->callAction('separar', ['mesa_id' => $dos->id])->assertHasNoActionErrors();
        $this->assertNull($dos->fresh()->cuenta());
    }

    public function test_pedir_la_cuenta_y_luego_pedir_mas(): void
    {
        $comanda = $this->abrirConPlatos();

        try {
            $this->servicio->pedirCuenta($this->empresa, $comanda->id, $this->mesero);
            $this->fail('Imprimió la cuenta con platos sin enviar.');
        } catch (RuntimeException) {
        }

        $this->servicio->enviar($this->empresa, $comanda->id, $this->mesero);
        $this->assertSame(EstadoComanda::POR_COBRAR, $this->servicio->pedirCuenta($this->empresa, $comanda->id, $this->mesero)->estado);
        $this->servicio->agregar($this->empresa, $comanda->id, $this->mesero, $this->plato->id);
        $this->assertSame(EstadoComanda::ABIERTA, $comanda->fresh()->estado);
    }

    public function test_delivery_se_asigna_al_motorista_al_cobrar(): void
    {
        $this->abrirCaja();
        $motorista = User::factory()->create(['empresa_id' => $this->empresa->id, 'es_motorista' => true]);
        $arqueo = app(ArqueoCajaService::class)->arqueoAbiertoDe($this->admin->id, $this->empresa);
        $turno = app(DeliveryService::class)->abrirTurno($this->empresa, $arqueo, $this->admin, $motorista->id, '100');

        $orden = $this->servicio->abrirOrden($this->empresa, TipoComanda::DELIVERY, $this->mesero, ['cliente_nombre' => 'Luis', 'direccion' => 'Calle 5 #10', 'telefono' => '809-555-1111']);
        $this->servicio->agregar($this->empresa, $orden->id, $this->mesero, $this->plato->id);
        $r = $this->servicio->cobrar($this->empresa, $orden->id, $this->admin, $this->pago(['turno_id' => $turno->id, 'cobra_motorista' => true]));

        $entrega = TurnoDelivery::find($turno->id)->entregas()->sole();
        $this->assertSame($r['venta']->id, $entrega->venta_id);
        $this->assertSame('Calle 5 #10', $entrega->direccion);
        $this->assertTrue($entrega->cobra_motorista);
    }

    public function test_aislamiento_entre_empresas(): void
    {
        $ajena = Empresa::factory()->create();
        $areaAjena = AreaRestaurante::create(['empresa_id' => $ajena->id, 'nombre' => 'Salón']);
        $mesaAjena = $this->crearMesa($areaAjena, '1');
        $usuarioAjeno = User::factory()->create(['empresa_id' => $ajena->id]);
        $comandaAjena = Comanda::create(['empresa_id' => $ajena->id, 'numero' => 1, 'tipo' => TipoComanda::MESA, 'mesa_id' => $mesaAjena->id, 'mesero_id' => $usuarioAjeno->id]);
        $platoAjeno = $this->crearProducto('AJE', 'Ajeno', 5, ['empresa_id' => $ajena->id]);
        $comanda = $this->abrirConPlatos();

        foreach ([
            fn () => $this->servicio->abrirMesa($this->empresa, $mesaAjena->id, $this->admin),
            fn () => $this->servicio->agregar($this->empresa, $comanda->id, $this->admin, $platoAjeno->id),
            fn () => $this->servicio->agregar($this->empresa, $comandaAjena->id, $this->admin, $this->plato->id),
            fn () => $this->servicio->mover($this->empresa, $comanda->id, $this->admin, $mesaAjena->id),
            fn () => $this->servicio->cancelar($this->empresa, $comandaAjena->id, $this->admin, 'motivo'),
        ] as $intento) {
            try {
                $intento();
                $this->fail('Tocó datos de otra empresa.');
            } catch (RuntimeException) {
            }
        }

        $this->get(route('comandas.imprimir', [$comandaAjena, 'cuenta']))->assertForbidden();

        Livewire::test(Mesas::class)->call('verOrden', $comandaAjena->id)->assertDontSee('C-0001 · '.$usuarioAjeno->name)
            ->call('verZona', (string) $areaAjena->id)->assertSee('Esta área todavía no tiene mesas');
    }

    public function test_la_pantalla_hace_el_recorrido_completo(): void
    {
        $this->abrirCaja();

        $pantalla = Livewire::test(Mesas::class)
            ->assertSeeHtml('aria-label="Mesa 1, libre"')
            ->call('tocarMesa', $this->mesa->id)->assertSee('Abrir mesa')
            ->call('abrirMesa', 3)->assertSet('agregando', true)->assertSee('Hamburguesa')
            ->call('agregar', $this->plato->id)
            ->call('enviar')->assertDispatched('abrir-ticket')
            ->call('imprimirCuenta')->assertSee('Por cobrar');

        $comanda = Comanda::sole();
        $this->assertSame(3, $comanda->comensales);
        $this->get(route('comandas.imprimir', [$comanda, 'cocina', 'envio' => 1]))->assertOk()->assertSee('Hamburguesa');
        $this->get(route('comandas.imprimir', [$comanda, 'cuenta']))->assertOk()->assertSee('118.00');

        $pantalla->call('abrirCobro')->assertSet('cobrando', true)->assertSee('Efectivo recibido')
            ->call('cobrar', $this->pago(['efectivo' => '50']))->assertSet('comandaId', $comanda->id)->assertSet('cobrando', true)
            // Lo que se cambie desde el navegador no cuela.
            ->call('cobrar', $this->pago(['comprobante' => 'E99']))->call('cobrar', $this->pago(['efectivo' => ['x'], 'forma_pago' => ['y']]))
            ->call('cobrar', $this->pago(['cliente_id' => 999999]));
        $this->assertSame(0, Venta::count());

        // La pantalla se queda abierta para corregir el monto.
        $pantalla->call('cobrar', $this->pago(['efectivo' => '200']))->assertSet('comandaId', null)->assertDispatched('abrir-ticket');
        $this->assertSame(EstadoVenta::EMITIDA, Venta::sole()->estado);
        $this->assertSame(EstadoComanda::COBRADA, $comanda->fresh()->estado);
    }

    public function test_buscar_cliente_y_abrir_el_cobro_respetan_permiso_y_empresa(): void
    {
        $mia = Cliente::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Zapata Propia', 'activo' => true]);
        Cliente::create(['empresa_id' => Empresa::factory()->create()->id, 'nombre' => 'Zapata Ajena', 'activo' => true]);
        $this->abrirConPlatos();

        // Sin caja abierta no hay cobro.
        $pantalla = Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('abrirCobro')->assertSet('cobrando', false);
        $this->abrirCaja();
        $pantalla->call('abrirCobro')->assertSet('cobrando', true);
        $this->assertSame([$mia->id], array_column($pantalla->instance()->buscarClientes('Zapata'), 'id'));

        $this->actingAs($this->mesero);
        $mesero = Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('abrirCobro')->assertSet('cobrando', false);
        $this->assertSame([], $mesero->instance()->buscarClientes('Zapata'));
        $mesero->call('cobrar', $this->pago());
        $this->assertSame(0, Venta::count());
    }

    public function test_formularios_de_la_pantalla(): void
    {
        $dos = $this->crearMesa($this->mesa->area, '2');
        $pantalla = Livewire::test(Mesas::class)
            ->callAction('nuevaOrden', ['tipo' => 'delivery', 'cliente_nombre' => 'Rosa', 'direccion' => 'Calle 1'])
            ->assertHasNoActionErrors()->assertSee('Rosa');

        $this->assertSame(TipoComanda::DELIVERY, Comanda::sole()->tipo);

        $comanda = $this->abrirConPlatos();
        $this->servicio->enviar($this->empresa, $comanda->id, $this->mesero);
        $pantalla->call('verZona', (string) $this->mesa->area_restaurante_id)->call('tocarMesa', $this->mesa->id)
            ->callAction('mover', ['mesa_id' => $dos->id])->assertHasNoActionErrors()
            ->callAction(TestAction::make('anularLinea')->arguments(['linea' => $comanda->detalles->first()->id]), ['motivo' => 'frío'])
            ->assertHasNoActionErrors();
        $this->assertTrue($comanda->detalles()->first()->anulado());
        $this->assertSame($dos->id, $comanda->fresh()->mesa_id);

        $pantalla->callAction('cancelar', ['motivo' => 'se fueron'])->assertHasNoActionErrors()->assertSet('comandaId', null);
        $this->assertSame(EstadoComanda::CANCELADA, $comanda->fresh()->estado);
    }

    public function test_una_sola_impresora_sirve_para_cocina_y_caja(): void
    {
        $caja = Impresora::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Caja', 'tipo_conexion' => TipoConexionImpresora::AGENTE, 'ancho_papel' => AnchoPapel::MM80,
            'modulo' => ModuloImpresion::FACTURACION, 'predeterminada' => true, 'activa' => true]);
        $impresion = app(ImpresionComandaService::class);
        $this->assertTrue($impresion->impresora($this->empresa, $this->admin, DocumentoComanda::COCINA)->is($caja));

        $comanda = $this->abrirConPlatos();
        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('enviar')
            ->assertDispatched('imprimir-agente', fn (string $e, array $d) => str_contains(base64_decode($d['datos']), 'Hamburguesa'));

        $cocina = Impresora::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Cocina', 'tipo_conexion' => TipoConexionImpresora::AGENTE, 'ancho_papel' => AnchoPapel::MM80,
            'modulo' => ModuloImpresion::COCINA, 'predeterminada' => true, 'activa' => true]);
        $this->assertTrue($impresion->impresora($this->empresa, $this->admin, DocumentoComanda::COCINA)->is($cocina));
        $this->assertTrue($impresion->impresora($this->empresa, $this->admin, DocumentoComanda::CUENTA)->is($caja));
    }

    public function test_configurar_area(): void
    {
        Livewire::test(CreateAreaRestaurante::class)
            ->fillForm(['nombre' => 'Terraza', 'orden' => 1, 'activa' => true])
            ->call('create')->assertHasNoFormErrors();

        $terraza = AreaRestaurante::where('nombre', 'Terraza')->sole();
        Livewire::test(EditAreaRestaurante::class, ['record' => $terraza->id])->fillForm(['nombre' => 'Patio'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('Patio', $terraza->fresh()->nombre);

        Livewire::test(Mesas::class)->callAction('nuevaArea', ['nombre' => 'Segundo piso'])->assertHasNoActionErrors()
            ->assertSet('editando', true)->assertSee('Plano de Segundo piso');
    }

    private function pieza(Mesa $m, array $cambios = []): array
    {
        return [...$m->only(['id', 'nombre', 'capacidad', 'forma', 'ancho', 'alto', 'giro']), 'x' => $m->x ?? 0, 'y' => $m->y ?? 0, ...$cambios];
    }

    public function test_dibujar_el_plano(): void
    {
        $dos = $this->crearMesa($this->mesa->area, '2');
        $tres = $this->crearMesa($this->mesa->area, '3');
        $comanda = $this->abrirConPlatos();
        $this->servicio->mover($this->empresa, $comanda->id, $this->mesero, $dos->id);
        $this->servicio->cancelar($this->empresa, $comanda->id, $this->admin, 'prueba');

        // 1 y 2 intercambian nombre, entra una nueva y sale la 3, que no tiene historial.
        Livewire::test(Mesas::class)->call('editarPlano')->assertSet('editando', true)
            ->call('guardarPlano', [
                $this->pieza($this->mesa, ['nombre' => '2', 'x' => 300, 'y' => 5000, 'giro' => 50]),
                $this->pieza($dos, ['nombre' => '1']),
                ['id' => null, 'nombre' => 'VIP', 'capacidad' => 8, 'forma' => 'redonda', 'x' => 10, 'y' => 20, 'ancho' => 150, 'alto' => 150, 'empresa_id' => 999],
            ], [['tipo' => 'barra', 'texto' => 'Barra', 'x' => 0, 'y' => 0, 'ancho' => 200, 'alto' => 60]])
            ->assertSet('editando', false)->assertSee('Barra')->assertSee('VIP');

        $uno = $this->mesa->fresh();
        $this->assertSame(['2', 300, Mesa::PLANO_ALTO - 100, 45], [$uno->nombre, $uno->x, $uno->y, $uno->giro]);
        $this->assertSame('1', $dos->fresh()->nombre);
        $this->assertNull($tres->fresh());
        $this->assertSame($this->empresa->id, Mesa::where('nombre', 'VIP')->sole()->empresa_id);

        // Con historial se desactiva, y su nombre queda libre para otra mesa.
        $plano = app(PlanoService::class);
        $plano->guardar($this->empresa, $this->mesa->area_restaurante_id, $this->admin, [$this->pieza($uno), ['nombre' => '1']], []);
        $this->assertFalse($dos->fresh()->activa);
        $this->assertSame(2, Mesa::where('nombre', '1')->count());
    }

    public function test_el_plano_rechaza_lo_que_no_debe(): void
    {
        $plano = app(PlanoService::class);
        $areaId = $this->mesa->area_restaurante_id;
        $ajena = Empresa::factory()->create();
        $mesaAjena = $this->crearMesa(AreaRestaurante::create(['empresa_id' => $ajena->id, 'nombre' => 'Salón']), '7');
        $this->abrirConPlatos();

        foreach ([
            'permiso' => fn () => $plano->guardar($this->empresa, $areaId, $this->mesero, [$this->pieza($this->mesa)], []),
            'cuenta abierta' => fn () => $plano->guardar($this->empresa, $areaId, $this->admin, [], []),
            'mismo nombre' => fn () => $plano->guardar($this->empresa, $areaId, $this->admin, [$this->pieza($this->mesa), ['nombre' => '1']], []),
            'otra pantalla' => fn () => $plano->guardar($this->empresa, $areaId, $this->admin, [$this->pieza($this->mesa), $this->pieza($mesaAjena)], []),
            'no existe' => fn () => $plano->guardar($this->empresa, $mesaAjena->area_restaurante_id, $this->admin, [], []),
            'necesita un nombre' => fn () => $plano->guardar($this->empresa, $areaId, $this->admin, [$this->pieza($this->mesa), ['nombre' => ['x']]], []),
            'pieza que no' => fn () => $plano->guardar($this->empresa, $areaId, $this->admin, [$this->pieza($this->mesa)], [['tipo' => 'x"onload=']]),
        ] as $texto => $intento) {
            try {
                $intento();
                $this->fail("Aceptó: {$texto}");
            } catch (RuntimeException $e) {
                $this->assertStringContainsString($texto, $e->getMessage());
            }
        }

        $this->assertSame('7', $mesaAjena->fresh()->nombre);
    }

    public function test_la_cuenta_solo_sale_al_tocar_y_el_menu_lleva_foto(): void
    {
        $this->plato->update(['imagen' => 'productos/burger.webp']);
        $comanda = $this->abrirConPlatos();

        Livewire::test(Mesas::class)->assertDontSeeHtml('aria-label="Cuenta"')
            ->call('tocarMesa', $this->mesa->id)->assertSeeHtml('ms-cajon')->assertSee('Agregar artículos')
            ->call('verMenu')->assertSeeHtml('productos/burger.webp')
            ->call('cerrarCuenta')->assertSet('comandaId', null)->assertDontSee($comanda->etiquetaNumero());
    }

    public function test_modulo_apagado_no_se_ve(): void
    {
        $this->assertTrue(Mesas::canAccess());
        app(ModulosEmpresaService::class)->actualizarModulos($this->empresa, [Modulo::RESTAURANTE->value => false]);
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);
        $this->assertFalse(Mesas::canAccess());
        $this->assertNotContains(Modulo::RESTAURANTE, PerfilEmpresa::RETAIL->modulosPorDefecto());
    }

    public function test_crear_empresa_restaurante_marca_sus_modulos(): void
    {
        $this->actingAs(User::factory()->create(['empresa_id' => null, 'es_super_admin' => true]));

        Livewire::test(CreateEmpresa::class)
            ->fillForm(['perfil' => PerfilEmpresa::RESTAURANTE->value])
            ->assertFormSet(['modulos.restaurante' => true, 'modulos.cotizaciones' => false]);
    }

    public function test_seeder_demo_se_puede_correr_dos_veces(): void
    {
        $this->seed(RestauranteDemoSeeder::class);
        $antes = [Comanda::count(), Venta::count(), Mesa::count(), Producto::count()];
        $this->seed(RestauranteDemoSeeder::class);
        $this->assertSame($antes, [Comanda::count(), Venta::count(), Mesa::count(), Producto::count()]);
        $this->assertSame(1, Comanda::where('estado', EstadoComanda::POR_COBRAR)->count());
    }

    public function test_con_la_app_de_la_tablet_nada_abre_el_dialogo(): void
    {
        Impresora::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Caja', 'tipo_conexion' => TipoConexionImpresora::TABLET, 'ip' => '192.168.1.50', 'puerto' => 9100,
            'modulo' => ModuloImpresion::FACTURACION, 'predeterminada' => true]);
        $this->abrirCaja();
        $this->abrirConPlatos();

        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)
            ->call('enviar')->assertDispatched('imprimir-tablet')->assertNotDispatched('abrir-ticket')
            ->call('imprimirCuenta')->assertNotDispatched('abrir-ticket')
            ->call('cobrar', $this->pago())->assertNotDispatched('abrir-ticket');

        $papeles = TrabajoImpresion::orderBy('id')->get()->map(fn ($t) => base64_decode($t->datos));
        $this->assertCount(3, $papeles);
        $this->assertStringContainsString('COMANDA', $papeles[0]);
        $this->assertStringContainsString('TOTAL', $papeles[1]);
        $this->assertStringContainsString('ITBIS', $papeles[2]);
    }

    public function test_la_gaveta_abre_solo_cuando_se_mueve_efectivo(): void
    {
        $impresora = Impresora::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Caja', 'tipo_conexion' => TipoConexionImpresora::TABLET, 'ip' => '192.168.1.50', 'puerto' => 9100,
            'modulo' => ModuloImpresion::FACTURACION, 'predeterminada' => true, 'abre_gaveta' => true]);
        $pulsos = fn (): int => TrabajoImpresion::where('datos', base64_encode(GavetaService::PULSO))->count();
        $this->abrirCaja();
        $this->abrirConPlatos();

        $pantalla = Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('enviar')->call('imprimirCuenta');
        $this->assertSame(0, $pulsos(), 'La comanda y la cuenta no la abren.');

        $pantalla->call('cobrar', $this->pago());
        $this->assertSame(1, $pulsos());
        $gaveta = TrabajoImpresion::where('titulo', 'Abrir gaveta')->sole();
        $this->assertLessThan(TrabajoImpresion::where('titulo', 'like', 'Factura%')->sole()->id, $gaveta->id, 'Primero abre y después imprime.');
        $this->assertTrue($gaveta->vence_en->lte(now()->addSeconds(20)));

        // Con tarjeta no.
        $this->abrirConPlatos();
        $pantalla->call('tocarMesa', $this->mesa->id)->call('cobrar', [...$this->pago(), 'forma_pago' => 'tarjeta', 'efectivo' => null]);
        $this->assertSame(2, Venta::count());
        $this->assertSame(1, $pulsos());

        // A mano abre, y queda anotado.
        $pantalla->call('verCaja')->assertSee('Abrir gaveta')->call('abrirGaveta');
        $this->assertSame([2, 1], [$pulsos(), ArqueoCaja::sole()->gaveta_sin_venta]);

        // Sin gaveta conectada no hay botón ni pulso.
        $impresora->update(['abre_gaveta' => false]);
        Livewire::test(Mesas::class)->call('verCaja')->assertDontSee('Abrir gaveta')->call('abrirGaveta');
        $this->assertSame([2, 1], [$pulsos(), ArqueoCaja::sole()->gaveta_sin_venta]);
    }
}
