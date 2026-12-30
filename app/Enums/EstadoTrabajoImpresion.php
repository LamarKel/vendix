<?php

declare(strict_types=1);

namespace App\Enums;

enum EstadoTrabajoImpresion: string
{
    case PENDIENTE = 'pendiente';
    case IMPRIMIENDO = 'imprimiendo';
    case IMPRESO = 'impreso';
    case VENCIDO = 'vencido';
    case CANCELADO = 'cancelado';

    public function etiqueta(): string
    {
        return match ($this) {
            self::PENDIENTE => 'En espera',
            self::IMPRIMIENDO => 'Imprimiendo',
            self::IMPRESO => 'Impreso',
            self::VENCIDO => 'No salió',
            self::CANCELADO => 'Cancelado',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::PENDIENTE, self::IMPRIMIENDO => 'warning',
            self::IMPRESO => 'success',
            self::VENCIDO => 'danger',
            self::CANCELADO => 'gray',
        };
    }
}
