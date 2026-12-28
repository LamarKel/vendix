<?php

declare(strict_types=1);

namespace App\Filament\Resources\IngredienteResource\Pages;

use App\Filament\Resources\IngredienteResource;
use Filament\Resources\Pages\EditRecord;

class EditIngrediente extends EditRecord
{
    protected static string $resource = IngredienteResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
