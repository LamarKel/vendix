<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Modulo;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Models\TabletImpresion;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Impresoras → Tablets: las que imprimen con la app de Vendix. */
class TabletImpresionResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = TabletImpresion::class;

    protected static ?string $modelLabel = 'Tablet que imprime';

    protected static ?string $pluralModelLabel = 'Tablets que imprimen';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'tablets-impresion';

    protected static bool $shouldRegisterNavigation = false;

    public static function modulo(): Modulo
    {
        return Modulo::IMPRESORAS;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->label('Tablet')->searchable(),
                TextColumn::make('conexion')->label('Estado')->badge()
                    ->state(fn (TabletImpresion $record): string => match (true) {
                        ! $record->activa => 'Desvinculada',
                        $record->conectada() => 'Conectada',
                        default => 'Sin conexión',
                    })
                    ->color(fn (string $state): string => ['Conectada' => 'success', 'Sin conexión' => 'danger'][$state] ?? 'gray'),
                TextColumn::make('ultimo_contacto_en')->label('Última vez')->dateTime('d/m/Y h:i A')->placeholder('Nunca'),
                TextColumn::make('version')->label('Versión de la app')->placeholder('—'),
            ])
            ->recordActions([
                Action::make('desvincular')->label('Desvincular')->icon('heroicon-o-link-slash')->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Esa tablet deja de imprimir. Para volver a usarla hay que vincularla otra vez desde ella.')
                    ->visible(fn (TabletImpresion $record): bool => $record->activa)
                    ->action(fn (TabletImpresion $record) => $record->update(['activa' => false])),
            ])
            ->defaultSort('id', 'desc')
            ->poll('10s')
            ->emptyStateHeading('Ninguna tablet vinculada')
            ->emptyStateDescription('Instala la app de Vendix en la tablet y vincúlala desde Impresoras.');
    }

    public static function getPages(): array
    {
        return ['index' => TabletImpresionResource\Pages\ListTabletsImpresion::route('/')];
    }
}
