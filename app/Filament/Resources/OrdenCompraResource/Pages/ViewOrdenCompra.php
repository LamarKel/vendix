<?php

declare(strict_types=1);

namespace App\Filament\Resources\OrdenCompraResource\Pages;

use App\Enums\EstadoOrdenCompra;
use App\Filament\Resources\CompraResource;
use App\Filament\Resources\OrdenCompraResource;
use App\Models\OrdenCompra;
use App\Services\OrdenCompraService;
use App\Support\MensajeError;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Icons\Heroicon;
use RuntimeException;

class ViewOrdenCompra extends ViewRecord
{
    protected static string $resource = OrdenCompraResource::class;

    protected function getHeaderActions(): array
    {
        $user = auth()->user();

        return [
            EditAction::make()
                ->visible(fn (OrdenCompra $record) => $record->estado->puedeEditar() && $user->can('ordenes_compra.editar')),

            // Sin permiso de aprobar: no se manda al proveedor, se pide aprobación.
            Action::make('solicitarAprobacion')
                ->label('Enviar a aprobación')
                ->icon(Heroicon::OutlinedPaperAirplane)
                ->color('warning')
                ->visible(fn (OrdenCompra $record) => $record->estado === EstadoOrdenCompra::BORRADOR && ! $user->can('ordenes_compra.aprobar'))
                ->requiresConfirmation()
                ->modalHeading('¿Enviar a aprobación?')
                ->modalDescription('Un supervisor la revisará, la aprobará y se la mandará al proveedor.')
                ->action(function (OrdenCompra $record) use ($user) {
                    try {
                        app(OrdenCompraService::class)->solicitarAprobacion($record, $user);
                        Notification::make()->title('Orden enviada a aprobación.')->success()->send();
                    } catch (\Throwable $e) {
                        Notification::make()->title(MensajeError::para($e))->danger()->send();
                    }
                }),

            Action::make('aprobar')
                ->label('Aprobar y enviar')
                ->icon(Heroicon::OutlinedCheckCircle)
                ->color('success')
                ->visible(fn (OrdenCompra $record) => in_array($record->estado, [EstadoOrdenCompra::BORRADOR, EstadoOrdenCompra::POR_APROBAR], true)
                    && $user->can('ordenes_compra.aprobar'))
                ->modalHeading('Aprobar y enviar al proveedor')
                ->modalWidth('lg')
                ->schema(fn (OrdenCompra $record) => self::camposCorreo($record, true))
                ->action(function (OrdenCompra $record, array $data, Action $action) use ($user) {
                    try {
                        if ($data['enviar_correo'] ?? false) {
                            self::mandarCorreo($record, $data);
                        }
                        app(OrdenCompraService::class)->aprobar($record, $user);
                    } catch (\Throwable $e) {
                        Notification::make()->title(MensajeError::para($e))->danger()->persistent()->send();
                        $action->halt();

                        return;
                    }
                    Notification::make()
                        ->title(($data['enviar_correo'] ?? false) ? 'Orden aprobada y enviada por correo' : 'Orden aprobada')
                        ->body(($data['enviar_correo'] ?? false) ? 'A: '.$data['para'] : null)
                        ->success()->send();
                }),

            Action::make('reenviarCorreo')
                ->label('Enviar por correo')
                ->icon(Heroicon::OutlinedEnvelope)
                ->color('gray')
                ->visible(fn (OrdenCompra $record) => in_array($record->estado, [EstadoOrdenCompra::ENVIADA, EstadoOrdenCompra::RECEPCION_PARCIAL], true)
                    && $user->can('ordenes_compra.aprobar'))
                ->modalHeading('Enviar la orden por correo')
                ->modalWidth('lg')
                ->schema(fn (OrdenCompra $record) => self::camposCorreo($record, false))
                ->action(function (OrdenCompra $record, array $data, Action $action) {
                    try {
                        self::mandarCorreo($record, $data);
                    } catch (\Throwable $e) {
                        Notification::make()->title(MensajeError::para($e))->danger()->persistent()->send();
                        $action->halt();

                        return;
                    }
                    Notification::make()->title('Correo enviado')->body('A: '.$data['para'])->success()->send();
                }),

            // Recibir mercancía ES registrar la compra: abre el formulario de compra con lo
            // pendiente de la orden. La compra mueve stock, costo, CxP y 606, y anota lo recibido
            // en la orden (ver CompraService / OrdenCompraService::registrarRecepcionDeCompra).
            Action::make('recibirMercancia')
                ->label('Recibir Mercancía')
                ->icon(Heroicon::OutlinedTruck)
                ->color('success')
                ->visible(fn (OrdenCompra $record) => $record->puedeRecibir()
                    && $user->can('ordenes_compra.recibir')
                    && $user->can('compras.crear'))
                ->url(fn (OrdenCompra $record) => CompraResource::getUrl('create', ['orden' => $record->id])),

            Action::make('exportarPdf')
                ->label('PDF')
                ->icon(Heroicon::OutlinedDocumentArrowDown)
                ->color('gray')
                ->visible(fn () => $user->can('ordenes_compra.exportar'))
                ->url(fn (OrdenCompra $record) => route('ordenes-compra.pdf', $record), shouldOpenInNewTab: true),

            Action::make('cancelar')
                ->label('Cancelar Orden')
                ->icon(Heroicon::OutlinedXCircle)
                ->color('danger')
                ->visible(fn (OrdenCompra $record) => $record->estado->puedeCancelar() && $user->can('ordenes_compra.cancelar'))
                ->requiresConfirmation()
                ->modalHeading('¿Cancelar esta orden de compra?')
                ->modalDescription('Esta acción no se puede revertir.')
                ->action(function (OrdenCompra $record) {
                    try {
                        app(OrdenCompraService::class)->cancelar($record);
                        Notification::make()->title('Orden cancelada.')->warning()->send();
                    } catch (RuntimeException $e) {
                        Notification::make()->title(MensajeError::para($e))->danger()->send();
                    }
                }),
        ];
    }

    /** @return array<int, \Filament\Schemas\Components\Component> */
    private static function camposCorreo(OrdenCompra $record, bool $conInterruptor): array
    {
        $empresa = $record->empresa;
        $tieneGmail = \App\Support\CorreoEmpresa::configurado($empresa);
        $visible = fn ($get) => ! $conInterruptor || $get('enviar_correo');

        return array_values(array_filter([
            $conInterruptor ? \Filament\Forms\Components\Toggle::make('enviar_correo')
                ->label('Mandarla por correo al proveedor (con el PDF)')
                ->default(filled($record->proveedor?->email))
                ->live() : null,
            \Filament\Forms\Components\TextInput::make('para')
                ->label('Para')
                ->email()
                ->default($record->proveedor?->email)
                ->required($visible)
                ->visible($visible),
            \Filament\Forms\Components\TextInput::make('copia')
                ->label('Copia (opcional)')
                ->helperText('Separa varios correos con coma.')
                ->visible($visible),
            \Filament\Forms\Components\Textarea::make('mensaje')
                ->label('Mensaje (opcional)')
                ->placeholder('Si lo dejas vacío va un mensaje estándar con el número, la fecha de entrega y el total.')
                ->rows(3)
                ->visible($visible),
            \Filament\Schemas\Components\Text::make($tieneGmail
                    ? 'Sale desde el correo de la empresa: '.$empresa->config()->correo_usuario
                    : 'La empresa no tiene su Gmail configurado (Configuración → Datos de la empresa → Correo).')
                ->color($tieneGmail ? 'gray' : 'warning')
                ->visible($visible),
        ]));
    }

    /** @param  array<string, mixed>  $data */
    private static function mandarCorreo(OrdenCompra $record, array $data): void
    {
        $copia = array_filter(array_map('trim', explode(',', (string) ($data['copia'] ?? ''))));
        foreach ($copia as $c) {
            if (! filter_var($c, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException("El correo de copia «{$c}» no es válido.");
            }
        }

        \App\Support\CorreoEmpresa::enviar($record->empresa, new \App\Mail\OrdenCompraEnviada($record, (string) ($data['mensaje'] ?? '')), [(string) $data['para']], $copia);
        app(OrdenCompraService::class)->marcarEnviadaPorCorreo($record, implode(', ', [$data['para'], ...$copia]));
    }
}
