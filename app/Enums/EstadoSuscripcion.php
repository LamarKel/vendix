<?php

declare(strict_types=1);

namespace App\Enums;

enum EstadoSuscripcion: string
{
    /** Sin fecha de vencimiento: pago único o demo. */
    case SIN_CONTROL = 'sin_control';
    case AL_DIA = 'al_dia';
    case POR_VENCER = 'por_vencer';
    /** Vencida, dentro de los días de gracia: todo funciona, con aviso en rojo. */
    case EN_GRACIA = 'en_gracia';
    /** Vencida y pasada la gracia: solo lectura. */
    case VENCIDA = 'vencida';
    /** Apagada a mano por el super-admin: nadie de la empresa entra. */
    case SUSPENDIDA = 'suspendida';

    public function etiqueta(): string
    {
        return match ($this) {
            self::SIN_CONTROL => 'Sin control',
            self::AL_DIA => 'Al día',
            self::POR_VENCER => 'Por vencer',
            self::EN_GRACIA => 'Vencida (en gracia)',
            self::VENCIDA => 'Vencida (solo lectura)',
            self::SUSPENDIDA => 'Suspendida',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::SIN_CONTROL => 'gray',
            self::AL_DIA => 'success',
            self::POR_VENCER => 'warning',
            self::EN_GRACIA, self::VENCIDA, self::SUSPENDIDA => 'danger',
        };
    }

    /** Cobros que el super-admin tiene que perseguir. */
    public function requiereCobro(): bool
    {
        return in_array($this, [self::POR_VENCER, self::EN_GRACIA, self::VENCIDA, self::SUSPENDIDA], true);
    }
}
