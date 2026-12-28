<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Modulo;
use App\Enums\UnidadIngrediente;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Filament\Resources\GrupoExtraResource\Pages;
use App\Models\GrupoExtra;
use App\Models\Producto;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Grupos de extras: opciones con precio que se preguntan al pedir un plato. */
class GrupoExtraResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = GrupoExtra::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPlusCircle;

    protected static string|\UnitEnum|null $navigationGroup = 'Restaurante';

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Extras';

    protected static ?string $modelLabel = 'Grupo de extras';

    protected static ?string $pluralModelLabel = 'Extras';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'extras';

    protected static ?string $recordTitleAttribute = 'nombre';

    public static function modulo(): Modulo
    {
        return Modulo::RESTAURANTE;
    }

    public static function form(Schema $schema): Schema
    {
        $conInventario = fn (): bool => Producto::where('empresa_id', Filament::getTenant()->id)->where('controla_stock', true)->exists();

        return $schema->columns(1)->components([
            Section::make('Grupo')->columns(2)->components([
                TextInput::make('nombre')
                    ->label('Nombre')
                    ->placeholder('Extras de hamburguesa, Término de la carne, Elige tu refresco...')
                    ->required()->maxLength(60)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', Filament::getTenant()->id))
                    ->validationMessages(['unique' => 'Ya existe un grupo con este nombre.']),

                Toggle::make('activo')->label('Activo')->default(true),

                TextInput::make('minimo')
                    ->label('Mínimo a elegir')
                    ->helperText('0 si es opcional. Con 1, no se puede pedir el plato sin elegir.')
                    ->integer()->minValue(0)->maxValue(20)->default(0)->required(),

                TextInput::make('maximo')
                    ->label('Máximo a elegir')
                    ->helperText('Vacío si no hay límite.')
                    ->integer()->minValue(fn (Get $get): int => max(1, (int) $get('minimo')))->maxValue(50),

                Select::make('productos')
                    ->label('Platos que lo llevan')
                    ->relationship('productos', 'nombre', modifyQueryUsing: fn (Builder $query) => $query->where('productos.empresa_id', Filament::getTenant()->id)->vendibles())
                    ->multiple()->preload()->columnSpanFull(),
            ]),

            Section::make('Opciones')->components([
                Repeater::make('opciones')
                    ->relationship()
                    ->hiddenLabel()
                    ->orderColumn('orden')
                    ->defaultItems(1)->minItems(1)
                    ->addActionLabel('Agregar opción')
                    ->table([
                        Repeater\TableColumn::make('Opción')->markAsRequired(),
                        Repeater\TableColumn::make('Precio')->markAsRequired()->width('160px'),
                        ...($conInventario() ? [
                            Repeater\TableColumn::make('Rebaja del inventario'),
                            Repeater\TableColumn::make('Cantidad')->width('110px'),
                            Repeater\TableColumn::make('Unidad')->width('150px'),
                        ] : []),
                        Repeater\TableColumn::make('Activa')->width('70px'),
                    ])
                    ->schema([
                        TextInput::make('nombre')->hiddenLabel()->placeholder('Queso extra')->required()->maxLength(60),
                        TextInput::make('precio')->hiddenLabel()->numeric()->prefix('RD$')->minValue(0)->maxValue(999999)->default(0)->required(),
                        ...($conInventario() ? [
                            Select::make('producto_id')->hiddenLabel()->placeholder('Nada')->searchable()->live()
                                ->options(fn (): array => Producto::opcionesSelector(Producto::query()
                                    ->where('empresa_id', Filament::getTenant()->id)->where('activo', true)->where('controla_stock', true)
                                    ->when(! Filament::getTenant()->controlaIngredientes(), fn (Builder $q) => $q->where('es_insumo', false))))
                                ->afterStateUpdated(function (Set $set, mixed $state): void {
                                    $set('cantidad', filled($state) ? 1 : null);
                                    $set('unidad', filled($state) ? UnidadIngrediente::sugerida(self::unidadDe($state)) : null);
                                }),
                            TextInput::make('cantidad')->hiddenLabel()->numeric()->minValue(0.001)->maxValue(99999)
                                ->required(fn (Get $get): bool => filled($get('producto_id')))->disabled(fn (Get $get): bool => blank($get('producto_id'))),
                            Select::make('unidad')->hiddenLabel()->native(false)
                                ->options(fn (Get $get): array => blank($get('producto_id')) ? [] : UnidadIngrediente::deReceta(self::unidadDe($get('producto_id'))))
                                ->required(fn (Get $get): bool => filled($get('producto_id')))->disabled(fn (Get $get): bool => blank($get('producto_id'))),
                        ] : []),
                        Toggle::make('activa')->hiddenLabel()->default(true),
                    ]),
            ]),
        ]);
    }

    private static function unidadDe(mixed $id): ?string
    {
        return Producto::where('empresa_id', Filament::getTenant()->id)->whereKey($id)->value('unidad_base');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->label('Grupo')->searchable()->sortable(),
                TextColumn::make('opciones.nombre')->label('Opciones')->limitList(4)->badge()->color('gray'),
                TextColumn::make('regla')->label('Regla')->state(fn (GrupoExtra $record): string => $record->regla()),
                TextColumn::make('productos_count')->label('Platos')->counts('productos'),
                IconColumn::make('activo')->label('Activo')->boolean(),
            ])
            ->recordActions([EditAction::make()])
            ->defaultSort('nombre');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('opciones');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListGruposExtras::route('/'),
            'create' => Pages\CreateGrupoExtra::route('/create'),
            'edit' => Pages\EditGrupoExtra::route('/{record}/edit'),
        ];
    }
}
