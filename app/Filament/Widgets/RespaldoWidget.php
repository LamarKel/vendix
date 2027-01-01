<?php

declare(strict_types=1);

namespace App\Filament\Widgets;

use App\Services\RespaldoNubeService;
use Filament\Widgets\Widget;

/** Solo para el super-admin y solo cuando hay un problema: el respaldo no está saliendo del servidor. */
class RespaldoWidget extends Widget
{
    protected static ?int $sort = -10;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.respaldo';

    public static function canView(): bool
    {
        return (bool) auth()->user()?->es_super_admin && app(RespaldoNubeService::class)->alerta() !== null;
    }

    public function getAlerta(): ?string
    {
        return app(RespaldoNubeService::class)->alerta();
    }
}
