<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\TipoNotificacion;

/**
 * Catálogo central de permisos granulares por módulo/pantalla. Única fuente de verdad,
 * consumida por: el seeder de roles (database/seeders/RolePermissionSeeder.php), la matriz de
 * RoleResource (agrupa el formulario por módulo) y cualquier Policy/gate que necesite listar
 * permisos válidos. Reemplaza los permisos gruesos anteriores (gestionar_maestros,
 * registrar_ventas, etc.) por uno por pantalla/acción.
 */
class Permisos
{
    /**
     * @return array<string, array<string, string>>
     */
    public static function catalogo(): array
    {
        return [
            'Maestros' => [
                'productos.ver' => 'Ver productos',
                'productos.crear' => 'Crear productos',
                'productos.editar' => 'Editar productos',
                'productos.desactivar' => 'Activar/Desactivar productos',
                'productos.ver_costo' => 'Ver precio de costo de productos',
                'clientes.ver' => 'Ver clientes',
                'clientes.crear' => 'Crear clientes',
                'clientes.editar' => 'Editar clientes',
                'clientes.desactivar' => 'Activar/Desactivar clientes',
                'clientes.saldo_favor' => 'Gestionar saldo a favor (depositar/devolver)',
                'proveedores.ver' => 'Ver proveedores',
                'proveedores.crear' => 'Crear proveedores',
                'proveedores.editar' => 'Editar proveedores',
                'proveedores.desactivar' => 'Activar/Desactivar proveedores',
                'categorias.ver' => 'Ver categorías',
                'categorias.crear' => 'Crear categorías',
                'categorias.editar' => 'Editar categorías',
                'categorias.desactivar' => 'Activar/Desactivar categorías',
                'descuentos.ver' => 'Ver descuentos configurados',
                'descuentos.crear' => 'Crear descuentos',
                'descuentos.editar' => 'Editar descuentos',
                'descuentos.desactivar' => 'Activar/Desactivar descuentos',
                'promociones.ver' => 'Ver promociones',
                'promociones.crear' => 'Crear promociones',
                'promociones.editar' => 'Editar promociones',
                'promociones.desactivar' => 'Activar/Desactivar promociones',
                'listas_precio.ver' => 'Ver listas de precio',
                'listas_precio.crear' => 'Crear listas de precio',
                'listas_precio.editar' => 'Editar listas de precio',
                'listas_precio.desactivar' => 'Activar/Desactivar listas de precio',
            ],
            'Cotizaciones' => [
                'cotizaciones.ver' => 'Ver cotizaciones',
                'cotizaciones.crear' => 'Crear cotizaciones',
                'cotizaciones.editar' => 'Editar cotizaciones',
                'cotizaciones.aprobar' => 'Aprobar cotizaciones',
                'cotizaciones.facturar' => 'Convertir cotización a venta',
                'cotizaciones.exportar' => 'Exportar cotización a PDF',
            ],
            'Ventas' => [
                'pos.acceder' => 'Acceder a Caja (venta rápida)',
                'facturacion.acceder' => 'Acceder a Facturación (comprobantes avanzados)',
                'ventas.ver' => 'Ver ventas',
                'ventas.aplicar_descuento' => 'Aplicar descuentos en POS',
                'ventas.autorizar_descuento' => 'Autorizar descuentos con su PIN (supervisor)',
                'ventas.anular' => 'Anular ventas',
                'ventas.nota_debito' => 'Emitir Notas de Débito',
                'ventas.devolucion' => 'Realizar devoluciones de clientes',
                'ventas.devolucion_autorizar' => 'Autorizar devoluciones por encima del monto límite (supervisor)',
                'ventas.imprimir' => 'Imprimir comprobantes y tickets',
                'gestionar_arqueo_caja' => 'Gestionar arqueo de caja',
                'caja.movimientos' => 'Registrar entradas y salidas de efectivo en su caja',
                'caja.autorizar_salida' => 'Autorizar salidas de efectivo con su PIN (supervisor)',
                'arqueo.cerrar_ajeno' => 'Cerrar cajas de otros cajeros (no solo la propia)',
            ],
            'Restaurante' => [
                'comandas.tomar' => 'Abrir mesas, tomar órdenes y enviarlas a cocina',
                'comandas.cobrar' => 'Cobrar las cuentas de las mesas',
                'comandas.dividir' => 'Dividir la cuenta de una mesa y cobrarla entre varias personas',
                'comandas.anular' => 'Anular platos ya enviados a cocina y cancelar cuentas (supervisor)',
                'mesas.administrar' => 'Crear y editar áreas y mesas',
            ],
            'Delivery' => [
                'delivery.asignar' => 'Facturar ventas como delivery y asignarlas a un motorista',
                'delivery.gestionar' => 'Abrir y cerrar turnos de delivery (fondo de cambio y cuadre del motorista)',
            ],
            'Despachos' => [
                'despachos.ver' => 'Ver mercancía pendiente de entrega y conduces',
                'despachos.despachar' => 'Despachar mercancía y emitir conduces',
            ],
            'Pedidos a caja' => [
                'pedidos.crear' => 'Tomar pedidos y enviarlos a caja (vendedor de piso)',
                'pedidos.ver' => 'Ver pedidos',
                'pedidos.cobrar' => 'Buscar y cobrar pedidos en caja',
                'pedidos.cancelar' => 'Cancelar pedidos pendientes',
            ],
            'Inventario' => [
                'kardex.ver' => 'Ver kardex de movimientos',
                'inventario.ajustar' => 'Ajustar stock',
                'inventario.mermas' => 'Registrar y ver mermas',
                'inventario.mermas_anular' => 'Anular mermas',
                'inventario.ver_localidades' => 'Ver existencia por localidad de su sucursal',
                'inventario.mover' => 'Mover mercancía entre localidades de su sucursal (movimiento interno)',
                'conteos.ver' => 'Ver conteos físicos',
                'conteos.crear' => 'Crear y cancelar conteos físicos',
                'conteos.contar' => 'Contar (los conteos que tiene asignados)',
                'conteos.aprobar' => 'Revisar, pedir reconteo y aprobar conteos (ajusta el inventario)',
                'requisiciones.ver' => 'Ver requisiciones',
                'requisiciones.crear' => 'Crear requisiciones (pedir mercancía)',
                'requisiciones.despachar' => 'Despachar requisiciones desde su localidad',
                'requisiciones.recibir' => 'Recibir requisiciones en su localidad',
                'requisiciones.aprobar' => 'Aprobar o rechazar requisiciones entre sucursales',
            ],
            'Compras' => [
                'compras.ver' => 'Ver compras',
                'compras.crear' => 'Registrar compras',
                'compras.anular' => 'Anular compras',
                'devoluciones.ver' => 'Ver devoluciones a proveedor',
                'devoluciones.crear' => 'Registrar devoluciones a proveedor',
                'ordenes_compra.ver' => 'Ver órdenes de compra',
                'ordenes_compra.crear' => 'Crear órdenes de compra',
                'ordenes_compra.editar' => 'Editar órdenes de compra',
                'ordenes_compra.aprobar' => 'Aprobar órdenes de compra',
                'ordenes_compra.recibir' => 'Registrar recepción de mercancía',
                'ordenes_compra.cancelar' => 'Cancelar órdenes de compra',
                'ordenes_compra.exportar' => 'Exportar OC a PDF',
            ],
            'Cuentas' => [
                'cxc.ver' => 'Ver cuentas por cobrar',
                'cxc.cobrar' => 'Registrar pagos de clientes',
                'cxc.anular' => 'Anular pagos de clientes',
                'cxp.ver' => 'Ver cuentas por pagar',
                'cxp.pagar' => 'Registrar pagos a proveedores',
                'cxp.anular' => 'Anular pagos a proveedores',
            ],
            'Reportes' => [
                'reportes.ver' => 'Ver reportes',
                'reportes.exportar' => 'Exportar reportes (PDF/Excel)',
                'reportes.compras' => 'Ver reporte de compras',
                'reportes.arqueos' => 'Ver reporte de arqueos',
                'reportes.kardex' => 'Ver reporte de kardex',
                'reportes.cxc' => 'Ver reporte de cuentas por cobrar',
                'reportes.cxp' => 'Ver reporte de cuentas por pagar',
                'reportes.margen' => 'Ver reporte de margen por producto',
                'reportes.control' => 'Ver control antirrobo (anulaciones, descuentos, faltantes por persona)',
            ],
            'Configuración' => [
                'empresa.administrar' => 'Administrar datos de la empresa',
                'sucursales.administrar' => 'Administrar sucursales y localidades',
                'facturacion.administrar' => 'Administrar configuración de facturación',
                'secuencias.administrar' => 'Administrar secuencias NCF',
                'impresoras.administrar' => 'Administrar impresoras',
                'cajas.ver' => 'Ver cajas registradoras',
                'cajas.crear' => 'Crear cajas registradoras',
                'cajas.editar' => 'Editar/Activar/Desactivar cajas registradoras',
                'usuarios.gestionar' => 'Gestionar usuarios',
                'roles.gestionar' => 'Gestionar roles y permisos',
                'auditoria.ver' => 'Ver auditoría',
                'ecf.gestionar' => 'Gestionar e-CF (envíos, recepción, estado fiscal)',
            ],
            'Notificaciones' => TipoNotificacion::catalogoPermisos(),
        ];
    }

    /**
     * Todos los nombres de permiso, sin agrupar. Usado para crearlos (seeder) y para el rol
     * Administrador, que siempre los tiene todos.
     *
     * @return array<int, string>
     */
    public static function todos(): array
    {
        return collect(self::catalogo())
            ->flatMap(fn (array $permisos) => array_keys($permisos))
            ->all();
    }

    /**
     * Etiqueta en español de un permiso, para pantallas que muestren su nombre legible
     * (por ejemplo, un listado plano fuera de la matriz agrupada de RoleResource).
     */
    public static function etiqueta(string $permiso): ?string
    {
        foreach (self::catalogo() as $permisos) {
            if (isset($permisos[$permiso])) {
                return $permisos[$permiso];
            }
        }

        return null;
    }
}
