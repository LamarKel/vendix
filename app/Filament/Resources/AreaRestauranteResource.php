<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Modulo;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Filament\Resources\AreaRestauranteResource\Pages;
use App\Models\AreaRestaurante;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/** Nombre, orden y estado de cada área. Las mesas se dibujan en Restaurante → Mesas → Editar plano. */
class AreaRestauranteResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = AreaRestaurante::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingStorefront;

    protected static string|\UnitEnum|null $navigationGroup = 'Restaurante';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Áreas';

    protected static ?string $modelLabel = 'Área';

    protected static ?string $pluralModelLabel = 'Áreas';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'areas-restaurante';

    protected static ?string $recordTitleAttribute = 'nombre';

    public static function modulo(): Modulo
    {
        return Modulo::RESTAURANTE;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Área')->columns(3)->components([
                TextInput::make('nombre')
                    ->label('Nombre')
                    ->placeholder('Salón, Terraza, Barra...')
                    ->required()
                    ->maxLength(60)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', Filament::getTenant()->id))
                    ->validationMessages(['unique' => 'Ya existe un área con este nombre.']),

                TextInput::make('orden')
                    ->label('Orden')
                    ->numeric()
                    ->minValue(0)
                    ->maxValue(999)
                    ->default(0)
                    ->required(),

                Toggle::make('activa')->label('Activa')->default(true),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->label('Área')->searchable()->sortable(),
                TextColumn::make('mesas_count')->label('Mesas')->counts(['mesas' => fn ($q) => $q->where('activa', true)]),
                TextColumn::make('orden')->label('Orden')->sortable(),
                IconColumn::make('activa')->label('Activa')->boolean(),
            ])
            ->recordActions([EditAction::make()])
            ->defaultSort('orden');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAreasRestaurante::route('/'),
            'create' => Pages\CreateAreaRestaurante::route('/create'),
            'edit' => Pages\EditAreaRestaurante::route('/{record}/edit'),
        ];
    }
}
