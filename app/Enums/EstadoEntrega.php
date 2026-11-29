<?php

declare(strict_types=1);

namespace App\Enums;

enum EstadoEntrega: string
{
    case PENDIENTE = 'pendiente';
    case EN_CAMINO = 'en_camino';
    case ENTREGADO = 'entregado';
    case DEVUELTO = 'devuelto';

    public function etiqueta(): string
    {
        return match ($this) {
            self::PENDIENTE => 'Pendiente',
            self::EN_CAMINO => 'En camino',
            self::ENTREGADO => 'Entregado',
            self::DEVUELTO => 'Devuelto',
        };
    }

    /** Todavía no se sabe cómo terminó: bloquea el cierre del turno. */
    public function abierta(): bool
    {
        return in_array($this, [self::PENDIENTE, self::EN_CAMINO], true);
    }
}
