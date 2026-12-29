<?php

declare(strict_types=1);

namespace App\Filament\Resources\AreaComandaResource\Pages;

use App\Filament\Resources\AreaComandaResource;
use Filament\Resources\Pages\CreateRecord;

class CreateAreaComanda extends CreateRecord
{
    protected static string $resource = AreaComandaResource::class;

    protected function afterCreate(): void
    {
        AreaComandaResource::guardarCategorias($this->record, (array) ($this->data['categorias'] ?? []));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
