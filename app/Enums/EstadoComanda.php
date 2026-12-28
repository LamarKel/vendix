<?php

declare(strict_types=1);

namespace App\Enums;

enum EstadoComanda: string
{
    case ABIERTA = 'abierta';
    case POR_COBRAR = 'por_cobrar';
    case COBRADA = 'cobrada';
    case CANCELADA = 'cancelada';

    /** @return array<self> Estados en los que la cuenta sigue viva (la mesa está ocupada). */
    public static function vivas(): array
    {
        return [self::ABIERTA, self::POR_COBRAR];
    }

    public function etiqueta(): string
    {
        return match ($this) {
            self::ABIERTA => 'Ocupada',
            self::POR_COBRAR => 'Por cobrar',
            self::COBRADA => 'Cobrada',
            self::CANCELADA => 'Cancelada',
        };
    }
}
