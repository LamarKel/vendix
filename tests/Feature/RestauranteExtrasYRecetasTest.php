<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\AnchoPapel;
use App\Enums\FormaPago;
use App\Enums\FormaReembolso;
use App\Enums\Modulo;
use App\Enums\OrigenMovimiento;
use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Enums\UnidadIngrediente;
use App\Exceptions\VentaInvalidaException;
use App\Filament\Pages\Mesas;
use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Resources\EmpresaResource\Pages\EditEmpresa;
use App\Filament\Resources\GrupoExtraResource;
use App\Filament\Resources\GrupoExtraResource\Pages\CreateGrupoExtra;
use App\Filament\Resources\GrupoExtraResource\Pages\ListGruposExtras;
use App\Filament\Resources\IngredienteResource;
use App\Filament\Resources\IngredienteResource\Pages\CreateIngrediente;
use App\Filament\Resources\IngredienteResource\Pages\ListIngredientes;
use App\Filament\Resources\ProductoResource\Pages\EditProducto;
use App\Filament\Resources\ProductoResource\Pages\ListProductos;
use App\Models\AreaRestaurante;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\GrupoExtra;
use App\Models\Mesa;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use App\Models\ProductoComponente;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\ComandaService;
use App\Services\Impresion\ImpresionComandaService;
use App\Services\ModulosEmpresaService;
use App\Services\RolesEmpresaService;
use App\Services\VentaService;
use App\Support\ComprobanteVenta;
use App\Support\DocumentoComanda;
use Database\Seeders\RestauranteDemoSeeder;
use Database\Seeders\RolePermissionSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Livewire\Livewire;
use RuntimeException;
use Tests\TestCase;

class RestauranteExtrasYRecetasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    private Mesa $mesa;

    private Producto $hamburguesa;

    private Producto $papas;

    private Producto $refresco;

    private Producto $pan;

    private Producto $carne;

    private GrupoExtra $extras;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);

        $this->empresa = $this->empresaDefault;
        $this->empresa->update(['perfil' => PerfilEmpresa::RESTAURANTE]);
        $this->empresa->config()->update(['permite_ventas_sin_comprobante' => true, 'aplica_itbis' => false, 'permite_stock_negativo' => false]);
        app(RolesEmpresaService::class)->sembrarRolesBase($this->empresa);
        setPermissionsTeamId($this->empresa->id);
        $this->admin = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $this->admin->assignRole('Administrador');
        $this->actingAs($this->admin);
        $this->ingredientes(true);

        $area = AreaRestaurante::create(['nombre' => 'Salón']);
        $this->mesa = Mesa::create(['empresa_id' => $this->empresa->id, 'area_restaurante_id' => $area->id, 'nombre' => '1']);

        $this->hamburguesa = $this->producto('HAM', 'Hamburguesa', 275, ['costo' => 100]);
        $this->papas = $this->producto('PAP', 'Papas', 125, ['costo' => 40]);
        $this->refresco = $this->producto('REF', 'Refresco', 60, ['costo' => 25, 'controla_stock' => true, 'stock' => 5]);
        $this->pan = $this->producto('ING-1', 'Pan', 0, ['es_insumo' => true, 'costo' => 12, 'controla_stock' => true, 'stock' => 20]);
        $this->carne = $this->producto('ING-2', 'Carne', 0, ['es_insumo' => true, 'costo' => 160, 'controla_stock' => true, 'stock' => 10, 'unidad_base' => 'libra', 'tipo_venta' => TipoVenta::PESADO]);
        $this->parte($this->hamburguesa, 'receta', $this->pan, 1);
        $this->parte($this->hamburguesa, 'receta', $this->carne, 6, 'onza');

        $this->extras = GrupoExtra::create(['nombre' => 'Extras', 'maximo' => 2]);
        $this->extras->opciones()->createMany([
            ['nombre' => 'Carne extra', 'precio' => 110, 'producto_id' => $this->carne->id, 'cantidad' => 8, 'unidad' => 'onza', 'orden' => 1],
            ['nombre' => 'Queso', 'precio' => 35, 'orden' => 2],
            ['nombre' => 'Sin cebolla', 'precio' => 0, 'orden' => 3],
        ]);
        $this->extras->productos()->attach($this->hamburguesa);
        app(ArqueoCajaService::class)->abrir('500', $this->admin->id, $this->empresa);
        Filament::setTenant($this->empresa, isQuiet: true);
    }

    private function ingredientes(bool $si): void
    {
        $modulos = collect(Modulo::cases())->mapWithKeys(fn (Modulo $m) => [$m->value => true])->all();
        app(ModulosEmpresaService::class)->actualizarModulos($this->empresa, [...$modulos, Modulo::RESTAURANTE_INGREDIENTES->value => $si]);
        $this->empresa = $this->empresa->fresh();
        Filament::setTenant($this->empresa, isQuiet: true);
    }

    private function producto(string $codigo, string $nombre, float $precio, array $extra = []): Producto
    {
        return Producto::create([
            'empresa_id' => $this->empresa->id, 'codigo' => $codigo, 'nombre' => $nombre, 'tipo' => TipoProducto::PRODUCTO, 'tipo_venta' => TipoVenta::CONTABLE,
            'unidad_base' => 'unidad', 'costo' => 0, 'precio' => $precio, 'tasa_itbis' => TasaItbis::EXENTO, 'controla_stock' => false, 'activo' => true, ...$extra,
        ]);
    }

    private function parte(Producto $de, string $tipo, Producto $componente, float $cantidad, string $unidad = 'unidad', array $mas = []): ProductoComponente
    {
        return ProductoComponente::create(['empresa_id' => $this->empresa->id, 'producto_id' => $de->id, 'tipo' => $tipo, 'componente_id' => $componente->id, 'cantidad' => $cantidad, 'unidad' => $unidad, ...$mas]);
    }

    private function combo(): Producto
    {
        $combo = $this->producto('COM', 'Combo', 400);
        $this->parte($combo, 'combo', $this->hamburguesa, 1);
        $this->parte($combo, 'combo', $this->papas, 1);
        $this->parte($combo, 'combo', $this->refresco, 2);

        return $combo;
    }

    private function servicio(): ComandaService
    {
        return app(ComandaService::class);
    }

    private function abrir(): Comanda
    {
        return $this->servicio()->abrirMesa($this->empresa, $this->mesa->id, $this->admin);
    }

    private function pedir(Comanda $c, Producto $p, array $opciones = [], ?int $presentacion = null, string $nota = '')
    {
        return $this->servicio()->agregar($this->empresa, $c->id, $this->admin, $p->id, $presentacion, $opciones, $nota);
    }

    private function cobrar(Comanda $c): Venta
    {
        return $this->servicio()->cobrar($this->empresa, $c->id, $this->admin, ['forma_pago' => FormaPago::TARJETA->value, 'comprobante' => ComprobanteVenta::SIN_COMPROBANTE])['venta'];
    }

    private function opcion(string $nombre): int
    {
        return $this->extras->opciones()->where('nombre', $nombre)->value('id');
    }

    private function stock(Producto $p): string
    {
        return (string) $p->fresh()->stock;
    }

    // ------------------------------------------------------------------ Extras

    public function test_los_extras_suman_al_precio_y_salen_en_cocina_cuenta_y_factura(): void
    {
        $c = $this->abrir();
        $this->pedir($c, $this->hamburguesa, [$this->opcion('Carne extra'), $this->opcion('Sin cebolla')]);
        $this->pedir($c, $this->hamburguesa, [$this->opcion('Carne extra'), $this->opcion('Sin cebolla')]);
        $this->pedir($c, $this->hamburguesa);

        $lineas = $c->detalles()->orderBy('id')->get();
        $this->assertSame(['2', '1'], $lineas->map->cantidadTexto()->all(), 'Con los mismos extras se suma; sin extras es otra línea.');
        $this->assertSame('385.00', $lineas[0]->precio_unitario);
        $this->assertSame('1045.00', $c->fresh()->total);

        $this->servicio()->enviar($this->empresa, $c->id, $this->admin);
        $cocina = DocumentoComanda::cocinaPorArea($c->fresh(), 1)[0];
        $this->assertSame(['+ Carne extra', '+ Sin cebolla'], $cocina->lineas[0]['detalle']);
        $this->assertStringContainsString('+ Carne extra', app(ImpresionComandaService::class)->bytes($cocina, AnchoPapel::MM80));
        $this->assertSame(['+ Carne extra (110.00)', '+ Sin cebolla'], DocumentoComanda::cuenta($c->fresh())->lineas[0]['detalle']);
        $this->get(route('comandas.imprimir', [$c, 'cocina', 'envio' => 1]))->assertOk()->assertSee('+ Carne extra');

        $venta = $this->cobrar($c);
        $this->assertSame('1045.00', (string) $venta->total);
        $this->assertSame(['Hamburguesa (Carne extra, Sin cebolla)', 'Hamburguesa'], $venta->detalles->pluck('descripcion')->all());
    }

    public function test_las_reglas_del_grupo_y_los_ids_ajenos_se_validan_en_el_servidor(): void
    {
        $c = $this->abrir();
        $otro = GrupoExtra::create(['nombre' => 'De otro plato']);
        $ajena = $otro->opciones()->create(['nombre' => 'Gratis', 'precio' => 0])->id;
        $todas = $this->extras->opciones()->pluck('id')->all();

        foreach ([$todas, [$ajena], [999999], ['x'], [[1]]] as $malas) {
            try {
                $this->pedir($c, $this->hamburguesa, $malas);
                $this->fail('Aceptó extras inválidos.');
            } catch (RuntimeException) {
                $this->assertSame(0, $c->detalles()->count());
            }
        }

        $this->extras->update(['minimo' => 1]);
        $this->expectExceptionMessage('falta elegir Extras');
        $this->pedir($c, $this->hamburguesa);
    }

    public function test_cambiar_el_precio_del_extra_no_cambia_una_cuenta_abierta(): void
    {
        $c = $this->abrir();
        $this->pedir($c, $this->hamburguesa, [$this->opcion('Queso')]);
        $this->extras->opciones()->where('nombre', 'Queso')->update(['precio' => 500]);

        $this->assertSame('310.00', (string) $this->cobrar($c)->total);
    }

    public function test_la_pantalla_pregunta_los_extras_solo_si_el_plato_tiene(): void
    {
        $c = $this->abrir();
        $pagina = Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('verMenu')
            ->call('tocarPlato', $this->papas->id)
            ->assertSet('eligiendo.producto', null);
        $this->assertSame(1, $c->detalles()->count());

        $pagina->call('tocarPlato', $this->hamburguesa->id)->assertSee('Carne extra')->assertSee('Opcional, hasta 2');
        $this->assertSame(1, $c->detalles()->count(), 'Todavía no se agrega.');

        $pagina->call('agregar', $this->hamburguesa->id, null, [$this->opcion('Queso')], 'poca sal')->assertSet('eligiendo', null)->assertSee('Con Queso');
        $this->assertSame('poca sal', $c->detalles()->reorder('id', 'desc')->first()->nota);
    }

    // ------------------------------------------------------------------ Combos

    public function test_el_combo_rebaja_lo_que_trae_y_sale_detallado_en_cocina(): void
    {
        $c = $this->abrir();
        $this->pedir($c, $this->combo());
        $venta = $this->cobrar($c);

        $this->assertSame(['1 x Hamburguesa', '1 x Papas', '2 x Refresco'], DocumentoComanda::cocinaPorArea($c->fresh(), 1)[0]->lineas[0]['detalle']);
        $this->assertSame('400.00', (string) $venta->total);
        $this->assertSame('3.000', $this->stock($this->refresco));
        $this->assertSame('19.000', $this->stock($this->pan));
        $this->assertSame('9.625', $this->stock($this->carne));
        // Pan 12 + carne 60 + papas 40 + 2 refrescos 50.
        $this->assertSame('162.00', (string) $venta->detalles->first()->costo_unitario);
    }

    public function test_no_se_pide_un_combo_si_falta_un_articulo_contando_otras_cuentas(): void
    {
        $combo = $this->combo();
        $c = $this->abrir();
        $this->pedir($c, $combo);
        $this->pedir($c, $combo);

        // Quedan 5 refrescos, 4 están en los dos combos: alcanza para uno suelto, no para otro combo.
        try {
            $this->pedir($c, $combo);
            $this->fail('Vendió un refresco que no hay.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Refresco', $e->getMessage());
        }

        $this->pedir($c, $this->refresco);
        $this->expectExceptionMessage('Refresco');
        $this->servicio()->cambiarCantidad($this->empresa, $c->id, $this->admin, $c->detalles()->first()->id, 1);
    }

    public function test_un_extra_que_es_mercancia_tambien_se_cuenta(): void
    {
        $opcion = $this->extras->opciones()->create(['nombre' => 'Refresco aparte', 'precio' => 40, 'producto_id' => $this->refresco->id, 'cantidad' => 3])->id;
        $c = $this->abrir();
        $this->pedir($c, $this->hamburguesa, [$opcion]);

        $this->expectExceptionMessage('Refresco');
        $this->pedir($c, $this->hamburguesa, [$opcion]);
    }

    public function test_combos_y_recetas_rechazan_ciclos_ingredientes_y_otra_empresa(): void
    {
        $combo = $this->combo();
        $otroCombo = $this->producto('C2', 'Otro combo', 10);
        $ajeno = Producto::withoutGlobalScopes()->create(['empresa_id' => Empresa::factory()->create()->id, 'codigo' => 'AJ', 'nombre' => 'Ajeno',
            'tipo' => TipoProducto::PRODUCTO, 'costo' => 1, 'precio' => 1, 'tasa_itbis' => TasaItbis::EXENTO, 'controla_stock' => true, 'stock' => 5, 'activo' => true]);

        foreach ([
            fn () => $this->parte($combo, 'combo', $combo, 1),
            fn () => $this->parte($otroCombo, 'combo', $combo, 1),
            fn () => $this->parte($this->hamburguesa, 'combo', $this->papas, 1),
            fn () => $this->parte($otroCombo, 'combo', $this->pan, 1),
            fn () => $this->parte($otroCombo, 'combo', $ajeno, 1),
            fn () => $this->parte($this->papas, 'receta', $ajeno, 1),
            fn () => $this->parte($this->papas, 'receta', $this->hamburguesa, 1),
            fn () => $this->parte($this->papas, 'receta', $this->pan, 1, 'onza'),
            fn () => $this->parte($this->papas, 'receta', $this->pan, 0),
            fn () => $this->extras->opciones()->create(['nombre' => 'x', 'producto_id' => $ajeno->id, 'cantidad' => 1]),
        ] as $i => $malo) {
            try {
                $malo();
                $this->fail("Aceptó el caso {$i}.");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    // ------------------------------------------------------------------ Ingredientes

    public function test_vender_rebaja_ingredientes_y_anular_los_devuelve_aunque_cambie_la_receta(): void
    {
        $c = $this->abrir();
        $this->pedir($c, $this->hamburguesa, [$this->opcion('Carne extra')]);
        $this->pedir($c, $this->hamburguesa);
        $this->assertSame('10.000', $this->stock($this->carne), 'Pedir no rebaja; cobrar sí.');
        $venta = $this->cobrar($c);

        // 6 oz + 6 oz + 8 oz de extra = 1.25 lb.
        $this->assertSame('8.750', $this->stock($this->carne));
        $this->assertSame('18.000', $this->stock($this->pan));
        $this->assertSame(1, MovimientoInventario::where('producto_id', $this->carne->id)->where('origen', OrigenMovimiento::VENTA)->count(), 'Un solo movimiento por ingrediente.');
        $this->assertEqualsCanonicalizing(['152.00', '72.00'], $venta->detalles->map(fn ($d) => (string) $d->costo_unitario)->all());

        $this->hamburguesa->receta()->delete();
        app(VentaService::class)->anular($venta, 'Error', $this->admin->id);
        $this->assertSame('10.000', $this->stock($this->carne));
        $this->assertSame('20.000', $this->stock($this->pan));
    }

    public function test_devolver_una_linea_repone_lo_suyo_y_no_confunde_platos_iguales(): void
    {
        $c = $this->abrir();
        $this->pedir($c, $this->hamburguesa, [$this->opcion('Carne extra')]);
        $this->pedir($c, $this->hamburguesa);
        $this->pedir($c, $this->hamburguesa);
        $venta = $this->cobrar($c);
        [$conExtra, $sola] = $venta->detalles->sortByDesc('precio_unitario')->values()->all();
        $devolver = fn ($detalle, $cantidad) => app(VentaService::class)->registrarDevolucion($venta, $this->empresa,
            [['detalle_venta_id' => $detalle->id, 'cantidad' => $cantidad]], 'No le gustó', FormaReembolso::MISMO_MEDIO, null, $this->admin);

        $antes = $this->stock($this->carne);
        $devolver($sola, 1);
        $this->assertSame(bcadd($antes, '0.375', 3), $this->stock($this->carne));
        $devolver($conExtra, 1);
        $this->assertSame(bcadd($antes, '1.250', 3), $this->stock($this->carne));
        $devolver($sola, 1);
        $this->assertSame('10.000', $this->stock($this->carne));

        $this->expectException(VentaInvalidaException::class);
        $devolver($sola, 1);
    }

    public function test_sin_el_modulo_no_se_toca_ningun_ingrediente(): void
    {
        $this->ingredientes(false);
        $this->assertFalse(IngredienteResource::canAccess());
        $this->assertTrue(GrupoExtraResource::canAccess());

        $c = $this->abrir();
        $this->pedir($c, $this->hamburguesa, [$this->opcion('Carne extra')]);
        $venta = $this->cobrar($c);

        $this->assertSame('10.000', $this->stock($this->carne));
        $this->assertSame('100.00', (string) $venta->detalles->first()->costo_unitario);

        // Y una empresa que ya existía (sin fila del módulo) lo tiene apagado.
        $this->empresa->modulos()->where('modulo', Modulo::RESTAURANTE_INGREDIENTES)->delete();
        $this->assertFalse($this->empresa->fresh()->controlaIngredientes());
        $this->assertNotContains(Modulo::RESTAURANTE_INGREDIENTES, PerfilEmpresa::RESTAURANTE->modulosPorDefecto());
    }

    public function test_un_ingrediente_agotado_no_impide_cobrar(): void
    {
        $this->pan->update(['stock' => 0]);
        $c = $this->abrir();
        $this->pedir($c, $this->hamburguesa);
        $this->cobrar($c);

        $this->assertSame('-1.000', $this->stock($this->pan));
    }

    public function test_la_receta_puede_ser_por_tamano(): void
    {
        $chica = $this->papas->presentaciones()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Chica', 'factor' => 1, 'precio' => 100, 'es_base' => true, 'activa' => true]);
        $grande = $this->papas->presentaciones()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Grande', 'factor' => 1, 'precio' => 150, 'es_base' => false, 'activa' => true]);
        $this->parte($this->papas, 'receta', $this->pan, 1);
        $this->parte($this->papas, 'receta', $this->pan, 2, 'unidad', ['presentacion_id' => $grande->id]);
        $c = $this->abrir();
        $this->pedir($c, $this->papas, [], $chica->id);
        $this->pedir($c, $this->papas, [], $grande->id);
        $this->cobrar($c);

        $this->assertSame('16.000', $this->stock($this->pan));
    }

    public function test_anular_un_plato_ya_preparado_saca_los_ingredientes_como_merma(): void
    {
        $c = $this->abrir();
        $linea = $this->pedir($c, $this->hamburguesa);
        $otra = $this->pedir($c, $this->papas);
        $this->servicio()->enviar($this->empresa, $c->id, $this->admin);

        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)
            ->callAction('anularLinea', ['motivo' => 'se quemó', 'preparado' => true], ['linea' => $linea->id])->assertHasNoActionErrors();

        $this->assertSame('19.000', $this->stock($this->pan));
        $merma = MovimientoInventario::where('producto_id', $this->pan->id)->where('origen', OrigenMovimiento::MERMA)->sole();
        $this->assertTrue($merma->esMermaManual());
        $this->assertStringContainsString('se quemó', $merma->observacion);

        $this->pedir($c, $this->hamburguesa);
        $this->servicio()->enviar($this->empresa, $c->id, $this->admin);
        $this->servicio()->cancelar($this->empresa, $c->id, $this->admin, 'se fueron', true);
        $this->assertSame('18.000', $this->stock($this->pan), 'La línea ya anulada no se merma dos veces.');
    }

    public function test_un_ingrediente_no_se_vende_ni_sale_en_el_menu(): void
    {
        $this->assertFalse(Livewire::test(Mesas::class)->instance()->menu()->contains('nombre', 'Pan'));
        $caja = Livewire::test(PuntoDeVenta::class)->set('busquedaProducto', 'Pan');
        $this->assertCount(0, $caja->instance()->resultadosBusqueda());
        $caja->call('agregarProducto', $this->pan->id)->call('escanearOBuscar', 'ING-1')->assertSet('carrito', []);
        Livewire::test(ListProductos::class)->assertCanSeeTableRecords([$this->papas])->assertCanNotSeeTableRecords([$this->pan]);

        $this->expectExceptionMessage('es un ingrediente');
        app(VentaService::class)->registrar(['sin_comprobante' => true, 'forma_pago' => FormaPago::TARJETA, 'lineas' => [['producto_id' => $this->pan->id, 'cantidad' => 1, 'precio_unitario' => 5]]], $this->empresa);
    }

    public function test_un_combo_tambien_se_vende_desde_la_caja_normal(): void
    {
        app(VentaService::class)->registrar(['sin_comprobante' => true, 'forma_pago' => FormaPago::TARJETA, 'user_id' => $this->admin->id,
            'lineas' => [['producto_id' => $this->combo()->id, 'cantidad' => 2]]], $this->empresa);

        $this->assertSame('1.000', $this->stock($this->refresco));
        $this->assertSame('9.250', $this->stock($this->carne));
    }

    public function test_conversion_de_unidades(): void
    {
        $this->assertSame('0.375000', UnidadIngrediente::ONZA->convertir('6', UnidadIngrediente::LIBRA));
        $this->assertSame('16.000000', UnidadIngrediente::LIBRA->convertir('16', UnidadIngrediente::LIBRA));
        $this->assertSame('128.000000', UnidadIngrediente::GALON->convertir('1', UnidadIngrediente::ONZA_LIQUIDA));
        $this->assertSame(['unidad'], array_keys(UnidadIngrediente::deReceta('unidad')));
        $this->expectException(InvalidArgumentException::class);
        UnidadIngrediente::LITRO->convertir('1', UnidadIngrediente::LIBRA);
    }

    // ------------------------------------------------------------------ Pantallas

    public function test_se_crean_ingredientes_extras_combo_y_receta_desde_las_pantallas(): void
    {
        Livewire::test(CreateIngrediente::class)
            ->fillForm(['nombre' => 'Papa cruda', 'unidad_base' => 'libra', 'costo' => 48, 'stock' => 30, 'stock_minimo' => 5])
            ->call('create')->assertHasNoFormErrors();
        $papa = Producto::where('nombre', 'Papa cruda')->sole();
        $this->assertTrue($papa->es_insumo && $papa->controla_stock);
        $this->assertSame(TipoVenta::PESADO, $papa->tipo_venta);
        $this->assertSame($this->empresa->id, $papa->empresa_id);
        $this->assertSame('30.000', (string) $papa->stock);

        Livewire::test(CreateGrupoExtra::class)
            ->fillForm(['nombre' => 'Término', 'minimo' => 1, 'maximo' => 1, 'productos' => [$this->hamburguesa->id]])
            ->set('data.opciones', ['a' => ['nombre' => 'Término medio', 'precio' => 0, 'activa' => true], 'b' => ['nombre' => 'Con papa', 'precio' => 20, 'producto_id' => $papa->id, 'cantidad' => 4, 'unidad' => 'onza', 'activa' => true]])
            ->call('create')->assertHasNoFormErrors();
        $grupo = GrupoExtra::where('nombre', 'Término')->sole();
        $this->assertSame([$this->empresa->id, 2, 1], [$grupo->empresa_id, $grupo->opciones()->count(), $grupo->productos()->count()]);

        Livewire::test(EditProducto::class, ['record' => $this->papas->id])
            ->set('data.presentaciones', ['p' => ['nombre' => 'Unidad', 'factor' => 1, 'precio' => 125, 'es_base' => true, 'activa' => true]])
            ->set('data.receta', ['r' => ['componente_id' => $papa->id, 'cantidad' => 8, 'unidad' => 'onza']])
            ->assertSee('RD$ 24.00 (19 % del precio de venta)')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame(['receta', '8.000'], [$this->papas->receta()->sole()->tipo, (string) $this->papas->receta()->sole()->cantidad]);

        $this->refresco->presentaciones()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Unidad', 'factor' => 1, 'precio' => 60, 'es_base' => true, 'activa' => true]);
        $combo = $this->producto('COM', 'Combo', 400);
        Livewire::test(EditProducto::class, ['record' => $combo->id])
            ->set('data.presentaciones', ['p' => ['nombre' => 'Unidad', 'factor' => 1, 'precio' => 400, 'es_base' => true, 'activa' => true]])
            ->set('data.combo', ['r' => ['componente_id' => $this->refresco->id, 'cantidad' => 2]])
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('2 x Refresco', $combo->combo()->sole()->texto());

        $this->abrir();
        Livewire::test(ListIngredientes::class)->assertCanSeeTableRecords([$papa, $this->pan])->assertCanNotSeeTableRecords([$this->papas])->assertSee('30 lb');
        Livewire::test(ListGruposExtras::class)->assertSee('Elige 1');
    }

    public function test_solo_el_super_admin_enciende_el_modulo_y_cada_empresa_ve_lo_suyo(): void
    {
        $this->ingredientes(false);
        $super = User::factory()->create(['es_super_admin' => true, 'empresa_id' => null]);
        $this->actingAs($super);
        Livewire::test(EditEmpresa::class, ['record' => $this->empresa->getRouteKey()])
            ->assertFormSet(['modulos.restaurante_ingredientes' => false])
            ->fillForm(['modulos.restaurante_ingredientes' => true])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($this->empresa->fresh()->controlaIngredientes());

        $this->actingAs($this->admin);
        $otra = Empresa::factory()->create();
        $ajeno = GrupoExtra::create(['empresa_id' => $otra->id, 'nombre' => 'Ajeno']);
        $this->get(GrupoExtraResource::getUrl('index', tenant: $this->empresa))->assertOk()->assertSee('Carne extra')->assertDontSee('Ajeno');
        $this->get(GrupoExtraResource::getUrl('edit', ['record' => $ajeno], tenant: $this->empresa))->assertNotFound();
    }

    public function test_la_demo_trae_extras_combo_y_recetas_y_corre_dos_veces(): void
    {
        $this->seed(RestauranteDemoSeeder::class);
        $this->seed(RestauranteDemoSeeder::class);
        $demo = Empresa::where('slug', 'demo-restaurante')->sole();

        $this->assertTrue($demo->controlaIngredientes());
        $this->assertSame(3, GrupoExtra::where('empresa_id', $demo->id)->count());
        $this->assertSame(8, Producto::withoutGlobalScopes()->where('empresa_id', $demo->id)->where('es_insumo', true)->count());
    }
}
