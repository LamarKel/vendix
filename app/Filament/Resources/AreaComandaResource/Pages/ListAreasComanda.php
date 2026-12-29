<?php

declare(strict_types=1);

namespace App\Filament\Resources\AreaComandaResource\Pages;

use App\Filament\Resources\AreaComandaResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListAreasComanda extends ListRecords
{
    protected static string $resource = AreaComandaResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nueva área')];
    }
}
