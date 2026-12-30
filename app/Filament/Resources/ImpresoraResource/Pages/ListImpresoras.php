<?php

namespace App\Filament\Resources\ImpresoraResource\Pages;

use App\Filament\Resources\ImpresoraResource;
use App\Filament\Resources\TabletImpresionResource;
use App\Filament\Resources\TrabajoImpresionResource;
use App\Models\TabletImpresion;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Livewire\Attributes\Locked;

class ListImpresoras extends ListRecords
{
    protected static string $resource = ImpresoraResource::class;

    /** Abierta dentro de la app de la tablet, que agrega «VendixApp/1.0» a su user agent. */
    #[Locked]
    public bool $enLaApp = false;

    public function mount(): void
    {
        parent::mount();
        $this->enLaApp = str_contains((string) request()->userAgent(), 'VendixApp/');
    }

    protected function getHeaderActions(): array
    {
        return [
            // Solo dentro de la app de la tablet: es ella la que guarda la llave.
            Action::make('vincularTablet')
                ->label('Imprimir con esta tablet')
                ->icon('heroicon-o-device-tablet')
                ->visible(fn (): bool => $this->enLaApp && (auth()->user()?->can('impresoras.administrar') ?? false))
                ->schema([TextInput::make('nombre')->label('Nombre de esta tablet')->default('Tablet de caja')->required()->maxLength(100)])
                ->modalDescription('Desde ahora los papeles de tu negocio salen por esta tablet, sin diálogo. Si otra ya lo hacía, desvincúlala en «Tablets que imprimen».')
                ->modalSubmitActionLabel('Vincular')
                ->action(function (array $data): void {
                    [, $token] = TabletImpresion::vincular(Filament::getTenant(), $data['nombre']);
                    $this->dispatch('vincular-tablet', token: $token);
                    Notification::make()->title('Tablet vinculada')->body('Usa «Probar impresión» en tu impresora para confirmar.')->success()->send();
                }),
            ActionGroup::make([
                Action::make('cola')->label('Papeles en cola')->icon('heroicon-o-queue-list')->url(TrabajoImpresionResource::getUrl()),
                Action::make('tablets')->label('Tablets que imprimen')->icon('heroicon-o-device-tablet')->url(TabletImpresionResource::getUrl()),
                Action::make('app')->label('Descargar la app para la tablet')->icon('heroicon-o-arrow-down-tray')
                    ->url(route('app.tablet'))->visible(fn (): bool => ! $this->enLaApp),
            ])->label('App de la tablet')->icon('heroicon-o-device-tablet')->button()->color('gray'),
            CreateAction::make(),
        ];
    }
}
