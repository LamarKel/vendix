<?php

declare(strict_types=1);

namespace App\Filament\Resources\TrabajoImpresionResource\Pages;

use App\Filament\Resources\ImpresoraResource;
use App\Filament\Resources\TrabajoImpresionResource;
use App\Services\Impresion\ColaImpresionService;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;

class ListTrabajosImpresion extends ListRecords
{
    protected static string $resource = TrabajoImpresionResource::class;

    public function mount(): void
    {
        parent::mount();
        // Sin ninguna tablet conectada nadie más los da por vencidos.
        app(ColaImpresionService::class)->vencer(Filament::getTenant()->id);
    }

    protected function getHeaderActions(): array
    {
        return [Action::make('impresoras')->label('Impresoras')->color('gray')->url(ImpresoraResource::getUrl())];
    }
}
