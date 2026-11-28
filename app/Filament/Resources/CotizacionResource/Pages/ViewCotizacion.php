<?php

declare(strict_types=1);

namespace App\Filament\Resources\CotizacionResource\Pages;

use App\Filament\Resources\CotizacionResource;
use App\Models\Cotizacion;
use App\Services\CotizacionService;
use App\Support\MensajeError;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use Throwable;

class ViewCotizacion extends ViewRecord
{
    protected static string $resource = CotizacionResource::class;

    protected function getHeaderActions(): array
    {
        $user = auth()->user();

        // La cotización solo cotiza: se imprime y, si el cliente vuelve, la caja la hala por su
        // número o el nombre del cliente (PuntoDeVenta::cargarCotizacion()).
        return [
            Action::make('exportarPdf')
                ->label('Imprimir / PDF')
                ->icon(Heroicon::OutlinedPrinter)
                ->visible(fn () => $user->can('cotizaciones.exportar'))
                ->url(fn (Cotizacion $record) => route('cotizaciones.pdf', $record), shouldOpenInNewTab: true),

            EditAction::make()
                ->color('gray')
                ->visible(fn (Cotizacion $record) => $record->estado->puedeEditar() && ! $record->vencida() && $user->can('cotizaciones.editar')),

            Action::make('duplicar')
                ->label(fn (Cotizacion $record) => $record->vencida() ? 'Volver a cotizar' : 'Duplicar')
                ->icon(Heroicon::OutlinedArrowPath)
                ->color(fn (Cotizacion $record) => $record->vencida() ? 'primary' : 'gray')
                ->visible(fn () => $user->can('cotizaciones.crear'))
                ->requiresConfirmation()
                ->modalHeading('¿Crear una cotización nueva con estos productos?')
                ->modalDescription('Se copian los productos y cantidades con los precios de HOY y una vigencia nueva.')
                ->action(function (Cotizacion $record) {
                    try {
                        $nueva = app(CotizacionService::class)->duplicar($record, Filament::getTenant());
                        session()->put('cotizacion_recien_creada', $nueva->getKey());
                        $this->redirect(CotizacionResource::getUrl('view', ['record' => $nueva]));
                    } catch (Throwable $e) {
                        Notification::make()->title(MensajeError::para($e))->danger()->send();
                    }
                }),

            Action::make('anular')
                ->label('Anular')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (Cotizacion $record) => $record->estado->abierta() && $record->venta_id === null && $user->can('cotizaciones.editar'))
                ->requiresConfirmation()
                ->modalHeading('¿Anular esta cotización?')
                ->modalDescription('Ya no se podrá cargar en caja.')
                ->action(function (Cotizacion $record) {
                    try {
                        app(CotizacionService::class)->anular($record, Filament::getTenant());
                        Notification::make()->title('Cotización anulada.')->success()->send();
                        $this->refreshFormData(['estado']);
                    } catch (Throwable $e) {
                        Notification::make()->title(MensajeError::para($e))->danger()->send();
                    }
                }),
        ];
    }

    public function mount(int|string $record): void
    {
        parent::mount($record);

        // Recién creada: se abre el modal para imprimirla (ver CreateCotizacion).
        if (session()->pull('cotizacion_recien_creada') === $this->getRecord()->getKey()) {
            $this->defaultAction = 'imprimirTrasCrear';
        }
    }

    public function imprimirTrasCrearAction(): Action
    {
        return Action::make('imprimirTrasCrear')
            ->modalHeading(fn () => "Cotización {$this->getRecord()->numero} creada")
            ->modalDescription(fn () => 'Total RD$ '.number_format((float) $this->getRecord()->total, 2).'. ¿Quieres imprimirla o descargar el PDF?')
            ->modalIcon(Heroicon::OutlinedPrinter)
            ->modalIconColor('success')
            ->modalWidth('md')
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Ahora no')
            ->extraModalFooterActions(fn () => [
                Action::make('abrirPdfCotizacion')
                    ->label('Imprimir / PDF')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->url(route('cotizaciones.pdf', $this->getRecord()), shouldOpenInNewTab: true)
                    ->close(),
            ]);
    }
}
