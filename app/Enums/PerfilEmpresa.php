<?php

declare(strict_types=1);

namespace App\Enums;

enum PerfilEmpresa: string
{
    case FACTURACION = 'facturacion';
    case RETAIL = 'retail';
    case RESTAURANTE = 'restaurante';

    public function etiqueta(): string
    {
        return match ($this) {
            self::FACTURACION => 'Facturación',
            self::RETAIL => 'Retail',
            self::RESTAURANTE => 'Restaurante',
        };
    }

    public function descripcion(): string
    {
        return match ($this) {
            self::FACTURACION => 'Facturación general, compras, inventario y cuentas',
            self::RETAIL => 'Punto de venta para ferreterías, minimarkets, colmados y tiendas: inventario, compras, crédito y e-CF',
            self::RESTAURANTE => 'Mesas, comandas a cocina, para llevar y delivery, con caja, inventario y e-CF',
        };
    }

    /** @return array<Modulo> */
    public function modulosPorDefecto(): array
    {
        $base = [
            Modulo::MAESTROS_CLIENTES,
            Modulo::MAESTROS_PROVEEDORES,
            Modulo::MAESTROS_PRODUCTOS,
            Modulo::MAESTROS_CATEGORIAS,
            Modulo::ESCRITORIO,
            Modulo::REPORTES,
            Modulo::VENTAS_LISTADO,
            Modulo::IMPRESORAS,
        ];

        return match ($this) {
            self::FACTURACION, self::RETAIL => [
                ...$base,
                Modulo::VENTAS_POS,
                Modulo::VENTAS_CAJA,
                Modulo::VENTAS_POS_TACTIL,
                Modulo::VENTAS_CAJAS,
                Modulo::MAESTROS_DESCUENTOS,
                Modulo::MAESTROS_PROMOCIONES,
                Modulo::MAESTROS_LISTAS_PRECIO,
                Modulo::COTIZACIONES,
                Modulo::VENTAS_ARQUEO_CAJA,
                Modulo::VENTAS_PEDIDOS,
                Modulo::INVENTARIO_KARDEX,
                Modulo::INVENTARIO_MERMAS,
                Modulo::INVENTARIO_LOCALIDADES,
                Modulo::COMPRAS,
                Modulo::COMPRAS_PEDIDOS,
                Modulo::COMPRAS_STOCK_BAJO,
                Modulo::DEVOLUCIONES,
                Modulo::CUENTAS_POR_COBRAR,
                Modulo::CUENTAS_POR_PAGAR,
                Modulo::ECF_SECUENCIAS,
                Modulo::AUDITORIA,
            ],
            self::RESTAURANTE => [
                // Se cobra desde Mesas: Caja, Facturación y POS táctil nacen apagados.
                // Cajas registradoras sí: el turno de Mesas se abre en una de ellas.
                ...$base,
                Modulo::VENTAS_CAJAS,
                Modulo::RESTAURANTE,
                Modulo::MAESTROS_DESCUENTOS,
                Modulo::MAESTROS_PROMOCIONES,
                Modulo::VENTAS_ARQUEO_CAJA,
                Modulo::VENTAS_DELIVERY,
                Modulo::INVENTARIO_KARDEX,
                Modulo::INVENTARIO_MERMAS,
                Modulo::INVENTARIO_LOCALIDADES,
                Modulo::COMPRAS,
                Modulo::COMPRAS_STOCK_BAJO,
                Modulo::CUENTAS_POR_PAGAR,
                Modulo::ECF_SECUENCIAS,
                Modulo::AUDITORIA,
            ],
        };
    }
}
