<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Modulo;
use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Mesas;
use Filament\Facades\Filament;

/** A dónde llega cada usuario al entrar y a dónde sale de una pantalla completa (Mesas). */
class PantallaInicial
{
    /** Cajera o mesero de un restaurante: trabaja en Mesas y no administra el local. */
    public static function esPersonalDeSala(): bool
    {
        return Mesas::canAccess() && ! auth()->user()?->can('mesas.administrar');
    }

    public static function escritorioVisible(): bool
    {
        return (Filament::getTenant()?->tieneModulo(Modulo::ESCRITORIO) ?? true) && ! self::esPersonalDeSala();
    }

    /** null = el escritorio. */
    public static function alEntrar(): ?string
    {
        return match (true) {
            self::escritorioVisible() => null,
            Mesas::canAccess() => Mesas::getUrl(),
            default => self::primeraDelMenu(),
        };
    }

    /** null = este usuario no tiene otra pantalla: solo le queda cerrar sesión. */
    public static function alSalirDeMesas(): ?string
    {
        return self::escritorioVisible() ? Dashboard::getUrl() : self::primeraDelMenu();
    }

    private static function primeraDelMenu(): ?string
    {
        return collect(Filament::getNavigation())
            ->flatMap(fn ($grupo) => collect($grupo->getItems()))
            ->map(fn ($item) => $item->getUrl())
            ->first(fn (?string $url) => filled($url) && $url !== Mesas::getUrl());
    }
}
