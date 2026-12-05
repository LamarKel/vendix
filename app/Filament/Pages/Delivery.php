<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\EstadoEntrega;
use App\Enums\Modulo;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Models\ArqueoCaja;
use App\Models\Empresa;
use App\Models\TurnoDelivery;
use App\Models\User;
use App\Services\ArqueoCajaService;
use App\Services\DeliveryService;
use App\Support\MensajeError;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use UnitEnum;

/**
 * Turnos de delivery: abrir (fondo de cambio sale de la caja), seguir las entregas de cada
 * motorista y cuadrarlo al final (lo contado entra a la caja de quien cierra).
 */
class Delivery extends Page
{
    use RestringidoPorModulo;

    protected string $view = 'filament.pages.delivery';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTruck;

    protected static string|UnitEnum|null $navigationGroup = 'Ventas';

    protected static ?int $navigationSort = 8;

    protected static ?string $navigationLabel = 'Delivery';

    protected static ?string $title = 'Delivery';

    protected static ?string $slug = 'delivery';

    public static function modulo(): Modulo
    {
        return Modulo::VENTAS_DELIVERY;
    }

    public static function puedeAccederPorPermiso(): bool
    {
        $u = auth()->user();

        return (bool) ($u?->can('delivery.gestionar') || $u?->can('delivery.asignar'));
    }

    private function empresa(): Empresa
    {
        return Filament::getTenant();
    }

    private function arqueo(): ?ArqueoCaja
    {
        return app(ArqueoCajaService::class)->arqueoAbiertoDe((int) auth()->id(), $this->empresa());
    }

    /** @return Collection<int, TurnoDelivery> */
    public function turnosAbiertos(): Collection
    {
        return TurnoDelivery::query()
            ->where('empresa_id', $this->empresa()->id)
            ->where('estado', 'abierto')
            ->with(['motorista:id,name', 'entregas' => fn ($q) => $q->latest('id'), 'entregas.venta'])
            ->orderBy('abierto_en')
            ->get();
    }

    /** @return Collection<int, TurnoDelivery> */
    public function turnosCerrados(): Collection
    {
        return TurnoDelivery::query()
            ->where('empresa_id', $this->empresa()->id)
            ->where('estado', 'cerrado')
            ->with(['motorista:id,name', 'cerradoPor:id,name'])
            ->withCount(['entregas as entregadas_count' => fn ($q) => $q->where('estado', EstadoEntrega::ENTREGADO->value)])
            ->latest('cerrado_en')
            ->limit(15)
            ->get();
    }

    /** @return array<string, mixed> */
    public function resumenDe(TurnoDelivery $turno): array
    {
        return app(DeliveryService::class)->resumen($turno);
    }

    public function puedeGestionar(): bool
    {
        return (bool) auth()->user()?->can('delivery.gestionar');
    }

    public function marcar(int $entregaId, string $estado): void
    {
        try {
            app(DeliveryService::class)->cambiarEstado($this->empresa(), $entregaId, EstadoEntrega::from($estado), auth()->user());
        } catch (\Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();
        }
    }

    public function abrirTurnoAction(): Action
    {
        return Action::make('abrirTurno')
            ->label('Abrir delivery')
            ->icon(Heroicon::OutlinedPlay)
            ->visible(fn () => $this->puedeGestionar())
            ->modalHeading('Abrir delivery a un motorista')
            ->modalDescription('El fondo de cambio sale de tu caja y el motorista lo devuelve al cuadrar.')
            ->modalWidth('md')
            ->modalSubmitActionLabel('Abrir')
            ->schema([
                Select::make('motorista_id')
                    ->label('Motorista')
                    ->options(fn () => User::query()
                        ->where('empresa_id', $this->empresa()->id)
                        ->where('activo', true)
                        ->where('es_motorista', true)
                        ->whereNotIn('id', TurnoDelivery::where('empresa_id', $this->empresa()->id)->where('estado', 'abierto')->select('motorista_id'))
                        ->orderBy('name')
                        ->pluck('name', 'id'))
                    ->helperText('Se marcan en Usuarios → "Es motorista".')
                    ->required(),
                TextInput::make('fondo')
                    ->label('Fondo de cambio (menudo)')
                    ->prefix('RD$')
                    ->numeric()
                    ->minValue(0)
                    ->default(1000)
                    ->required(),
            ])
            ->action(function (array $data, Action $action) {
                $arqueo = $this->arqueo();
                if ($arqueo === null) {
                    Notification::make()->title('Abre tu caja primero: el fondo sale de ella.')->danger()->send();
                    $action->halt();

                    return;
                }

                try {
                    $turno = app(DeliveryService::class)->abrirTurno($this->empresa(), $arqueo, auth()->user(), (int) $data['motorista_id'], (string) $data['fondo']);
                } catch (\Throwable $e) {
                    Notification::make()->title(MensajeError::para($e))->danger()->send();
                    $action->halt();

                    return;
                }

                Notification::make()->title('Delivery abierto para '.$turno->motorista?->name)->success()->send();
            });
    }

    public function rindeCadaEntrega(): bool
    {
        return (bool) $this->empresa()->config()->delivery_rendir_cada_entrega;
    }

    public function efectivoDeEntrega(\App\Models\EntregaDelivery $entrega): string
    {
        return app(DeliveryService::class)->efectivoDeEntrega($entrega);
    }

    /** El motorista vuelve y entrega el efectivo de una entrega: entra a la caja de quien lo recibe. */
    public function rendirEntregaAction(): Action
    {
        return Action::make('rendirEntrega')
            ->label('Recibir dinero')
            ->icon(Heroicon::OutlinedBanknotes)
            ->color('success')
            ->size('sm')
            ->modalHeading('Recibir dinero del motorista')
            ->modalDescription(function (array $arguments) {
                $e = \App\Models\EntregaDelivery::where('empresa_id', $this->empresa()->id)->with('venta')->find($arguments['entrega'] ?? 0);

                return $e ? 'Debe entregar RD$ '.number_format((float) $this->efectivoDeEntrega($e), 2).' (lo cobrado menos el vuelto que llevó). Entra a tu caja.' : null;
            })
            ->modalWidth('sm')
            ->modalSubmitActionLabel('Recibir')
            ->fillForm(function (array $arguments) {
                $e = \App\Models\EntregaDelivery::where('empresa_id', $this->empresa()->id)->with('venta')->find($arguments['entrega'] ?? 0);

                return ['contado' => $e ? $this->efectivoDeEntrega($e) : null];
            })
            ->schema([
                TextInput::make('contado')->label('Efectivo que entregó')->prefix('RD$')->numeric()->minValue(0)->required(),
            ])
            ->action(function (array $data, array $arguments, Action $action) {
                $arqueo = $this->arqueo();
                if ($arqueo === null) {
                    Notification::make()->title('Abre tu caja primero: el dinero del motorista entra a ella.')->danger()->send();
                    $action->halt();

                    return;
                }

                try {
                    $e = app(DeliveryService::class)->rendirEntrega($this->empresa(), (int) ($arguments['entrega'] ?? 0), $arqueo, auth()->user(), (string) $data['contado']);
                } catch (\Throwable $ex) {
                    Notification::make()->title(MensajeError::para($ex))->danger()->send();
                    $action->halt();

                    return;
                }

                $dif = (float) $e->rendido_diferencia;
                Notification::make()->title('Dinero recibido')
                    ->body($dif == 0.0 ? 'Cuadró exacto.' : ($dif > 0 ? 'Sobrante: RD$ '.number_format($dif, 2) : 'Faltante: RD$ '.number_format(abs($dif), 2)))
                    ->{$dif < 0 ? 'danger' : 'success'}()->send();
            });
    }

    public function cerrarTurnoAction(): Action
    {
        return Action::make('cerrarTurno')
            ->label('Cuadrar y cerrar')
            ->icon(Heroicon::OutlinedCalculator)
            ->color('success')
            ->size('sm')
            ->visible(fn () => $this->puedeGestionar())
            ->modalHeading(fn (array $arguments) => 'Cuadre de '.(TurnoDelivery::where('empresa_id', $this->empresa()->id)->find($arguments['turno'] ?? 0)?->motorista?->name ?? 'motorista'))
            ->modalDescription(function (array $arguments) {
                $turno = TurnoDelivery::where('empresa_id', $this->empresa()->id)->find($arguments['turno'] ?? 0);
                if ($turno === null) {
                    return null;
                }
                $r = $this->resumenDe($turno);

                return 'Fondo RD$ '.number_format((float) $r['fondo'], 2)
                    .' + efectivo sin entregar RD$ '.number_format((float) $r['efectivo_cobrado'], 2)
                    .' = debe entregar RD$ '.number_format((float) $r['esperado'], 2)
                    .($r['abiertas'] > 0 ? " · Quedan {$r['abiertas']} entrega(s) sin terminar." : '');
            })
            ->modalWidth('md')
            ->modalSubmitActionLabel('Cerrar delivery')
            ->schema([
                TextInput::make('contado')
                    ->label('Efectivo que entregó (contado)')
                    ->prefix('RD$')
                    ->numeric()
                    ->minValue(0)
                    ->required(),
                Textarea::make('notas')->label('Notas')->rows(2),
            ])
            ->action(function (array $data, array $arguments, Action $action) {
                $arqueo = $this->arqueo();
                if ($arqueo === null) {
                    Notification::make()->title('Abre tu caja primero: el dinero del motorista entra a ella.')->danger()->send();
                    $action->halt();

                    return;
                }

                try {
                    $turno = app(DeliveryService::class)->cerrarTurno(
                        $this->empresa(), (int) ($arguments['turno'] ?? 0), $arqueo, auth()->user(),
                        (string) $data['contado'], null, (string) ($data['notas'] ?? ''),
                    );
                } catch (\Throwable $e) {
                    Notification::make()->title(MensajeError::para($e))->danger()->send();
                    $action->halt();

                    return;
                }

                $this->js('window.open('.json_encode(\App\Support\DocumentoImprimible::url('delivery', $turno)).', "_blank")');
                $dif = (float) $turno->diferencia;
                Notification::make()
                    ->title('Delivery cerrado')
                    ->body($dif == 0.0 ? 'Cuadró exacto.' : ($dif > 0 ? 'Sobrante: RD$ '.number_format($dif, 2) : 'Faltante: RD$ '.number_format(abs($dif), 2)))
                    ->{$dif < 0 ? 'danger' : 'success'}()
                    ->persistent()
                    ->send();
            });
    }
}
