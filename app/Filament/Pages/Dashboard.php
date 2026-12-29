<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Support\PantallaInicial;

/**
 * Escritorio. Es también la dirección a la que llega todo el que entra, así que no niega el acceso:
 * si está apagado para la empresa (Modulo::ESCRITORIO) o es personal de sala, manda a su pantalla.
 */
class Dashboard extends \Filament\Pages\Dashboard
{
    public static function shouldRegisterNavigation(): bool
    {
        return parent::shouldRegisterNavigation() && PantallaInicial::escritorioVisible();
    }

    public function mount(): void
    {
        if ($url = PantallaInicial::alEntrar()) {
            $this->redirect($url);
        }
    }

    public function getWidgets(): array
    {
        return PantallaInicial::escritorioVisible() ? parent::getWidgets() : [];
    }
}
