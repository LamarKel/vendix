<?php

declare(strict_types=1);

namespace App\Enums;

enum EstadoCotizacion: string
{
    case VIGENTE   = 'vigente';
    case ANULADA   = 'anulada';
    // Estados del flujo anterior (enviar/aprobar): se conservan para cotizaciones viejas.
    case BORRADOR  = 'borrador';
    case ENVIADA   = 'enviada';
    case APROBADA  = 'aprobada';
    case RECHAZADA = 'rechazada';
    case VENCIDA   = 'vencida';
    case FACTURADA = 'facturada';

    public function etiqueta(): string
    {
        return match ($this) {
            self::VIGENTE   => 'Vigente',
            self::ANULADA   => 'Anulada',
            self::BORRADOR  => 'Borrador',
            self::ENVIADA   => 'Enviada',
            self::APROBADA  => 'Aprobada',
            self::RECHAZADA => 'Rechazada',
            self::VENCIDA   => 'Vencida',
            self::FACTURADA => 'Facturada',
        };
    }

    public function color(): string
    {
        return match ($this) {
            self::VIGENTE   => 'success',
            self::ANULADA   => 'gray',
            self::BORRADOR  => 'gray',
            self::ENVIADA   => 'info',
            self::APROBADA  => 'success',
            self::RECHAZADA => 'danger',
            self::VENCIDA   => 'warning',
            self::FACTURADA => 'primary',
        };
    }

    public function puedeEditar(): bool
    {
        return in_array($this, [self::VIGENTE, self::BORRADOR], true);
    }

    /** Puede cargarse en caja (si además no venció): todavía no se facturó ni se anuló. */
    public function abierta(): bool
    {
        return in_array($this, [self::VIGENTE, self::BORRADOR, self::ENVIADA, self::APROBADA], true);
    }
}
