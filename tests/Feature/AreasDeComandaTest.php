<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\ModuloImpresion;
use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoConexionImpresora;
use App\Enums\TipoProducto;
use App\Filament\Pages\Mesas;
use App\Filament\Resources\AreaComandaResource;
use App\Filament\Resources\AreaComandaResource\Pages\CreateAreaComanda;
use App\Filament\Resources\AreaComandaResource\Pages\EditAreaComanda;
use App\Filament\Resources\AreaComandaResource\Pages\ListAreasComanda;
use App\Filament\Resources\CategoriaResource\Pages\CreateCategoria;
use App\Filament\Resources\ProductoResource\Pages\EditProducto;
use App\Models\AreaComanda;
use App\Models\AreaRestaurante;
use App\Models\Categoria;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\Impresora;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\User;
use App\Services\ComandaService;
use App\Services\RolesEmpresaService;
use App\Support\DocumentoComanda;
use Database\Seeders\RolePermissionSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Cada producto sale en su área (Cocina, Barra...) y cada área en su impresora. */
class AreasDeComandaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    private Mesa $mesa;

    private Categoria $bebidas;

    private AreaComanda $barra;

    private Producto $plato;

    private Producto $agua;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
        $this->empresa = $this->empresaDefault;
        $this->empresa->update(['perfil' => PerfilEmpresa::RESTAURANTE]);
        app(RolesEmpresaService::class)->sembrarRolesBase($this->empresa);
        setPermissionsTeamId($this->empresa->id);
        $this->admin = User::factory()->create(['empresa_id' => $this->empresa->id]);
        $this->admin->assignRole('Administrador');
        $this->actingAs($this->admin);
        Filament::setTenant($this->empresa->fresh(), isQuiet: true);

        $salon = AreaRestaurante::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Salón']);
        $this->mesa = Mesa::create(['empresa_id' => $this->empresa->id, 'area_restaurante_id' => $salon->id, 'nombre' => '1']);
        $this->barra = AreaComanda::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Barra']);
        $this->bebidas = Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Bebidas', 'activo' => true, 'area_comanda_id' => $this->barra->id]);
        $this->plato = $this->producto('HAM', 'Hamburguesa');
        $this->agua = $this->producto('AGU', 'Botella de agua', ['categoria_id' => $this->bebidas->id]);
    }

    private function producto(string $codigo, string $nombre, array $extra = []): Producto
    {
        return Producto::create(['empresa_id' => $this->empresa->id, 'codigo' => $codigo, 'nombre' => $nombre, 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 10, 'precio' => 100, 'tasa_itbis' => TasaItbis::EXENTO, 'controla_stock' => false, 'activo' => true, ...$extra]);
    }

    private function impresora(string $nombre, ModuloImpresion $modulo): Impresora
    {
        return Impresora::create(['empresa_id' => $this->empresa->id, 'nombre' => $nombre, 'tipo_conexion' => TipoConexionImpresora::AGENTE, 'nombre_sistema' => $nombre, 'modulo' => $modulo]);
    }

    private function pedir(Producto ...$productos): Comanda
    {
        $s = app(ComandaService::class);
        $c = $s->abrirMesa($this->empresa, $this->mesa->id, $this->admin, 2);
        foreach ($productos as $p) {
            $s->agregar($this->empresa, $c->id, $this->admin, $p->id);
        }

        return $c;
    }

    /** @return array<int, array<int, string>> área => platos */
    private function papeles(Comanda $c): array
    {
        app(ComandaService::class)->enviar($this->empresa, $c->id, $this->admin);

        return array_map(fn (DocumentoComanda $d) => array_column($d->lineas, 'descripcion'), DocumentoComanda::cocinaPorArea($c->fresh(), 1));
    }

    public function test_manda_el_producto_y_despues_la_categoria(): void
    {
        $postres = AreaComanda::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Postres']);
        $batida = $this->producto('BAT', 'Batida', ['categoria_id' => $this->bebidas->id, 'area_comanda_id' => $postres->id]);
        $chicle = $this->producto('CHI', 'Chicle', ['categoria_id' => $this->bebidas->id, 'sin_comanda' => true]);

        $this->assertSame([0 => ['Hamburguesa'], $this->barra->id => ['Botella de agua'], $postres->id => ['Batida']],
            $this->papeles($this->pedir($this->plato, $this->agua, $batida, $chicle)));
    }

    public function test_area_apagada_vuelve_a_cocina(): void
    {
        $this->barra->update(['activa' => false]);
        $this->assertSame([0 => ['Hamburguesa', 'Botella de agua']], $this->papeles($this->pedir($this->plato, $this->agua)));
    }

    public function test_el_combo_se_divide(): void
    {
        $combo = $this->producto('COM', 'Combo');
        foreach ([[$this->plato, 1], [$this->agua, 2]] as [$p, $n]) {
            $combo->partes()->create(['empresa_id' => $this->empresa->id, 'tipo' => 'combo', 'componente_id' => $p->id, 'cantidad' => $n, 'unidad' => 'unidad']);
        }
        $c = $this->pedir($combo);
        app(ComandaService::class)->enviar($this->empresa, $c->id, $this->admin);
        $papeles = DocumentoComanda::cocinaPorArea($c->fresh(), 1);

        $this->assertSame(['1 x Hamburguesa'], $papeles[0]->lineas[0]['detalle']);
        $this->assertSame(['2 x Botella de agua'], $papeles[$this->barra->id]->lineas[0]['detalle']);
        $this->assertSame('COMANDA BARRA', $papeles[$this->barra->id]->encabezado);
        // La cuenta del cliente sigue entera.
        $this->assertSame(['1 x Hamburguesa', '2 x Botella de agua'], DocumentoComanda::cuenta($c->fresh())->lineas[0]['detalle']);
    }

    public function test_cada_area_sale_por_su_impresora_y_la_anulacion_tambien(): void
    {
        $this->impresora('Cocina80', ModuloImpresion::COCINA);
        $this->barra->update(['impresora_id' => $this->impresora('Barra80', ModuloImpresion::REPORTES)->id]);
        $c = $this->pedir($this->plato, $this->agua);

        $pantalla = Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('enviar');
        $papeles = collect($pantalla->effects['dispatches'])->where('name', 'imprimir-agente')->pluck('params')
            ->mapWithKeys(fn (array $d) => [$d['impresora'] => base64_decode($d['datos'])]);
        $this->assertSame(['Cocina80', 'Barra80'], $papeles->keys()->all());
        $this->assertStringContainsString('Hamburguesa', $papeles['Cocina80']);
        $this->assertStringNotContainsString('agua', $papeles['Cocina80']);
        $this->assertStringContainsString('Botella de agua', $papeles['Barra80']);
        $this->assertStringNotContainsString('Hamburguesa', $papeles['Barra80']);

        $linea = $c->detalles()->where('producto_id', $this->agua->id)->sole();
        $pantalla->callAction(TestAction::make('anularLinea')->arguments(['linea' => $linea->id]), ['motivo' => 'no la quiso'])
            ->assertDispatched('imprimir-agente', fn ($e, array $d) => $d['impresora'] === 'Barra80' && str_contains(base64_decode($d['datos']), 'ANULADO'));
    }

    public function test_por_navegador_se_abre_una_sola_ventana_con_una_hoja_por_area(): void
    {
        $c = $this->pedir($this->plato, $this->agua);
        $areas = '0-'.$this->barra->id;
        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('enviar')
            ->assertDispatched('abrir-ticket', fn ($e, array $d) => str_contains($d['url'], "areas={$areas}"));

        $this->get(route('comandas.imprimir', [$c, 'cocina', 'envio' => 1, 'areas' => $areas]))->assertOk()
            ->assertSeeInOrder(['break-after', 'Hamburguesa', 'COMANDA BARRA', 'Botella de agua'], false);
        $this->get(route('comandas.imprimir', [$c, 'cocina', 'envio' => 1, 'areas' => $this->barra->id]))->assertDontSee('Hamburguesa');
        $this->get(route('comandas.imprimir', [$c, 'cocina', 'envio' => 1, 'areas' => '99999']))->assertNotFound();
    }

    public function test_lo_que_no_sale_en_comanda_no_imprime_nada(): void
    {
        $this->agua->update(['salida_comanda' => 'ninguna']);
        $c = $this->pedir($this->agua);
        Livewire::test(Mesas::class)->call('tocarMesa', $this->mesa->id)->call('enviar')
            ->assertNotDispatched('abrir-ticket')->assertNotDispatched('imprimir-agente')->assertNotified();
        $this->assertSame(1, $c->fresh()->ultimo_envio);
    }

    public function test_pantallas_y_aislamiento_por_empresa(): void
    {
        $otra = Empresa::factory()->create();
        $areaAjena = AreaComanda::create(['empresa_id' => $otra->id, 'nombre' => 'Barra ajena']);
        $categoriaAjena = Categoria::create(['empresa_id' => $otra->id, 'nombre' => 'Ajena', 'activo' => true]);
        $impresoraAjena = Impresora::create(['empresa_id' => $otra->id, 'nombre' => 'Ajena', 'tipo_conexion' => TipoConexionImpresora::NAVEGADOR, 'modulo' => ModuloImpresion::COCINA]);
        $platos = Categoria::create(['empresa_id' => $this->empresa->id, 'nombre' => 'Platos', 'activo' => true]);

        $this->get(AreaComandaResource::getUrl())->assertOk()->assertSee('Barra')->assertDontSee('Barra ajena');
        Livewire::test(ListAreasComanda::class)->assertCanSeeTableRecords([$this->barra]);
        $this->get(AreaComandaResource::getUrl('edit', ['record' => $areaAjena]))->assertNotFound();

        Livewire::test(CreateAreaComanda::class)->fillForm(['nombre' => 'Parrilla', 'impresora_id' => $impresoraAjena->id])->call('create')->assertHasFormErrors(['impresora_id']);
        Livewire::test(CreateAreaComanda::class)->fillForm(['nombre' => 'Parrilla', 'categorias' => [$categoriaAjena->id]])->call('create')->assertHasFormErrors();
        Livewire::test(CreateAreaComanda::class)->fillForm(['nombre' => 'Parrilla', 'categorias' => [$platos->id]])->call('create')->assertHasNoFormErrors();
        $parrilla = AreaComanda::where('nombre', 'Parrilla')->sole();
        $this->assertSame($this->empresa->id, $parrilla->empresa_id);
        $this->assertSame($parrilla->id, $platos->fresh()->area_comanda_id);
        $this->assertNull($categoriaAjena->fresh()->area_comanda_id);

        Livewire::test(EditAreaComanda::class, ['record' => $parrilla->id])->assertFormSet(['categorias' => [$platos->id]])
            ->fillForm(['categorias' => []])->call('save')->assertHasNoFormErrors();
        $this->assertNull($platos->fresh()->area_comanda_id);
        $this->assertSame($this->barra->id, $this->bebidas->fresh()->area_comanda_id);

        Livewire::test(CreateCategoria::class)->fillForm(['nombre' => 'Cervezas', 'salida_comanda' => $this->barra->id])->call('create')->assertHasNoFormErrors();
        $this->assertSame($this->barra->id, Categoria::where('nombre', 'Cervezas')->sole()->area_comanda_id);

        $this->agua->presentaciones()->create(['empresa_id' => $this->empresa->id, 'nombre' => 'Unidad', 'factor' => 1, 'precio' => 100, 'es_base' => true, 'activa' => true]);
        Livewire::test(EditProducto::class, ['record' => $this->agua->id])->fillForm(['salida_comanda' => $areaAjena->id])->call('save')->assertHasFormErrors(['salida_comanda']);
        Livewire::test(EditProducto::class, ['record' => $this->agua->id])->fillForm(['salida_comanda' => 'ninguna'])->call('save')->assertHasNoFormErrors();
        $this->assertTrue($this->agua->fresh()->sin_comanda);
        Livewire::test(EditProducto::class, ['record' => $this->agua->id])->assertFormSet(['salida_comanda' => 'ninguna'])
            ->fillForm(['salida_comanda' => null])->call('save')->assertHasNoFormErrors();
        $this->assertSame([false, null], [$this->agua->fresh()->sin_comanda, $this->agua->fresh()->area_comanda_id]);
    }
}
