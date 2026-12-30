<?php

declare(strict_types=1);

namespace App\Filament\Concerns;

use App\Enums\MotivoMovimientoCaja;
use App\Services\ArqueoCajaService;
use App\Services\AutorizacionSupervisorService;
use App\Services\Impresion\GavetaService;
use App\Support\MensajeError;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\ToggleButtons;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/** Entrada o salida de efectivo del turno. La pantalla que lo usa tiene arqueoAbierto() y empresa(). */
trait RegistraMovimientosDeCaja
{
    public function movimientoCajaAction(): Action
    {
        return Action::make('movimientoCaja')
            ->label('Efectivo')
            ->tooltip('Entrada o salida de efectivo')
            ->size('sm')
            ->color('gray')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('gray')
            ->visible(fn () => $this->arqueoAbierto() !== null && (bool) auth()->user()?->can('caja.movimientos'))
            ->modalHeading('Entrada o salida de efectivo')
            ->modalDescription(fn () => 'Debería haber en la caja: RD$ '.number_format((float) app(ArqueoCajaService::class)->resumen($this->arqueoAbierto())['efectivo_esperado'], 2))
            ->modalWidth('lg')
            ->modalSubmitActionLabel('Registrar')
            ->schema([
                ToggleButtons::make('tipo')
                    ->label('Tipo')
                    ->options(['salida' => 'Sale dinero', 'entrada' => 'Entra dinero'])
                    ->colors(['salida' => 'danger', 'entrada' => 'success'])
                    ->icons(['salida' => Heroicon::OutlinedArrowUpCircle, 'entrada' => Heroicon::OutlinedArrowDownCircle])
                    ->default('salida')
                    ->inline()
                    ->live()
                    ->afterStateUpdated(fn (callable $set) => $set('motivo', null))
                    ->required(),
                Select::make('motivo')
                    ->label('Motivo')
                    ->options(fn (callable $get) => MotivoMovimientoCaja::opciones($get('tipo') ?? 'salida'))
                    ->required(),
                TextInput::make('monto')
                    ->label('Monto')
                    ->prefix('RD$')
                    ->numeric()
                    ->minValue(0.01)
                    ->maxValue(9999999)
                    ->required(),
                TextInput::make('concepto')
                    ->label('Concepto')
                    ->placeholder('Ej.: Pago de agua al camión, factura #123')
                    ->maxLength(255)
                    ->required(),
                TextInput::make('pin')
                    ->label('PIN del supervisor')
                    ->password()
                    ->revealable(false)
                    ->extraInputAttributes(['inputmode' => 'numeric', 'autocomplete' => 'off'])
                    ->visible(fn (callable $get) => $get('tipo') === 'salida' && ! auth()->user()?->can('caja.autorizar_salida'))
                    ->required(fn (callable $get) => $get('tipo') === 'salida' && ! auth()->user()?->can('caja.autorizar_salida')),
            ])
            ->action(function (array $data, Action $action) {
                $usuario = auth()->user();

                try {
                    $autorizador = null;
                    if ($data['tipo'] === 'salida' && ! $usuario->can('caja.autorizar_salida')) {
                        $autorizador = app(AutorizacionSupervisorService::class)
                            ->autorizar($this->empresa(), $usuario, (string) ($data['pin'] ?? ''), 'caja.autorizar_salida');
                    }

                    $mov = app(ArqueoCajaService::class)->registrarMovimiento(
                        $this->arqueoAbierto(),
                        $this->empresa(),
                        $usuario,
                        $data['tipo'],
                        MotivoMovimientoCaja::from($data['motivo']),
                        (string) $data['monto'],
                        (string) $data['concepto'],
                        $autorizador,
                    );
                } catch (\Throwable $e) {
                    Notification::make()->title(MensajeError::para($e))->danger()->send();
                    $action->halt();

                    return;
                }

                $this->pulsarGaveta();
                Notification::make()
                    ->title(($mov->esSalida() ? 'Salida' : 'Entrada').' de RD$ '.number_format((float) $mov->monto, 2).' registrada')
                    ->body($mov->motivo->etiqueta().' · '.$mov->concepto)
                    ->success()
                    ->send();
            });
    }

    public function tieneGaveta(): bool
    {
        return app(GavetaService::class)->impresora(auth()->user()) !== null;
    }

    protected function pulsarGaveta(): void
    {
        $evento = app(GavetaService::class)->abrir(auth()->user());

        if ($evento !== null) {
            $this->dispatch($evento[0], ...$evento[1]);
        }
    }
}
