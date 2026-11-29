<?php

declare(strict_types=1);

namespace App\Enums;

enum MotivoMovimientoCaja: string
{
    // Salidas
    case GASTO = 'gasto';
    case PAGO_SUPLIDOR = 'pago_suplidor';
    case RETIRO = 'retiro';
    case DEPOSITO_BANCO = 'deposito_banco';
    // Entradas
    case CAMBIO = 'cambio';
    case FONDO_ADICIONAL = 'fondo_adicional';
    // Delivery (los registra DeliveryService, no se eligen a mano)
    case FONDO_DELIVERY = 'fondo_delivery';
    case LIQUIDACION_DELIVERY = 'liquidacion_delivery';
    // Ambos
    case OTRO = 'otro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::GASTO => 'Gasto del negocio',
            self::PAGO_SUPLIDOR => 'Pago a suplidor',
            self::RETIRO => 'Retiro del dueño',
            self::DEPOSITO_BANCO => 'Depósito al banco',
            self::CAMBIO => 'Cambio / sencillo',
            self::FONDO_ADICIONAL => 'Fondo adicional',
            self::FONDO_DELIVERY => 'Fondo de cambio a delivery',
            self::LIQUIDACION_DELIVERY => 'Liquidación de delivery',
            self::OTRO => 'Otro',
        };
    }

    /** @return array<string, string> */
    public static function opciones(string $tipo): array
    {
        $casos = $tipo === 'entrada'
            ? [self::CAMBIO, self::FONDO_ADICIONAL, self::OTRO]
            : [self::GASTO, self::PAGO_SUPLIDOR, self::RETIRO, self::DEPOSITO_BANCO, self::OTRO];

        return collect($casos)->mapWithKeys(fn (self $m) => [$m->value => $m->etiqueta()])->all();
    }
}
