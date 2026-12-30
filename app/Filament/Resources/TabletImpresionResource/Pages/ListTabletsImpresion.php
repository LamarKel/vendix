<?php

declare(strict_types=1);

namespace App\Filament\Resources\TabletImpresionResource\Pages;

use App\Filament\Resources\ImpresoraResource;
use App\Filament\Resources\TabletImpresionResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;

class ListTabletsImpresion extends ListRecords
{
    protected static string $resource = TabletImpresionResource::class;

    protected function getHeaderActions(): array
    {
        return [Action::make('impresoras')->label('Impresoras')->color('gray')->url(ImpresoraResource::getUrl())];
    }
}
