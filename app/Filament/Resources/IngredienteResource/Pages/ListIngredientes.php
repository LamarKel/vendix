<?php

declare(strict_types=1);

namespace App\Filament\Resources\IngredienteResource\Pages;

use App\Filament\Resources\IngredienteResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListIngredientes extends ListRecords
{
    protected static string $resource = IngredienteResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('Nuevo ingrediente')];
    }
}
