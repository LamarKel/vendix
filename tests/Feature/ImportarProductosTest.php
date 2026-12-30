<?php

namespace Tests\Feature;

use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Filament\Resources\ProductoResource\Pages\ListProductos;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Services\ImportarProductosService;
use App\Services\RolesEmpresaService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class ImportarProductosTest extends TestCase
{
    use RefreshDatabase;

    private function excel(array $filas, ?array $encabezados = null): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'imp').'.xlsx';
        $w = new Writer;
        $w->openToFile($ruta);
        $w->addRow(Row::fromValues($encabezados ?? array_values(ImportarProductosService::COLUMNAS)));
        foreach ($filas as $f) {
            $w->addRow(Row::fromValues($f));
        }
        $w->close();

        return $ruta;
    }

    private function importar(string $ruta, ?Empresa $empresa = null): array
    {
        return app(ImportarProductosService::class)->importar($ruta, $empresa ?? $this->empresaDefault);
    }

    public function test_crea_productos_con_categoria_existencia_y_peso(): void
    {
        $r = $this->importar($this->excel([
            ['CEM-001', 'Cemento gris', '520', '430', '18', 'Construcción', '7460000000017', 'producto', 'no', '', 25, 5, ''],
            ['CLA-025', 'Clavo 2½"', '45', '30', 'E', 'Ferretería', '', '', 'si', 'libra', 80, '', ''],
            ['SRV-01', 'Corte de madera', '100', '', '', '', '', 'servicio', '', '', 50, '', ''],
        ]));

        $this->assertSame(['creados' => 3, 'actualizados' => 0, 'errores' => []], $r);

        $cemento = Producto::where('codigo', 'CEM-001')->first();
        $this->assertEquals(520, (float) $cemento->precio);
        $this->assertSame(TasaItbis::DIECIOCHO, $cemento->tasa_itbis);
        $this->assertSame('Construcción', $cemento->categoria->nombre);
        $this->assertEquals(25, (float) $cemento->fresh()->stock);

        $clavo = Producto::where('codigo', 'CLA-025')->first();
        $this->assertSame(TipoVenta::PESADO, $clavo->tipo_venta);
        $this->assertSame('libra', $clavo->unidad_base);
        $this->assertEquals(45, (float) $clavo->precio_por_peso);
        $this->assertSame(TasaItbis::EXENTO, $clavo->tasa_itbis);

        $servicio = Producto::where('codigo', 'SRV-01')->first();
        $this->assertSame(TipoProducto::SERVICIO, $servicio->tipo);
        $this->assertFalse($servicio->controla_stock);
        $this->assertEquals(0, (float) $servicio->stock);
    }

    public function test_actualiza_por_codigo_sin_tocar_la_existencia(): void
    {
        Producto::create(['empresa_id' => $this->empresaDefault->id, 'codigo' => 'CEM-001', 'nombre' => 'Viejo', 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 1, 'precio' => 1, 'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => true, 'stock' => 7, 'activo' => true]);

        $r = $this->importar($this->excel([['cem-001', 'Cemento nuevo', '600', '', '', '', '', '', '', '', 999, '', '']]));

        $this->assertSame(1, $r['actualizados']);
        $p = Producto::where('codigo', 'CEM-001')->first();
        $this->assertSame('Cemento nuevo', $p->nombre);
        $this->assertEquals(600, (float) $p->precio);
        $this->assertEquals(7, (float) $p->stock);
    }

    public function test_con_un_error_no_importa_nada_y_dice_la_fila(): void
    {
        $r = $this->importar($this->excel([
            ['A-1', 'Bueno', '10', '', '', '', '', '', '', '', '', '', ''],
            ['A-2', '', 'abc', '', '25', '', '', '', '', '', '', '', ''],
            ['A-1', 'Repetido', '10', '', '', '', '', '', '', '', '', '', ''],
        ]));

        $this->assertSame(0, $r['creados']);
        $this->assertSame(0, Producto::count());
        $this->assertStringContainsString('Fila 3', $r['errores'][3]);
        $this->assertStringContainsString('falta el nombre', $r['errores'][3]);
        $this->assertStringContainsString('ITBIS', $r['errores'][3]);
        $this->assertStringContainsString('repetido', $r['errores'][4]);
    }

    public function test_reconoce_encabezados_simples_y_rechaza_un_archivo_sin_ellos(): void
    {
        $r = $this->importar($this->excel([['X-1', 'Simple', '5']], ['codigo', 'NOMBRE', 'Precio']));
        $this->assertSame(1, $r['creados']);

        $this->expectException(\RuntimeException::class);
        $this->importar($this->excel([['1', '2']], ['col a', 'col b']));
    }

    public function test_no_toca_productos_de_otra_empresa_con_el_mismo_codigo(): void
    {
        $otra = Empresa::factory()->create();
        Producto::create(['empresa_id' => $otra->id, 'codigo' => 'CEM-001', 'nombre' => 'De la otra', 'tipo' => TipoProducto::PRODUCTO,
            'costo' => 1, 'precio' => 1, 'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => true, 'stock' => 0, 'activo' => true]);

        $r = $this->importar($this->excel([['CEM-001', 'Mío', '9', '', '', '', '', '', '', '', '', '', '']]));

        $this->assertSame(1, $r['creados']);
        $this->assertSame('De la otra', Producto::withoutGlobalScopes()->where('empresa_id', $otra->id)->value('nombre'));
    }

    public function test_la_plantilla_se_descarga_y_se_puede_importar(): void
    {
        $r = $this->importar(app(ImportarProductosService::class)->plantilla());

        $this->assertSame(2, $r['creados']);
    }

    public function test_la_pantalla_de_productos_importa_y_la_plantilla_requiere_permiso(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $admin = User::factory()->create();
        app(RolesEmpresaService::class)->asignarAdministrador($admin, $this->empresaDefault);

        $this->actingAs($admin)->get(route('productos.plantilla'))->assertOk();

        $sinPermiso = User::factory()->create();
        $this->actingAs($sinPermiso)->get(route('productos.plantilla'))->assertForbidden();

        Storage::fake('local');
        $archivo = UploadedFile::fake()->createWithContent('productos.xlsx', file_get_contents(
            $this->excel([['IMP-1', 'Desde pantalla', '33', '', '', '', '', '', '', '', 4, '', '']])
        ));

        Livewire::actingAs($admin)
            ->test(ListProductos::class)
            ->callAction('importar', data: ['archivo' => $archivo])
            ->assertNotified('Importación completa');

        $this->assertEquals(33, (float) Producto::where('codigo', 'IMP-1')->value('precio'));
    }

    /** Un plato importado con inventario en 0 saldría agotado en Mesas. */
    public function test_se_puede_importar_sin_controlar_inventario(): void
    {
        $this->importar($this->excel([['A', 'Con', '10', '', '', '', '', '', '', '', '', '', ''], ['B', 'Sin', '10', '', '', '', '', '', '', '', '', '', '', 'no']]));
        $this->assertTrue(Producto::where('codigo', 'A')->sole()->controla_stock);
        $this->assertFalse(Producto::where('codigo', 'B')->sole()->controla_stock);

        $r = $this->importar($this->excel([['C', 'Mal', '10', '', '', '', '', '', '', '', 5, '', '', 'no'], ['D', 'Mal', '10', '', '', '', '', '', '', '', '', '', '', 'quizas']]));
        $this->assertCount(2, $r['errores']);

        // En un restaurante, sin decirlo, solo controla lo que trae existencia.
        $restaurante = Empresa::factory()->create(['perfil' => 'restaurante']);
        $this->importar($this->excel([['HAM', 'Hamburguesa', '250', '', '', '', '', '', '', '', '', '', ''], ['REF', 'Refresco', '30', '', '', '', '', '', '', '', 24, '', '']]), $restaurante);
        $this->assertFalse(Producto::where('codigo', 'HAM')->sole()->controla_stock);
        $this->assertTrue(Producto::where('codigo', 'REF')->sole()->controla_stock);
    }
}
