<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\FormaPago;
use App\Enums\Modulo;
use App\Enums\MotivoMovimientoCaja;
use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoPago;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Models\ArqueoCaja;
use App\Models\Caja;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Descuento;
use App\Models\Empresa;
use App\Models\Producto;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\VentaService;
use Database\Seeders\Concerns\SiembraEmpresaDemo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

/**
 * Demo para una tienda de ropa y calzado que vende SIN comprobante (informal: sin ITBIS).
 * "Boutique Estilo RD": ropa de dama, caballero, niños, calzado y accesorios, con cada talla como
 * su propio código (y código de barras) para llevar la existencia por talla.
 *
 *  - ~60 productos en 7 categorías; algunos bajo el mínimo y uno agotado.
 *  - Clientes: clienta frecuente con crédito (fiado) y una revendedora.
 *  - Descuentos en caja (con PIN del admin): 10 % y 20 % liquidación.
 *  - 14 días de ventas cerradas, caja abierta hoy con entrada/salida y un fiado.
 *
 *   sail artisan db:seed --class=TiendaRopaDemoSeeder
 *   Entrar: admin@tienda.test (PIN 1234) / caja@tienda.test (password123)
 */
class TiendaRopaDemoSeeder extends Seeder
{
    use SiembraEmpresaDemo;

    private const MODULOS_EXTRA = [
        Modulo::MAESTROS_DESCUENTOS,
        Modulo::MAESTROS_PROMOCIONES,
        Modulo::VENTAS_ARQUEO_CAJA,
        Modulo::INVENTARIO_KARDEX,
        Modulo::CUENTAS_POR_COBRAR,
    ];

    public function run(): void
    {
        $this->abortarEnProduccion();
        $this->command?->info('Tienda de ropa demo:');

        [$empresa, $admin] = $this->crearEmpresaDemo(PerfilEmpresa::RETAIL, self::ESCENARIO_INFORMAL, [
            'razon_social' => 'Boutique Estilo RD',
            'nombre_comercial' => 'Boutique Estilo RD',
            'rnc' => '',
            'slug' => 'demo-tienda',
            'email_admin' => 'admin@tienda.test',
            'direccion' => 'Calle del Sol #88, Santiago',
            'telefono' => '809-582-0000',
        ], self::MODULOS_EXTRA);

        if ($admin->pin_autorizacion === null) {
            $admin->update(['pin_autorizacion' => Hash::make('1234')]);
        }

        $cajera = $this->crearUsuarioDemo($empresa, 'María Cajera', 'caja@tienda.test', 'Vendedor');
        $this->crearUsuarioDemo($empresa, 'Juana Almacén', 'almacen@tienda.test', 'Almacenista');

        $productos = $this->sembrarProductos($empresa);
        $clientes = $this->sembrarClientes($empresa);

        Descuento::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Descuento 10%'],
            ['porcentaje' => 10, 'en_pos' => true, 'en_cotizaciones' => true, 'activo' => true]);
        Descuento::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Liquidación 20%'],
            ['porcentaje' => 20, 'en_pos' => true, 'en_cotizaciones' => false, 'activo' => true]);

        if (! Venta::where('empresa_id', $empresa->id)->exists()) {
            $this->sembrarHistorial($empresa, $productos, $clientes, $cajera, $admin);
        }

        $this->resumenEmpresa($empresa, self::ESCENARIO_INFORMAL, ['admin@tienda.test (PIN 1234)', 'caja@tienda.test', 'almacen@tienda.test']);
    }

    /** @return Collection<string, Producto> por código */
    private function sembrarProductos(Empresa $empresa): Collection
    {
        $categorias = collect(['Dama', 'Caballero', 'Niños', 'Calzado', 'Accesorios', 'Ropa interior', 'Deportivo'])
            ->mapWithKeys(fn ($n) => [$n => Categoria::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => $n], ['activo' => true])->id]);

        $productos = collect();
        $barra = 7469000000000;
        $crear = function (string $codigo, string $cat, string $nombre, float $precio, float $costo, float $stock, float $min) use ($empresa, $categorias, $productos, &$barra) {
            $barra += 7;

            return $productos[$codigo] = Producto::firstOrCreate(['empresa_id' => $empresa->id, 'codigo' => $codigo], [
                'nombre' => $nombre, 'categoria_id' => $categorias[$cat], 'precio' => $precio, 'costo' => $costo,
                'stock' => $stock, 'stock_minimo' => $min, 'tipo' => TipoProducto::PRODUCTO, 'tipo_venta' => TipoVenta::CONTABLE,
                'unidad_base' => 'unidad', 'tasa_itbis' => TasaItbis::EXENTO, 'controla_stock' => true, 'activo' => true,
                'codigo_barra' => (string) $barra,
            ]);
        };

        // Artículos con talla: un código por talla, para llevar la existencia de cada una.
        // [código base, categoría, nombre, precio, costo, [talla => existencia]]
        $conTalla = [
            ['JEA-D', 'Dama', 'Jeans dama skinny azul', 1450, 780, ['4' => 6, '6' => 8, '8' => 7, '10' => 5, '12' => 2]],
            ['BLU-D', 'Dama', 'Blusa satinada manga larga', 995, 480, ['S' => 9, 'M' => 12, 'L' => 6, 'XL' => 3]],
            ['VES-D', 'Dama', 'Vestido casual floreado', 1650, 820, ['S' => 4, 'M' => 6, 'L' => 3]],
            ['JEA-C', 'Caballero', 'Jeans caballero corte recto', 1650, 850, ['30' => 6, '32' => 10, '34' => 9, '36' => 4, '38' => 1]],
            ['POL-C', 'Caballero', 'Polo piqué caballero', 850, 390, ['S' => 8, 'M' => 15, 'L' => 12, 'XL' => 7, 'XXL' => 2]],
            ['CAM-C', 'Caballero', 'Camisa de vestir manga larga', 1250, 610, ['15' => 5, '15.5' => 7, '16' => 6, '16.5' => 3]],
            ['TEN-U', 'Calzado', 'Tenis urbano blanco', 2950, 1650, ['7' => 3, '8' => 5, '9' => 6, '10' => 4, '11' => 2]],
            ['SAN-D', 'Calzado', 'Sandalia dama plataforma', 1350, 690, ['6' => 4, '7' => 6, '8' => 5, '9' => 0]],
            ['ZAP-C', 'Calzado', 'Zapato de vestir caballero', 3450, 1900, ['8' => 3, '9' => 4, '10' => 3, '11' => 1]],
            ['UNI-N', 'Niños', 'Conjunto escolar niño', 1150, 560, ['6' => 8, '8' => 10, '10' => 9, '12' => 6]],
        ];
        foreach ($conTalla as [$base, $cat, $nombre, $precio, $costo, $tallas]) {
            foreach ($tallas as $talla => $stock) {
                // Existencia inicial suficiente para el historial de 14 días; lo que queda es lo que se ve.
                $crear("{$base}-{$talla}", $cat, "{$nombre} T-{$talla}", $precio, $costo, $stock === 0 ? 0 : $stock + 40, 2);
            }
        }

        // Talla única.
        foreach ([
            ['CAR-001', 'Accesorios', 'Cartera de mano dama', 1850, 950, 10, 3],
            ['COR-001', 'Accesorios', 'Correa de piel caballero', 750, 340, 14, 4],
            ['GOR-001', 'Accesorios', 'Gorra bordada', 595, 260, 20, 5],
            ['LEN-001', 'Accesorios', 'Lentes de sol', 650, 250, 2, 5],     // bajo el mínimo
            ['MED-001', 'Ropa interior', 'Medias deportivas (paquete 3)', 395, 170, 30, 8],
            ['BOX-001', 'Ropa interior', 'Bóxer algodón (paquete 3)', 695, 310, 25, 6],
            ['PIJ-001', 'Ropa interior', 'Pijama dama algodón', 1150, 540, 0, 3],  // agotado
            ['LEG-001', 'Deportivo', 'Leggings deportivos', 895, 410, 18, 5],
            ['CAM-D01', 'Deportivo', 'Camiseta dry-fit', 650, 280, 22, 6],
            ['MOC-001', 'Accesorios', 'Mochila escolar', 1450, 720, 9, 3],
        ] as [$codigo, $cat, $nombre, $precio, $costo, $stock, $min]) {
            $crear($codigo, $cat, $nombre, $precio, $costo, $stock < $min ? $stock : $stock + 40, $min);
        }

        return $productos;
    }

    /** @return array<string, Cliente> */
    private function sembrarClientes(Empresa $empresa): array
    {
        $frecuente = Cliente::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Yokasta Rodríguez'], [
            'tipo_documento' => \App\Enums\TipoDocumentoCliente::CEDULA, 'documento' => '03100765432',
            'telefono' => '829-555-0101', 'activo' => true,
        ]);
        $revendedora = Cliente::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Carmen Ventas por Catálogo'], [
            'tipo_documento' => \App\Enums\TipoDocumentoCliente::CEDULA, 'documento' => '03100987654',
            'telefono' => '809-555-0202', 'activo' => true,
        ]);

        return ['frecuente' => $frecuente, 'revendedora' => $revendedora];
    }

    private function sembrarHistorial(Empresa $empresa, Collection $p, array $clientes, User $cajera, User $admin): void
    {
        $servicio = app(VentaService::class);
        $arqueos = app(ArqueoCajaService::class);
        $caja = Caja::where('empresa_id', $empresa->id)->first();
        $l = fn (string $c, float $q = 1) => ['producto_id' => $p[$c]->id, 'cantidad' => $q];
        $sin = ['sin_comprobante' => true];

        $canastas = [
            [[$l('JEA-D-8'), $l('BLU-D-M')], FormaPago::EFECTIVO],
            [[$l('POL-C-L', 2), $l('MED-001')], FormaPago::TARJETA],
            [[$l('TEN-U-9')], FormaPago::TRANSFERENCIA],
            [[$l('VES-D-M'), $l('CAR-001')], FormaPago::EFECTIVO],
            [[$l('UNI-N-8', 2), $l('MOC-001')], FormaPago::EFECTIVO],
            [[$l('GOR-001'), $l('CAM-D01', 2)], FormaPago::TARJETA],
            [[$l('JEA-C-32'), $l('COR-001')], FormaPago::EFECTIVO],
        ];

        for ($dia = 14; $dia >= 1; $dia--) {
            $fecha = now()->subDays($dia)->setTime(9, 0);
            $arqueo = ArqueoCaja::create([
                'empresa_id' => $empresa->id, 'caja_id' => $caja?->id, 'user_id' => $cajera->id,
                'fondo_inicial' => 2000, 'abierto_en' => $fecha, 'estado' => \App\Enums\EstadoArqueoCaja::ABIERTO,
            ]);

            foreach (array_slice($canastas, 0, 3 + ($dia % 5)) as $i => [$lineas, $forma]) {
                $venta = $servicio->registrar(['lineas' => $lineas, 'user_id' => $cajera->id, 'forma_pago' => $forma,
                    'arqueo_caja_id' => $arqueo->id] + $sin, $empresa);
                $venta->forceFill(['fecha' => $fecha->copy()->addHours(1 + $i), 'created_at' => $fecha->copy()->addHours(1 + $i)])->saveQuietly();
            }

            $esperado = $arqueos->resumen($arqueo)['efectivo_esperado'];
            $arqueos->cerrar($arqueo, $esperado, null, $cajera->id);
            $arqueo->forceFill(['cerrado_en' => $fecha->copy()->setTime(19, 0)])->saveQuietly();
        }

        // Fiado a la clienta frecuente.
        $servicio->registrar(['lineas' => [$l('VES-D-S'), $l('SAN-D-7')], 'user_id' => $cajera->id,
            'cliente_id' => $clientes['frecuente']->id, 'forma_pago' => FormaPago::EFECTIVO, 'tipo_pago' => TipoPago::CREDITO->value,
            'fecha_limite_pago' => now()->addDays(15)->toDateString()] + $sin, $empresa);

        // Revendedora: compra al por mayor.
        $servicio->registrar(['lineas' => [$l('BLU-D-S', 3), $l('BLU-D-M', 3), $l('LEG-001', 4)], 'user_id' => $cajera->id,
            'cliente_id' => $clientes['revendedora']->id, 'forma_pago' => FormaPago::TRANSFERENCIA] + $sin, $empresa);

        // Hoy: caja abierta con ventas, una entrada y una salida.
        $hoy = $arqueos->abrir('2500', $cajera->id, $empresa, $caja);
        foreach (array_slice($canastas, 0, 3) as [$lineas, $forma]) {
            $servicio->registrar(['lineas' => $lineas, 'user_id' => $cajera->id, 'forma_pago' => $forma, 'arqueo_caja_id' => $hoy->id] + $sin, $empresa);
        }
        $arqueos->registrarMovimiento($hoy, $empresa, $cajera, 'entrada', MotivoMovimientoCaja::CAMBIO, '1000', 'Sencillo del banco');
        $arqueos->registrarMovimiento($hoy, $empresa, $cajera, 'salida', MotivoMovimientoCaja::GASTO, '300', 'Fundas y etiquetas', $admin);
    }
}
