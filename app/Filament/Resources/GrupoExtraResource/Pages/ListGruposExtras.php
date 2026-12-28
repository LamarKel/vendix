<?php

declare(strict_types=1);

namespace App\Filament\Resources\GrupoExtraResource\Pages;

use App\Filament\Resources\GrupoExtraResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListGruposExtras extends ListRecords
{
    protected static string $resource = GrupoExtraResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nuevo grupo')];
    }
}
