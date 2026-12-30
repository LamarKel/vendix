<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\EstadoTrabajoImpresion;
use App\Enums\Modulo;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Models\TrabajoImpresion;
use App\Services\Impresion\ColaImpresionService;
use App\Services\Impresion\GavetaService;
use App\Support\MensajeError;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Throwable;

/** Impresoras → Papeles en cola: lo que mandó la tablet y lo que no salió. */
class TrabajoImpresionResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = TrabajoImpresion::class;

    protected static ?string $modelLabel = 'Papel en cola';

    protected static ?string $pluralModelLabel = 'Papeles en cola';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'papeles-en-cola';

    protected static bool $shouldRegisterNavigation = false;

    public static function modulo(): Modulo
    {
        return Modulo::IMPRESORAS;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['impresora', 'user']);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Hora')->dateTime('d/m/Y h:i:s A')->sortable(),
                TextColumn::make('titulo')->label('Papel')->searchable(),
                TextColumn::make('impresora.nombre')->label('Impresora'),
                TextColumn::make('estado')->label('Estado')->badge()
                    ->formatStateUsing(fn (EstadoTrabajoImpresion $state): string => $state->etiqueta())
                    ->color(fn (EstadoTrabajoImpresion $state): string => $state->color()),
                TextColumn::make('error')->label('Último error')->wrap()->placeholder('—'),
                TextColumn::make('user.name')->label('Lo mandó')->placeholder('—'),
            ])
            ->filters([
                SelectFilter::make('estado')->label('Estado')
                    ->options(collect(EstadoTrabajoImpresion::cases())->mapWithKeys(fn (EstadoTrabajoImpresion $e) => [$e->value => $e->etiqueta()])),
            ])
            ->recordActions([
                Action::make('reimprimir')->label('Reimprimir')->icon('heroicon-o-printer')
                    ->visible(fn (TrabajoImpresion $record): bool => $record->datos !== base64_encode(GavetaService::PULSO) && in_array($record->estado, [EstadoTrabajoImpresion::IMPRESO, EstadoTrabajoImpresion::VENCIDO, EstadoTrabajoImpresion::CANCELADO], true))
                    ->action(function (TrabajoImpresion $record, $livewire): void {
                        try {
                            $r = app(ColaImpresionService::class)->reimprimir($record, auth()->user());
                        } catch (Throwable $e) {
                            Notification::make()->title(MensajeError::para($e))->danger()->send();

                            return;
                        }

                        $livewire->dispatch('imprimir-tablet');
                        $aviso = Notification::make()->title($r['exito'] ? 'Enviado a la impresora' : 'La tablet no está conectada')->body($r['error']);
                        $r['exito'] ? $aviso->success()->send() : $aviso->danger()->send();
                    }),
                Action::make('cancelar')->label('Cancelar')->icon('heroicon-o-x-mark')->color('gray')->requiresConfirmation()
                    ->visible(fn (TrabajoImpresion $record): bool => in_array($record->estado, [EstadoTrabajoImpresion::PENDIENTE, EstadoTrabajoImpresion::IMPRIMIENDO], true))
                    ->action(fn (TrabajoImpresion $record) => app(ColaImpresionService::class)->cancelar($record)),
            ])
            ->defaultSort('id', 'desc')
            ->poll('5s')
            ->emptyStateHeading('Nada en la cola');
    }

    public static function getPages(): array
    {
        return ['index' => TrabajoImpresionResource\Pages\ListTrabajosImpresion::route('/')];
    }
}
