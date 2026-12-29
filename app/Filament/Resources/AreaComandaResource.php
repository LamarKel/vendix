<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Modulo;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Filament\Resources\AreaComandaResource\Pages;
use App\Models\AreaComanda;
use App\Models\Categoria;
use App\Models\Impresora;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** Áreas donde sale la comanda (Cocina, Barra...), con su impresora y las categorías que van ahí. */
class AreaComandaResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = AreaComanda::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPrinter;

    protected static string|\UnitEnum|null $navigationGroup = 'Restaurante';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Dónde sale la comanda';

    protected static ?string $modelLabel = 'Área de comanda';

    protected static ?string $pluralModelLabel = 'Dónde sale la comanda';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'areas-comanda';

    protected static ?string $recordTitleAttribute = 'nombre';

    public static function modulo(): Modulo
    {
        return Modulo::RESTAURANTE;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Área')
                ->description('Cada área saca su propio papel, solo con lo suyo. Lo que no tenga área sale por la impresora de cocina, como siempre.')
                ->columns(2)
                ->components([
                    TextInput::make('nombre')
                        ->label('Nombre')
                        ->placeholder('Barra, Cocina, Postres...')
                        ->required()->maxLength(30)
                        ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', Filament::getTenant()->id))
                        ->validationMessages(['unique' => 'Ya existe un área con este nombre.']),

                    Select::make('impresora_id')
                        ->label('Impresora')
                        ->placeholder('La misma de la cocina')
                        ->helperText('Con una sola impresora déjalo así: salen papeles separados. Las impresoras se crean en Configuración, Impresoras.')
                        ->options(fn (): array => Impresora::query()->where('empresa_id', Filament::getTenant()->id)->activas()->orderBy('nombre')->pluck('nombre', 'id')->all())
                        ->native(false),

                    // Se guarda en categorias.area_comanda_id (ver guardarCategorias()).
                    Select::make('categorias')
                        ->label('Categorías que salen aquí')
                        ->helperText('Un producto puede salir en otro lado: se cambia en el producto, pestaña Restaurante.')
                        ->options(fn (): array => Categoria::query()->where('empresa_id', Filament::getTenant()->id)->orderBy('nombre')->pluck('nombre', 'id')->all())
                        ->afterStateHydrated(fn (Select $component, ?AreaComanda $record) => $component->state($record?->categorias()->pluck('id')->all() ?? []))
                        ->dehydrated(false)
                        ->multiple()->columnSpanFull(),

                    Toggle::make('activa')->label('Activa')->default(true)
                        ->helperText('Apagada, lo suyo vuelve a salir en cocina.'),
                ]),
        ]);
    }

    /** @param array<int, mixed> $ids vienen del formulario */
    public static function guardarCategorias(AreaComanda $area, array $ids): void
    {
        $deLaEmpresa = fn () => Categoria::query()->where('empresa_id', $area->empresa_id);
        $deLaEmpresa()->where('area_comanda_id', $area->id)->whereNotIn('id', $ids)->get()->each->update(['area_comanda_id' => null]);
        $deLaEmpresa()->whereIn('id', $ids)->get()->each->update(['area_comanda_id' => $area->id, 'sin_comanda' => false]);
    }

    /** Campo para la categoría y el producto: en qué área sale. $vacio dice qué pasa si no se elige. */
    public static function campoSalida(string $vacio): Select
    {
        return Select::make('salida_comanda')
            ->label('Dónde sale en la comanda')
            ->placeholder($vacio)
            ->options(fn (): array => AreaComanda::query()->where('empresa_id', Filament::getTenant()->id)->where('activa', true)->orderBy('nombre')->pluck('nombre', 'id')->all()
                + ['ninguna' => 'No sale en comanda (la entrega el mesero)'])
            ->afterStateHydrated(fn (Select $component, $record) => $component->state($record?->salida_comanda))
            ->visible(fn (): bool => Filament::getTenant()->tieneModulo(Modulo::RESTAURANTE))
            ->native(false);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')->label('Área')->searchable()->sortable(),
                TextColumn::make('impresora.nombre')->label('Impresora')->placeholder('La misma de la cocina'),
                TextColumn::make('categorias.nombre')->label('Categorías')->limitList(4)->badge()->color('gray')->placeholder('—'),
                TextColumn::make('productos_count')->label('Productos aparte')->counts('productos'),
                IconColumn::make('activa')->label('Activa')->boolean(),
            ])
            ->emptyStateHeading('Todo sale en cocina')
            ->emptyStateDescription('Crea un área, por ejemplo Barra, para que las bebidas salgan aparte.')
            ->recordActions([EditAction::make()])
            ->defaultSort('nombre');
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['impresora', 'categorias']);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAreasComanda::route('/'),
            'create' => Pages\CreateAreaComanda::route('/create'),
            'edit' => Pages\EditAreaComanda::route('/{record}/edit'),
        ];
    }
}
