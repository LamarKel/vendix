<?php

declare(strict_types=1);

namespace App\Enums;

enum EstadoOrdenCompra: string
{
    case BORRADOR          = 'borrador';
    // La hizo alguien sin permiso de aprobar: espera que un aprobador la apruebe y la envíe.
    case POR_APROBAR       = 'por_aprobar';
    case ENVIADA           = 'enviada';
    case RECEPCION_PARCIAL = 'recepcion_parcial';
    case COMPLETADA        = 'completada';
    case CANCELADA         = 'cancelada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::BORRADOR          => 'Borrador',
            self::POR_APROBAR       => 'Por aprobar',
            self::ENVIADA           => 'Enviada',
            self::RECEPCION_PARCIAL => 'Recepción parcial',
            self::COMPLETADA        => 'Completada',
            self::CANCELADA         => 'Cancelada',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::BORRADOR          => 'gray',
            self::POR_APROBAR       => 'warning',
            self::ENVIADA           => 'info',
            self::RECEPCION_PARCIAL => 'warning',
            self::COMPLETADA        => 'success',
            self::CANCELADA         => 'danger',
        };
    }

    public function puedeRecibir(): bool
    {
        return in_array($this, [self::ENVIADA, self::RECEPCION_PARCIAL]);
    }

    public function puedeEditar(): bool
    {
        return in_array($this, [self::BORRADOR, self::POR_APROBAR], true);
    }

    public function puedeCancelar(): bool
    {
        return in_array($this, [self::BORRADOR, self::POR_APROBAR, self::ENVIADA]);
    }
}
