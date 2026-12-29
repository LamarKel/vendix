<?php

declare(strict_types=1);

namespace App\Filament\Clusters;

use App\Enums\Modulo;
use Filament\Clusters\Cluster;
use Filament\Facades\Filament;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Support\Icons\Heroicon;

class Reportes extends Cluster
{
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBarSquare;

    protected static ?string $navigationLabel = 'Reportes';

    protected static ?int $navigationSort = 40;

    protected static ?SubNavigationPosition $subNavigationPosition = SubNavigationPosition::Top;

    public static function canAccess(): bool
    {
        return self::moduloEncendido() && (auth()->user()?->can('reportes.ver') ?? false);
    }

    public static function moduloEncendido(): bool
    {
        return Filament::getTenant()?->tieneModulo(Modulo::REPORTES) ?? true;
    }
}
