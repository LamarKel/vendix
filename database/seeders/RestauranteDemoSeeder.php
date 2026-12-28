<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\EstadoArqueoCaja;
use App\Enums\FormaPago;
use App\Enums\OrigenVenta;
use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoComanda;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Models\AreaRestaurante;
use App\Models\ArqueoCaja;
use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\ComandaService;
use App\Services\VentaService;
use Database\Seeders\Concerns\SiembraEmpresaDemo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

/**
 * Demo de comida rápida con mesas y delivery (informal: sin ITBIS ni comprobante).
 * Salón y terraza, menú con tamaños, 7 días de ventas y cuentas abiertas hoy.
 *
 *   sail artisan db:seed --class=RestauranteDemoSeeder
 *   Entrar: admin@restaurante.test (PIN 1234) / caja@restaurante.test / mesero@restaurante.test (password123)
 */
class RestauranteDemoSeeder extends Seeder
{
    use SiembraEmpresaDemo;

    public function run(): void
    {
        $this->abortarEnProduccion();
        $this->command?->info('Restaurante demo:');

        [$empresa, $admin] = $this->crearEmpresaDemo(PerfilEmpresa::RESTAURANTE, self::ESCENARIO_INFORMAL, [
            'razon_social' => 'Sabor Express',
            'nombre_comercial' => 'Sabor Express',
            'rnc' => '',
            'slug' => 'demo-restaurante',
            'email_admin' => 'admin@restaurante.test',
            'direccion' => 'Av. Juan Pablo Duarte #120, Santiago',
            'telefono' => '809-555-0300',
        ]);

        if ($admin->pin_autorizacion === null) {
            $admin->update(['pin_autorizacion' => Hash::make('1234')]);
        }

        $cajera = $this->crearUsuarioDemo($empresa, 'Laura Caja', 'caja@restaurante.test', 'Vendedor');
        $mesero = $this->crearUsuarioDemo($empresa, 'Pedro Mesero', 'mesero@restaurante.test', 'Mesero');

        $menu = $this->sembrarMenu($empresa);
        $mesas = $this->sembrarMesas($empresa);

        if (! Venta::where('empresa_id', $empresa->id)->exists() && ! Comanda::where('empresa_id', $empresa->id)->exists()) {
            $this->sembrarHistorial($empresa, $menu, $cajera);
            $this->sembrarCuentasAbiertas($empresa, $menu, $mesas, $mesero);
        }

        if ($this->command !== null) {
            $this->resumenEmpresa($empresa, self::ESCENARIO_INFORMAL, ['admin@restaurante.test (PIN 1234)', 'caja@restaurante.test', 'mesero@restaurante.test']);
        }
    }

    /** @return Collection<string, Producto> por código */
    private function sembrarMenu(Empresa $empresa): Collection
    {
        $productos = collect();

        foreach ([
            'Hamburguesas' => [['HAM-01', 'Hamburguesa clásica', 275, 120], ['HAM-02', 'Hamburguesa doble', 395, 190], ['HAM-03', 'Hamburguesa de pollo', 295, 130], ['HAM-04', 'Hamburguesa con tocineta', 350, 165]],
            'Pollo' => [['POL-01', 'Pechurina con papas', 325, 150], ['POL-02', 'Alitas BBQ (8 und.)', 375, 170], ['POL-03', 'Pollo frito (3 piezas)', 350, 160]],
            'Picaderas' => [['PIC-01', 'Papas fritas', 125, 45], ['PIC-02', 'Tostones', 110, 35], ['PIC-03', 'Yaroa mixta', 325, 140], ['PIC-04', 'Hot dog', 150, 60]],
            'Bebidas' => [['BEB-01', 'Refresco', 60, 28], ['BEB-02', 'Agua', 40, 15], ['BEB-03', 'Jugo natural', 120, 45], ['BEB-04', 'Batida de fresa', 175, 70]],
        ] as $categoria => $platos) {
            $categoriaId = Categoria::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => $categoria], ['activo' => true])->id;

            foreach ($platos as [$codigo, $nombre, $precio, $costo]) {
                $productos[$codigo] = Producto::firstOrCreate(['empresa_id' => $empresa->id, 'codigo' => $codigo], [
                    'nombre' => $nombre, 'categoria_id' => $categoriaId, 'precio' => $precio, 'costo' => $costo,
                    'tipo' => TipoProducto::PRODUCTO, 'tipo_venta' => TipoVenta::CONTABLE, 'unidad_base' => 'unidad',
                    'tasa_itbis' => TasaItbis::EXENTO, 'controla_stock' => false, 'stock' => 0, 'activo' => true,
                ]);
            }
        }

        // Tamaños: cada presentación es un botón del menú con su precio.
        foreach ([['Pequeño', 60, true], ['Mediano', 85, false], ['Grande', 110, false]] as [$nombre, $precio, $base]) {
            $productos['BEB-01']->presentaciones()->updateOrCreate(
                $base ? ['empresa_id' => $empresa->id, 'es_base' => true] : ['empresa_id' => $empresa->id, 'nombre' => $nombre],
                ['nombre' => $nombre, 'factor' => 1, 'precio' => $precio, 'es_base' => $base, 'activa' => true],
            );
        }

        return $productos;
    }

    /** @return Collection<string, Mesa> por nombre */
    private function sembrarMesas(Empresa $empresa): Collection
    {
        $mesas = collect();

        // [nombre, personas, forma, x, y, ancho, alto, giro]
        $plano = [
            'Salón' => [
                'mesas' => [
                    ['1', 4, 'cuadrada', 80, 100, 100, 100, 0], ['2', 4, 'cuadrada', 280, 100, 100, 100, 0], ['3', 4, 'cuadrada', 480, 100, 100, 100, 0],
                    ['4', 6, 'cuadrada', 80, 320, 190, 90, 0], ['5', 6, 'cuadrada', 390, 320, 190, 90, 0],
                    ['6', 2, 'redonda', 90, 540, 80, 80, 0], ['7', 2, 'redonda', 270, 540, 80, 80, 0], ['8', 5, 'redonda', 450, 520, 120, 120, 0],
                ],
                'elementos' => [
                    ['tipo' => 'cocina', 'x' => 860, 'y' => 20, 'ancho' => 320, 'alto' => 200, 'giro' => 0, 'texto' => 'Cocina'],
                    ['tipo' => 'barra', 'x' => 760, 'y' => 260, 'ancho' => 60, 'alto' => 260, 'giro' => 0, 'texto' => 'Barra'],
                    ['tipo' => 'caja', 'x' => 760, 'y' => 540, 'ancho' => 130, 'alto' => 70, 'giro' => 0, 'texto' => 'Caja'],
                    ['tipo' => 'bano', 'x' => 1000, 'y' => 520, 'ancho' => 180, 'alto' => 160, 'giro' => 0, 'texto' => 'Baños'],
                    ['tipo' => 'entrada', 'x' => 480, 'y' => 680, 'ancho' => 160, 'alto' => 20, 'giro' => 0, 'texto' => 'Entrada'],
                ],
            ],
            'Terraza' => [
                'mesas' => [
                    ['9', 4, 'redonda', 140, 140, 110, 110, 0], ['10', 4, 'redonda', 400, 140, 110, 110, 0],
                    ['11', 4, 'redonda', 140, 420, 110, 110, 0], ['12', 8, 'cuadrada', 400, 430, 260, 90, 0],
                ],
                'elementos' => [
                    ['tipo' => 'planta', 'x' => 30, 'y' => 30, 'ancho' => 60, 'alto' => 60, 'giro' => 0, 'texto' => ''],
                    ['tipo' => 'planta', 'x' => 30, 'y' => 610, 'ancho' => 60, 'alto' => 60, 'giro' => 0, 'texto' => ''],
                    ['tipo' => 'pared', 'x' => 820, 'y' => 0, 'ancho' => 16, 'alto' => 700, 'giro' => 0, 'texto' => ''],
                    ['tipo' => 'entrada', 'x' => 860, 'y' => 320, 'ancho' => 160, 'alto' => 40, 'giro' => 0, 'texto' => 'Al salón'],
                ],
            ],
        ];

        foreach (array_keys($plano) as $orden => $nombre) {
            $area = AreaRestaurante::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => $nombre], ['orden' => $orden, 'elementos' => $plano[$nombre]['elementos']]);

            foreach ($plano[$nombre]['mesas'] as [$n, $personas, $forma, $x, $y, $ancho, $alto, $giro]) {
                $mesas[$n] = Mesa::firstOrCreate(
                    ['empresa_id' => $empresa->id, 'area_restaurante_id' => $area->id, 'nombre' => $n],
                    ['capacidad' => $personas, 'forma' => $forma, 'x' => $x, 'y' => $y, 'ancho' => $ancho, 'alto' => $alto, 'giro' => $giro],
                );
            }
        }

        return $mesas;
    }

    private function sembrarHistorial(Empresa $empresa, Collection $p, User $cajera): void
    {
        $ventas = app(VentaService::class);
        $arqueos = app(ArqueoCajaService::class);
        $caja = Caja::where('empresa_id', $empresa->id)->first();
        $l = fn (string $c, float $q = 1) => ['producto_id' => $p[$c]->id, 'cantidad' => $q];
        $pedidos = [
            [[$l('HAM-01', 2), $l('PIC-01', 2), $l('BEB-02', 2)], FormaPago::EFECTIVO],
            [[$l('POL-02'), $l('BEB-03', 2)], FormaPago::TARJETA],
            [[$l('PIC-03', 2), $l('BEB-04')], FormaPago::TRANSFERENCIA],
            [[$l('HAM-02', 3), $l('PIC-02', 2), $l('BEB-03', 3)], FormaPago::EFECTIVO],
            [[$l('POL-01', 2), $l('BEB-02', 2)], FormaPago::EFECTIVO],
        ];

        for ($dia = 7; $dia >= 1; $dia--) {
            $fecha = now()->subDays($dia)->setTime(11, 0);
            $arqueo = ArqueoCaja::create([
                'empresa_id' => $empresa->id, 'caja_id' => $caja?->id, 'user_id' => $cajera->id,
                'fondo_inicial' => 2000, 'abierto_en' => $fecha, 'estado' => EstadoArqueoCaja::ABIERTO,
            ]);

            foreach (array_slice($pedidos, 0, 3 + $dia % 3) as $i => [$lineas, $forma]) {
                $venta = $ventas->registrar(['lineas' => $lineas, 'user_id' => $cajera->id, 'forma_pago' => $forma,
                    'arqueo_caja_id' => $arqueo->id, 'origen' => OrigenVenta::RESTAURANTE, 'sin_comprobante' => true], $empresa);
                $hora = $fecha->copy()->addHours(1 + 2 * $i);
                $venta->forceFill(['fecha' => $hora, 'created_at' => $hora])->saveQuietly();
            }

            $arqueos->cerrar($arqueo, $arqueos->resumen($arqueo)['efectivo_esperado'], null, $cajera->id);
            $arqueo->forceFill(['cerrado_en' => $fecha->copy()->setTime(23, 0)])->saveQuietly();
        }

        $arqueos->abrir('2000', $cajera->id, $empresa, $caja);
    }

    /** @param Collection<string, Mesa> $mesas */
    private function sembrarCuentasAbiertas(Empresa $empresa, Collection $p, Collection $mesas, User $mesero): void
    {
        $servicio = app(ComandaService::class);
        setPermissionsTeamId($empresa->id);
        $mesero = $mesero->fresh();

        $llenar = function (Comanda $c, array $codigos, int $minutos) use ($servicio, $empresa, $p, $mesero): void {
            foreach ($codigos as $codigo) {
                $servicio->agregar($empresa, $c->id, $mesero, $p[$codigo]->id);
            }
            $servicio->enviar($empresa, $c->id, $mesero);
            Comanda::whereKey($c->id)->update(['created_at' => now()->subMinutes($minutos)]);
        };

        $llenar($servicio->abrirMesa($empresa, $mesas['2']->id, $mesero, 3), ['HAM-02', 'HAM-01', 'PIC-01', 'PIC-01', 'BEB-01', 'BEB-01', 'BEB-03'], 42);
        $llenar($servicio->abrirMesa($empresa, $mesas['5']->id, $mesero, 1), ['POL-01', 'BEB-02'], 12);
        $llenar($servicio->abrirMesa($empresa, $mesas['7']->id, $mesero, 4), ['PIC-03', 'POL-02', 'BEB-04', 'BEB-03'], 25);

        $porCobrar = $servicio->abrirMesa($empresa, $mesas['3']->id, $mesero, 2);
        $llenar($porCobrar, ['HAM-04', 'PIC-02', 'BEB-01', 'BEB-01'], 55);
        $servicio->pedirCuenta($empresa, $porCobrar->id, $mesero);

        $llenar($servicio->abrirOrden($empresa, TipoComanda::LLEVAR, $mesero, ['cliente_nombre' => 'Ana']), ['PIC-04', 'PIC-04', 'BEB-01'], 6);
    }
}
