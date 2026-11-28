<?php

namespace Tests\Feature;

use App\Enums\EstadoArqueoCaja;
use App\Models\ArqueoCaja;
use App\Models\Cotizacion;
use App\Models\Empresa;
use App\Models\PedidoVenta;
use App\Models\Producto;
use App\Models\Venta;
use Database\Seeders\FerreteriaDemoSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FerreteriaDemoSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_siembra_la_demo_completa_y_es_idempotente(): void
    {
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FerreteriaDemoSeeder::class);
        $empresa = Empresa::where('slug', 'demo-ferreteria')->firstOrFail();
        $ventas = Venta::where('empresa_id', $empresa->id)->count();

        $this->seed(FerreteriaDemoSeeder::class);   // segunda vez: no duplica

        $this->assertSame($ventas, Venta::where('empresa_id', $empresa->id)->count());
        $this->assertGreaterThan(40, $ventas);
        $this->assertGreaterThan(40, Producto::where('empresa_id', $empresa->id)->count());
        $this->assertSame(1, ArqueoCaja::where('empresa_id', $empresa->id)->where('estado', EstadoArqueoCaja::ABIERTO)->count());
        $this->assertSame(1, Cotizacion::where('empresa_id', $empresa->id)->count());
        $this->assertSame(1, PedidoVenta::where('empresa_id', $empresa->id)->count());
        $this->assertEquals(0, (float) ArqueoCaja::where('empresa_id', $empresa->id)->where('estado', EstadoArqueoCaja::CERRADO)->sum('diferencia'));
    }
}
