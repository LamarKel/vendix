<?php

declare(strict_types=1);

namespace App\Enums;

enum TipoComanda: string
{
    case MESA = 'mesa';
    case LLEVAR = 'llevar';
    case DELIVERY = 'delivery';

    public function etiqueta(): string
    {
        return match ($this) {
            self::MESA => 'En mesa',
            self::LLEVAR => 'Para llevar',
            self::DELIVERY => 'Delivery',
        };
    }
}
