<?php

declare(strict_types=1);

namespace App\Enums;

enum EstadoDespacho: string
{
    case PENDIENTE = 'pendiente';
    case PARCIAL = 'parcial';
    case COMPLETO = 'completo';

    public function etiqueta(): string
    {
        return match ($this) {
            self::PENDIENTE => 'Pendiente de entrega',
            self::PARCIAL => 'Entregado en parte',
            self::COMPLETO => 'Entregado completo',
        };
    }
}
