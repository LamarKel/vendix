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
use App\Models\ListaPrecio;
use App\Models\PedidoVenta;
use App\Models\Producto;
use App\Models\ProductoPresentacion;
use App\Models\User;
use App\Models\Venta;
use App\Services\ArqueoCajaService;
use App\Services\CotizacionService;
use App\Services\PedidoVentaService;
use App\Services\VentaService;
use App\Support\ComprobanteVenta;
use Database\Seeders\Concerns\SiembraEmpresaDemo;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Hash;

/**
 * Demo para enseñar Vendix a clientes: "Ferretería El Constructor" (tipo B, ITBIS incluido).
 * Pensada para una presentación de 15 minutos, con todo vivo:
 *
 *  - ~45 productos reales de ferretería en 8 categorías, con códigos de barras, presentaciones
 *    (unidad / caja / galón / cubeta), clavos por libra y servicios (corte, mezcla de pintura).
 *  - Clientes: contratista con RNC y lista de precio "Contratista", maestro de obra a crédito.
 *  - Descuentos: 5 % en caja (con PIN) y "Contratista 10 %" para cotizaciones.
 *  - Supervisor con PIN 1234 (admin) para autorizar descuentos y salidas de caja.
 *  - Ventas de los últimos 14 días (gráficas y reportes con datos), una caja abierta hoy con
 *    entradas/salidas, una cotización vigente para halar en caja y un pedido en espera.
 *
 *   sail artisan db:seed --class=FerreteriaDemoSeeder
 *   Entrar: admin@ferreteria.test / caja@ferreteria.test / vendedor@ferreteria.test (password123)
 */
class FerreteriaDemoSeeder extends Seeder
{
    use SiembraEmpresaDemo;

    private const MODULOS_EXTRA = [
        Modulo::MAESTROS_DESCUENTOS,
        Modulo::MAESTROS_PROMOCIONES,
        Modulo::MAESTROS_LISTAS_PRECIO,
        Modulo::VENTAS_ARQUEO_CAJA,
        Modulo::INVENTARIO_KARDEX,
        Modulo::ECF_SECUENCIAS,
        Modulo::CUENTAS_POR_COBRAR,
        Modulo::VENTAS_DESPACHOS,
        Modulo::VENTAS_DELIVERY,
    ];

    public function run(): void
    {
        $this->abortarEnProduccion();
        $this->command?->info('Ferretería demo:');

        [$empresa, $admin] = $this->crearEmpresaDemo(PerfilEmpresa::RETAIL, self::ESCENARIO_TIPO_B, [
            'razon_social' => 'Ferretería El Constructor SRL',
            'nombre_comercial' => 'Ferretería El Constructor',
            'rnc' => '131900501',
            'slug' => 'demo-ferreteria',
            'email_admin' => 'admin@ferreteria.test',
            'direccion' => 'Av. Estrella Sadhalá #45, Santiago',
            'telefono' => '809-580-0000',
        ], self::MODULOS_EXTRA);

        if ($admin->pin_autorizacion === null) {
            $admin->update(['pin_autorizacion' => Hash::make('1234')]);
        }

        $cajera = $this->crearUsuarioDemo($empresa, 'Ana Cajera', 'caja@ferreteria.test', 'Vendedor');
        $vendedor = $this->crearUsuarioDemo($empresa, 'Luis Vendedor', 'vendedor@ferreteria.test', 'Vendedor');
        $this->crearUsuarioDemo($empresa, 'Pedro Almacén', 'almacen@ferreteria.test', 'Almacenista');
        // Motorista para probar el delivery (se le abre el turno en Ventas → Delivery).
        $this->crearUsuarioDemo($empresa, 'Luis Motorista', 'motorista@ferreteria.test', 'Vendedor')->forceFill(['es_motorista' => true])->save();

        $productos = $this->sembrarProductos($empresa);
        $clientes = $this->sembrarClientes($empresa);

        Descuento::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Descuento 5%'],
            ['porcentaje' => 5, 'en_pos' => true, 'en_cotizaciones' => false, 'activo' => true]);
        $descContratista = Descuento::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Contratista 10%'],
            ['porcentaje' => 10, 'en_pos' => false, 'en_cotizaciones' => true, 'activo' => true]);

        if (! Venta::where('empresa_id', $empresa->id)->exists()) {
            $this->sembrarHistorial($empresa, $productos, $clientes, $cajera, $admin, $vendedor, $descContratista);
        }

        $this->resumenEmpresa($empresa, self::ESCENARIO_TIPO_B, ['admin@ferreteria.test (PIN 1234)', 'caja@ferreteria.test', 'vendedor@ferreteria.test', 'almacen@ferreteria.test']);
    }

    /** @return Collection<string, Producto> por código */
    private function sembrarProductos(Empresa $empresa): Collection
    {
        $categorias = collect(['Construcción', 'Plomería', 'Electricidad', 'Pinturas', 'Herramientas', 'Tornillería', 'Hogar', 'Servicios'])
            ->mapWithKeys(fn ($n) => [$n => Categoria::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => $n], ['activo' => true])->id]);

        $productos = collect();
        $crear = function (string $codigo, string $cat, string $nombre, float $precio, float $costo, float $stock, float $min, array $extra = []) use ($empresa, $categorias, $productos) {
            return $productos[$codigo] = Producto::firstOrCreate(['empresa_id' => $empresa->id, 'codigo' => $codigo], $extra + [
                'nombre' => $nombre, 'categoria_id' => $categorias[$cat], 'precio' => $precio, 'costo' => $costo,
                'stock' => $stock, 'stock_minimo' => $min, 'tipo' => TipoProducto::PRODUCTO, 'tipo_venta' => TipoVenta::CONTABLE,
                'unidad_base' => 'unidad', 'tasa_itbis' => TasaItbis::DIECIOCHO, 'controla_stock' => true, 'activo' => true,
            ]);
        };

        // [código, categoría, nombre, precio, costo, existencia, mínimo, código de barras]
        $lista = [
            ['CON-001', 'Construcción', 'Cemento gris Portland 42.5 kg', 545, 455, 180, 40, '7460100000011'],
            ['CON-002', 'Construcción', 'Varilla corrugada 3/8" x 20 pies', 265, 210, 400, 80, '7460100000028'],
            ['CON-003', 'Construcción', 'Varilla corrugada 1/2" x 20 pies', 465, 380, 250, 50, '7460100000035'],
            ['CON-004', 'Construcción', 'Block de 6"', 38, 29, 2500, 500, ''],
            ['CON-005', 'Construcción', 'Arena lavada (metro)', 1850, 1400, 20, 5, ''],
            ['CON-006', 'Construcción', 'Alambre dulce (libra)', 75, 52, 3, 10, ''],   // bajo el mínimo
            ['CON-007', 'Construcción', 'Zinc acanalado 12 pies cal. 26', 890, 720, 60, 15, '7460100000073'],
            ['PLO-001', 'Plomería', 'Tubo PVC 1/2" x 19 pies', 165, 120, 300, 50, '7460100000110'],
            ['PLO-002', 'Plomería', 'Tubo PVC 3/4" x 19 pies', 215, 160, 220, 40, '7460100000127'],
            ['PLO-003', 'Plomería', 'Codo PVC 1/2"', 15, 8, 900, 150, '7460100000134'],
            ['PLO-004', 'Plomería', 'Llave de paso 1/2" bronce', 395, 280, 45, 10, '7460100000141'],
            ['PLO-005', 'Plomería', 'Pegamento PVC 1/4 galón', 450, 320, 30, 8, '7460100000158'],
            ['PLO-006', 'Plomería', 'Inodoro completo blanco', 6450, 4900, 6, 2, '7460100000165'],
            ['PLO-007', 'Plomería', 'Tinaco 600 galones', 9800, 7600, 4, 1, ''],
            ['ELE-001', 'Electricidad', 'Cable THHN #12 (pie)', 28, 18, 1500, 300, ''],
            ['ELE-002', 'Electricidad', 'Breaker 20A 1 polo', 425, 300, 40, 10, '7460100000219'],
            ['ELE-003', 'Electricidad', 'Tomacorriente doble', 135, 85, 120, 25, '7460100000226'],
            ['ELE-004', 'Electricidad', 'Bombillo LED 9W', 95, 55, 240, 50, '7460100000233'],
            ['ELE-005', 'Electricidad', 'Cinta aislante 3M', 85, 55, 0, 20, '7460100000240'],  // agotado
            ['ELE-006', 'Electricidad', 'Panel eléctrico 8 circuitos', 2950, 2200, 8, 2, '7460100000257'],
            ['HER-001', 'Herramientas', 'Martillo de uña 16 oz', 595, 410, 25, 5, '7460100000318'],
            ['HER-002', 'Herramientas', 'Taladro percutor 1/2" 650W', 4850, 3600, 7, 2, '7460100000325'],
            ['HER-003', 'Herramientas', 'Cinta métrica 8 m', 395, 260, 40, 8, '7460100000332'],
            ['HER-004', 'Herramientas', 'Nivel de aluminio 24"', 650, 450, 18, 4, '7460100000349'],
            ['HER-005', 'Herramientas', 'Carretilla 6 pies³', 4750, 3700, 5, 2, ''],
            ['HER-006', 'Herramientas', 'Pala cuadrada', 685, 480, 22, 5, '7460100000363'],
            ['TOR-001', 'Tornillería', 'Tornillo drywall 1-1/4" (caja 100)', 195, 120, 80, 15, '7460100000417'],
            ['TOR-002', 'Tornillería', 'Taco plástico 1/4" (bolsa 50)', 95, 55, 100, 20, '7460100000424'],
            ['HOG-001', 'Hogar', 'Candado 40 mm', 450, 300, 35, 8, '7460100000516'],
            ['HOG-002', 'Hogar', 'Escalera de aluminio 6 peldaños', 5450, 4100, 4, 1, ''],
            ['HOG-003', 'Hogar', 'Manguera de jardín 50 pies', 1250, 850, 12, 3, '7460100000530'],
        ];
        foreach ($lista as [$codigo, $cat, $nombre, $precio, $costo, $stock, $min, $barra]) {
            $crear($codigo, $cat, $nombre, $precio, $costo, $stock, $min, $barra !== '' ? ['codigo_barra' => $barra] : []);
        }

        // Clavos por libra.
        $crear('TOR-003', 'Tornillería', 'Clavo de acero 2-1/2"', 65, 42, 220, 40, ['tipo_venta' => TipoVenta::PESADO, 'unidad_base' => 'libra', 'precio_por_peso' => 65]);
        $crear('TOR-004', 'Tornillería', 'Clavo de zinc 2"', 85, 58, 90, 20, ['tipo_venta' => TipoVenta::PESADO, 'unidad_base' => 'libra', 'precio_por_peso' => 85]);

        // Pintura con presentaciones (galón / cubeta de 5) y unidad base = galón.
        foreach ([
            ['PIN-001', 'Pintura acrílica blanca', 1150, 820, 60, 10],
            ['PIN-002', 'Pintura acrílica gris perla', 1150, 820, 35, 8],
            ['PIN-003', 'Esmalte de aceite negro', 1350, 960, 20, 5],
        ] as [$codigo, $nombre, $precio, $costo, $stock, $min]) {
            $p = $crear($codigo, 'Pinturas', $nombre.' (galón)', $precio, $costo, $stock, $min);
            foreach ([['Galón', 1, $precio, true], ['Cubeta (5 gal)', 5, round($precio * 4.6, -1), false]] as [$n, $f, $pr, $base]) {
                ProductoPresentacion::firstOrCreate(['empresa_id' => $empresa->id, 'producto_id' => $p->id, 'nombre' => $n],
                    ['factor' => $f, 'precio' => $pr, 'es_base' => $base, 'activa' => true]);
            }
        }
        $crear('PIN-004', 'Pinturas', 'Brocha 3"', 185, 110, 60, 12, ['codigo_barra' => '7460100000615']);
        $crear('PIN-005', 'Pinturas', 'Rodillo 9" con bandeja', 425, 280, 30, 6, ['codigo_barra' => '7460100000622']);

        // Servicios sin inventario.
        $crear('SRV-001', 'Servicios', 'Corte de varilla / tubo', 50, 0, 0, 0, ['tipo' => TipoProducto::SERVICIO, 'controla_stock' => false]);
        $crear('SRV-002', 'Servicios', 'Mezcla de color de pintura', 150, 0, 0, 0, ['tipo' => TipoProducto::SERVICIO, 'controla_stock' => false]);
        $crear('SRV-003', 'Servicios', 'Entrega a obra (Santiago)', 500, 0, 0, 0, ['tipo' => TipoProducto::SERVICIO, 'controla_stock' => false]);

        return $productos;
    }

    /** @return array<string, Cliente> */
    private function sembrarClientes(Empresa $empresa): array
    {
        $lista = ListaPrecio::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Contratista'],
            ['descripcion' => 'Precio especial para constructoras', 'activa' => true]);

        $constructora = Cliente::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Constructora Cibao SRL'], [
            'tipo_documento' => \App\Enums\TipoDocumentoCliente::RNC, 'documento' => '131900502',
            'telefono' => '809-581-2222', 'email' => 'compras@constructoracibao.test', 'lista_precio_id' => $lista->id, 'activo' => true,
        ]);
        $maestro = Cliente::firstOrCreate(['empresa_id' => $empresa->id, 'nombre' => 'Rafael "El Maestro" Peña'], [
            'tipo_documento' => \App\Enums\TipoDocumentoCliente::CEDULA, 'documento' => '03100123456', 'telefono' => '829-555-0303', 'activo' => true,
        ]);

        // Precios de contratista para lo que más compran.
        foreach (['CON-001' => 515, 'CON-002' => 249, 'CON-003' => 440, 'CON-004' => 35] as $codigo => $precio) {
            $producto = Producto::where('empresa_id', $empresa->id)->where('codigo', $codigo)->first();
            $lista->productos()->syncWithoutDetaching([$producto->id => ['precio' => $precio]]);
        }

        return ['constructora' => $constructora, 'maestro' => $maestro];
    }

    private function sembrarHistorial(Empresa $empresa, Collection $p, array $clientes, User $cajera, User $admin, User $vendedor, Descuento $descContratista): void
    {
        $servicio = app(VentaService::class);
        $caja = Caja::where('empresa_id', $empresa->id)->first();
        $l = fn (string $c, float $q) => ['producto_id' => $p[$c]->id, 'cantidad' => $q];

        // Ventas de los últimos 14 días (cerradas en su arqueo de cada día) para que el
        // escritorio y los reportes tengan datos.
        $canastas = [
            [[$l('CON-001', 5), $l('CON-004', 50)], FormaPago::EFECTIVO],
            [[$l('PLO-001', 4), $l('PLO-003', 12), $l('PLO-005', 1)], FormaPago::TARJETA],
            [[$l('ELE-002', 2), $l('ELE-003', 6), $l('ELE-001', 100)], FormaPago::EFECTIVO],
            [[$l('PIN-001', 2), $l('PIN-004', 2), $l('PIN-005', 1), $l('SRV-002', 1)], FormaPago::TRANSFERENCIA],
            [[$l('HER-001', 1), $l('TOR-003', 3.5), $l('HER-003', 1)], FormaPago::EFECTIVO],
            [[$l('ELE-004', 10), $l('HOG-001', 1)], FormaPago::EFECTIVO],
        ];

        for ($dia = 14; $dia >= 1; $dia--) {
            $fecha = now()->subDays($dia)->setTime(8, 0);
            $arqueo = ArqueoCaja::create([
                'empresa_id' => $empresa->id, 'caja_id' => $caja?->id, 'user_id' => $cajera->id,
                'fondo_inicial' => 2000, 'abierto_en' => $fecha, 'estado' => \App\Enums\EstadoArqueoCaja::ABIERTO,
            ]);

            foreach (array_slice($canastas, 0, 3 + ($dia % 4)) as $i => [$lineas, $forma]) {
                $venta = $servicio->registrar(['lineas' => $lineas, 'user_id' => $cajera->id, 'forma_pago' => $forma,
                    'arqueo_caja_id' => $arqueo->id] + ComprobanteVenta::aDatosVenta('B02', $empresa), $empresa);
                $venta->forceFill(['fecha' => $fecha->copy()->addHours(1 + $i * 2), 'created_at' => $fecha->copy()->addHours(1 + $i * 2)])->saveQuietly();
            }

            $esperado = app(ArqueoCajaService::class)->resumen($arqueo)['efectivo_esperado'];
            app(ArqueoCajaService::class)->cerrar($arqueo, $esperado, null, $cajera->id);
            $arqueo->forceFill(['cerrado_en' => $fecha->copy()->setTime(18, 30)])->saveQuietly();
        }

        // Venta grande a la constructora con crédito fiscal (B01), precio de contratista.
        $servicio->registrar(['lineas' => [$l('CON-001', 40), $l('CON-002', 60), $l('CON-004', 500), $l('SRV-003', 1)],
            'user_id' => $cajera->id, 'cliente_id' => $clientes['constructora']->id, 'forma_pago' => FormaPago::TRANSFERENCIA]
            + ComprobanteVenta::aDatosVenta('B01', $empresa), $empresa);

        // Fiado al maestro de obra.
        $servicio->registrar(['lineas' => [$l('CON-001', 10), $l('TOR-003', 5)], 'user_id' => $cajera->id,
            'cliente_id' => $clientes['maestro']->id, 'forma_pago' => FormaPago::EFECTIVO, 'tipo_pago' => TipoPago::CREDITO->value,
            'fecha_limite_pago' => now()->addDays(15)->toDateString()] + ComprobanteVenta::aDatosVenta('B02', $empresa), $empresa);

        // Hoy: caja abierta con dos ventas, una entrada y una salida.
        $arqueos = app(ArqueoCajaService::class);
        $hoy = $arqueos->abrir('3000', $cajera->id, $empresa, $caja);
        foreach (array_slice($canastas, 0, 2) as [$lineas, $forma]) {
            $servicio->registrar(['lineas' => $lineas, 'user_id' => $cajera->id, 'forma_pago' => $forma, 'arqueo_caja_id' => $hoy->id]
                + ComprobanteVenta::aDatosVenta('B02', $empresa), $empresa);
        }
        $arqueos->registrarMovimiento($hoy, $empresa, $cajera, 'entrada', MotivoMovimientoCaja::CAMBIO, '1000', 'Sencillo del banco');
        $arqueos->registrarMovimiento($hoy, $empresa, $cajera, 'salida', MotivoMovimientoCaja::GASTO, '450', 'Almuerzo de los muchachos de carga', $admin);

        // Cotización vigente para halar en caja y un pedido en espera.
        app(CotizacionService::class)->crear([
            'cliente_id' => $clientes['constructora']->id, 'fecha' => now()->toDateString(), 'dias_vigencia' => 15,
            'condiciones_pago' => 'Contado', 'notas' => 'Materiales para la segunda planta. Entrega en obra incluida.',
            'descuento_id' => $descContratista->id,
            'lineas' => collect(['CON-001' => 60, 'CON-003' => 80, 'CON-007' => 24, 'PLO-002' => 15, 'ELE-006' => 1])
                ->map(fn ($q, $c) => ['producto_id' => $p[$c]->id, 'cantidad' => $q, 'precio_unitario' => $p[$c]->precio])->values()->all(),
        ], $vendedor->id, $empresa);

        if (! PedidoVenta::where('empresa_id', $empresa->id)->exists()) {
            app(PedidoVentaService::class)->crear($empresa, $vendedor, 'Doña Carmen', [
                ['producto_id' => $p['PIN-002']->id, 'cantidad' => 2],
                ['producto_id' => $p['PIN-005']->id, 'cantidad' => 1],
            ]);
        }
    }
}
