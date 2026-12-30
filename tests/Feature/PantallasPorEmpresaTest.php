<?php

namespace Tests\Feature;

use App\Enums\EstadoArqueoCaja;
use App\Enums\Modulo;
use App\Enums\PerfilEmpresa;
use App\Filament\Pages\Caja;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Mesas;
use App\Filament\Pages\PuntoDeVenta;
use App\Filament\Pages\PuntoDeVentaTouch;
use App\Filament\Pages\Reportes\ReporteControl;
use App\Filament\Pages\Reportes\ReporteVentas;
use App\Filament\Resources\ArqueoCajaResource;
use App\Filament\Resources\EmpresaResource\Pages\EditEmpresa;
use App\Filament\Resources\ProductoResource;
use App\Filament\Resources\VentaResource;
use App\Models\ArqueoCaja;
use App\Models\Caja as CajaRegistradora;
use App\Models\Empresa;
use App\Models\EmpresaModulo;
use App\Models\Role;
use App\Models\User;
use App\Services\ArqueoCajaService;
use App\Services\ModulosEmpresaService;
use App\Services\RolesEmpresaService;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

/** El super-admin decide qué pantallas ve cada empresa; la cajera y el mesero de un restaurante entran directo a Mesas. */
class PantallasPorEmpresaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->empresa = $this->empresaDefault;
    }

    private function restaurante(): void
    {
        $this->empresa->update(['perfil' => PerfilEmpresa::RESTAURANTE]);
        app(RolesEmpresaService::class)->sembrarRolesBase($this->empresa);
        $this->modulos(collect(Modulo::cases())->mapWithKeys(fn ($m) => [$m->value => in_array($m, PerfilEmpresa::RESTAURANTE->modulosPorDefecto(), true)])->all());
    }

    private function modulos(array $valores): void
    {
        app(ModulosEmpresaService::class)->actualizarModulos($this->empresa, $valores);
        $this->empresa = $this->empresa->fresh();
        Filament::setTenant($this->empresa, isQuiet: true);
    }

    private function usuario(string $rol): User
    {
        setPermissionsTeamId($this->empresa->id);
        $u = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $u->assignRole($rol);
        $this->actingAs($u);

        return $u;
    }

    public function test_empresa_anterior_conserva_lo_que_tenia(): void
    {
        $this->empresa->modulos()->delete();
        $this->assertTrue($this->empresa->fresh()->tieneModulo(Modulo::VENTAS_CAJA));
        $this->assertTrue($this->empresa->fresh()->tieneModulo(Modulo::ESCRITORIO));

        EmpresaModulo::create(['empresa_id' => $this->empresa->id, 'modulo' => Modulo::VENTAS_POS, 'habilitado' => false]);
        $this->assertFalse($this->empresa->fresh()->tieneModulo(Modulo::VENTAS_CAJA));
        $this->assertFalse($this->empresa->fresh()->tieneModulo(Modulo::VENTAS_POS_TACTIL));

        // En una tienda nadie pierde su escritorio.
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);
        $this->usuario('Vendedor');
        $this->get(Dashboard::getUrl())->assertOk();
    }

    public function test_cada_pantalla_se_apaga_por_separado(): void
    {
        $this->usuario('Administrador');
        $this->modulos(['ventas_caja' => false, 'ventas_pos_tactil' => false, 'reportes' => false]);

        $this->get(PuntoDeVenta::getUrl())->assertOk()->assertDontSee(Caja::getUrl().'"', false);
        $this->get(Caja::getUrl())->assertForbidden();
        $this->get(PuntoDeVentaTouch::getUrl())->assertForbidden();
        $this->get(ReporteVentas::getUrl())->assertForbidden();
        $this->get(ReporteControl::getUrl())->assertForbidden();

    }

    public function test_se_puede_dejar_solo_caja(): void
    {
        $this->usuario('Administrador');
        $this->modulos(['ventas_pos' => false, 'ventas_caja' => true, 'reportes' => true]);
        $this->get(Caja::getUrl())->assertOk()->assertDontSee(PuntoDeVenta::getUrl().'"', false);
        $this->get(PuntoDeVenta::getUrl())->assertForbidden();
        $this->get(ReporteVentas::getUrl())->assertOk();
    }

    #[TestWith(['Cajera'])]
    #[TestWith(['Mesero'])]
    public function test_cajera_y_mesero_solo_tienen_mesas(string $rol): void
    {
        $this->restaurante();
        $this->usuario($rol);
        $this->get(Dashboard::getUrl())->assertRedirect(Mesas::getUrl());
        $this->get(Mesas::getUrl())->assertOk()->assertSee('Cerrar sesión')->assertDontSee('Salir al panel');
        foreach ([Caja::getUrl(), PuntoDeVenta::getUrl(), PuntoDeVentaTouch::getUrl(), ReporteVentas::getUrl(), VentaResource::getUrl(), ArqueoCajaResource::getUrl(), ProductoResource::getUrl()] as $url) {
            $this->get($url)->assertForbidden();
        }
    }

    public function test_mesero_no_toca_la_caja_y_el_dueno_si_ve_su_escritorio(): void
    {
        $this->restaurante();
        $this->usuario('Mesero');
        $this->get(Mesas::getUrl())->assertDontSee('Abrir caja');
        Livewire::test(Mesas::class)->call('verCaja')->assertSet('viendoCaja', false)->call('abrirCaja', '100');
        $this->assertSame(0, ArqueoCaja::count(), 'El mesero no abre caja');

        // El dueño sí tiene su escritorio y el camino de vuelta; las otras cajas no le salen.
        $this->usuario('Administrador');
        $this->get(Dashboard::getUrl())->assertOk()->assertDontSee(Caja::getUrl().'"', false)->assertDontSee(PuntoDeVentaTouch::getUrl());
        $this->get(Mesas::getUrl())->assertSee('Salir al panel');
    }

    public function test_sin_escritorio_se_entra_a_la_primera_pantalla(): void
    {
        $this->restaurante();
        $this->empresa->modulos()->where('modulo', Modulo::ESCRITORIO)->update(['habilitado' => false]);
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);
        $this->usuario('Administrador');
        $this->get(Dashboard::getUrl())->assertRedirect(Mesas::getUrl());
        // La flecha no da vueltas en círculo.
        $this->get(Mesas::getUrl())->assertSee('Salir al panel')->assertDontSee('href="'.Dashboard::getUrl().'"', false);

    }

    public function test_sin_escritorio_ni_mesas_se_entra_a_lo_primero_del_menu(): void
    {
        $this->restaurante();
        $this->empresa->modulos()->where('modulo', Modulo::ESCRITORIO)->update(['habilitado' => false]);
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);
        $this->usuario('Almacenista');
        $destino = $this->get(Dashboard::getUrl())->assertRedirect()->headers->get('Location');
        $this->get($destino)->assertOk();
    }

    public function test_la_cajera_abre_y_cierra_su_caja_en_mesas(): void
    {
        $this->restaurante();
        $cajera = $this->usuario('Cajera');
        $pantalla = Livewire::test(Mesas::class)->call('verCaja')->assertSee('Fondo inicial')
            ->call('abrirCaja', '-5')->call('abrirCaja', ['x']);
        $this->assertSame(0, ArqueoCaja::count());

        $pantalla->call('abrirCaja', '500')->assertSet('viendoCaja', false)
            ->call('verCaja')->assertSee('Entrada o salida de efectivo')
            ->call('cerrarCaja', ['2000' => '-1'])->call('cerrarCaja', [], 'x');
        $arqueo = ArqueoCaja::sole();
        $this->assertSame(EstadoArqueoCaja::ABIERTO, $arqueo->estado);

        // Contó mal: ve apertura, vendido y esperado, y vuelve a contar. El primer conteo queda anotado.
        $pantalla->call('revisarCierre', ['200' => '1'])
            ->assertSee('Monto de apertura')->assertSee('Vendido en efectivo')->assertSee('Debe haber en la caja')->assertSee('Faltan RD$ 300.00');
        $this->assertSame(EstadoArqueoCaja::ABIERTO, $arqueo->fresh()->estado);
        $pantalla->call('revisarCierre', ['500' => '1'])->assertSee('Cuadra exacto');

        $pantalla->call('cerrarCaja', ['200' => '2', '50' => '1', '999' => '4'])->assertSet('viendoCaja', false);
        $arqueo->refresh();
        $this->assertSame(EstadoArqueoCaja::CERRADO, $arqueo->estado);
        $this->assertSame('450.00', (string) $arqueo->efectivo_contado);
        $this->assertSame('-50.00', (string) $arqueo->diferencia);
        $this->assertSame('-300.00', (string) $arqueo->primera_diferencia);

        // Imprime su cierre, no el de otra persona.
        $this->get(route('arqueos-caja.pdf', $arqueo))->assertOk();
        $otra = $this->usuario('Cajera');
        $this->get(route('arqueos-caja.pdf', $arqueo))->assertForbidden();
        app(ArqueoCajaService::class)->abrir('10', $cajera->id, $this->empresa);
        Livewire::test(Mesas::class)->call('cerrarCaja', [], '10');
        $this->assertNotNull(app(ArqueoCajaService::class)->arqueoAbiertoDe($cajera->id, $this->empresa));
        $this->assertNotNull($otra);
    }

    public function test_boton_de_dejar_solo_lo_del_negocio(): void
    {
        $this->empresa->update(['perfil' => PerfilEmpresa::RESTAURANTE]);
        $this->actingAs(User::factory()->create(['es_super_admin' => true, 'empresa_id' => null]));

        Livewire::test(EditEmpresa::class, ['record' => $this->empresa->getRouteKey()])
            ->assertFormSet(['modulos.ventas_caja' => true])
            ->callAction(TestAction::make('soloLoDelNegocio')->schemaComponent('modulos-empresa', 'form'))
            ->call('save')->assertHasNoFormErrors();

        $e = $this->empresa->fresh();
        foreach ([Modulo::VENTAS_CAJA, Modulo::VENTAS_POS, Modulo::VENTAS_POS_TACTIL] as $m) {
            $this->assertFalse($e->tieneModulo($m));
        }
        $this->assertTrue($e->tieneModulo(Modulo::RESTAURANTE));
        $this->assertTrue($e->tieneModulo(Modulo::REPORTES));
    }

    public function test_actualizar_crea_el_rol_cajera_sin_pisar_el_ajustado(): void
    {
        $this->empresa->update(['perfil' => PerfilEmpresa::RESTAURANTE]);
        $this->artisan('erp:sincronizar-permisos')->assertSuccessful();
        setPermissionsTeamId($this->empresa->id);
        $rol = Role::where('empresa_id', $this->empresa->id)->where('name', 'Cajera')->sole();
        $this->assertEqualsCanonicalizing(RolesEmpresaService::PERMISOS_CAJERA, $rol->permissions->pluck('name')->all());

        $rol->revokePermissionTo('caja.movimientos');
        $this->artisan('erp:sincronizar-permisos')->assertSuccessful();
        $this->assertFalse($rol->fresh()->hasPermissionTo('caja.movimientos'));
    }

    public function test_la_caja_de_mesas_se_abre_en_una_caja_registradora(): void
    {
        $this->restaurante();
        $this->usuario('Cajera');

        // Sin ninguna creada, estrena la primera.
        Livewire::test(Mesas::class)->call('abrirCaja', '500');
        $uno = CajaRegistradora::sole();
        $this->assertSame(['Caja 1', $this->empresa->id], [$uno->nombre, $uno->empresa_id]);
        $this->assertSame($uno->id, ArqueoCaja::sole()->caja_id);

        // La única está ocupada: otra persona no puede abrir la misma gaveta.
        $this->usuario('Cajera');
        $pantalla = Livewire::test(Mesas::class)->call('verCaja')->assertSee('Tiene que cerrarla primero')->call('abrirCaja', '100');
        $this->assertSame(1, ArqueoCaja::count());

        // Con varias hay que elegir, y no vale la de otra empresa.
        $dos = CajaRegistradora::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Caja 2']);
        $ajena = CajaRegistradora::create(['empresa_id' => Empresa::factory()->create()->id, 'nombre' => 'Ajena']);
        $pantalla->call('verCaja')->assertSee('Caja 2')->assertSee('La tiene')->assertDontSee('Ajena')
            ->call('abrirCaja', '100')->call('abrirCaja', '100', $ajena->id)->call('abrirCaja', '100', $uno->id)->call('abrirCaja', '100', ['x']);
        $this->assertSame(1, ArqueoCaja::count());

        $pantalla->call('abrirCaja', '100', $dos->id)->call('verCaja')->assertSee('Caja 2');
        $this->assertSame([$uno->id, $dos->id], ArqueoCaja::orderBy('id')->pluck('caja_id')->all());
    }
}
