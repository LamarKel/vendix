<?php

declare(strict_types=1);

namespace App\Filament\Resources\GrupoExtraResource\Pages;

use App\Filament\Resources\GrupoExtraResource;
use Filament\Resources\Pages\EditRecord;

class EditGrupoExtra extends EditRecord
{
    protected static string $resource = GrupoExtraResource::class;

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
