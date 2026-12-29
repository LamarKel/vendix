<?php

declare(strict_types=1);

namespace App\Filament\Resources\AreaComandaResource\Pages;

use App\Filament\Resources\AreaComandaResource;
use Filament\Resources\Pages\EditRecord;

class EditAreaComanda extends EditRecord
{
    protected static string $resource = AreaComandaResource::class;

    protected function afterSave(): void
    {
        AreaComandaResource::guardarCategorias($this->record, (array) ($this->data['categorias'] ?? []));
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
