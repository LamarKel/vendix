<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Enums\Modulo;
use App\Enums\OrigenMovimiento;
use App\Enums\TasaItbis;
use App\Enums\UnidadIngrediente;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Filament\Resources\IngredienteResource\Pages;
use App\Models\MovimientoInventario;
use App\Models\Producto;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Ingredientes: productos con es_insumo. Se compran, se cuentan y se merman en las pantallas de siempre;
 * solo no se venden. Existe con el módulo RESTAURANTE_INGREDIENTES, que enciende el super-admin.
 */
class IngredienteResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = Producto::class;

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedBeaker;

    protected static string|\UnitEnum|null $navigationGroup = 'Restaurante';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Ingredientes';

    protected static ?string $modelLabel = 'Ingrediente';

    protected static ?string $pluralModelLabel = 'Ingredientes';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'ingredientes';

    protected static bool $isGloballySearchable = false;

    public static function modulo(): Modulo
    {
        return Modulo::RESTAURANTE_INGREDIENTES;
    }

    public static function puedeAccederPorPermiso(): bool
    {
        return static::canViewAny() && (bool) Filament::getTenant()?->controlaIngredientes();
    }

    public static function form(Schema $schema): Schema
    {
        $verCosto = fn (): bool => auth()->user()?->can('productos.ver_costo') ?? false;

        return $schema->columns(1)->components([
            Section::make('Ingrediente')->columns(2)->components([
                TextInput::make('nombre')->label('Nombre')->placeholder('Carne molida, Pan de hamburguesa...')->required()->maxLength(255)
                    ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', Filament::getTenant()->id)->where('es_insumo', true))
                    ->validationMessages(['unique' => 'Ya existe un ingrediente con este nombre.']),

                Select::make('unidad_base')->label('Se compra y se cuenta por')
                    ->options(UnidadIngrediente::deInventario())
                    ->default(UnidadIngrediente::UNIDAD->value)->required()->native(false)->selectablePlaceholder(false)
                    ->disabledOn('edit')
                    ->helperText('En la receta puedes usar otra: lo comprado por libra se receta en onzas.'),

                TextInput::make('costo')->label('Costo por unidad')->prefix('RD$')->numeric()->minValue(0)->default(0)->visible($verCosto)
                    ->helperText('Sin ITBIS. Se actualiza con cada compra.'),

                Select::make('tasa_itbis')->label('ITBIS al comprarlo')->native(false)->required()->selectablePlaceholder(false)
                    ->options([TasaItbis::EXENTO->value => 'Exento', TasaItbis::DIECIOCHO->value => '18 %', TasaItbis::DIECISEIS->value => '16 %', TasaItbis::CERO->value => '0 %'])
                    ->default(TasaItbis::EXENTO->value),

                TextInput::make('stock')->label('Existencia de hoy')->numeric()->minValue(0)->default(0)->visibleOn('create')
                    ->helperText('Lo que hay en el negocio ahora.'),

                TextInput::make('stock_minimo')->label('Avisar cuando queden')->numeric()->minValue(0)->default(0),

                Toggle::make('activo')->label('Activo')->default(true),
            ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        $cantidad = fn (Producto $p, mixed $v): string => rtrim(rtrim(number_format((float) $v, 2), '0'), '.').' '
            .(UnidadIngrediente::tryFrom((string) $p->unidad_base) ?? UnidadIngrediente::UNIDAD)->corta();

        return $table
            ->columns([
                TextColumn::make('nombre')->label('Ingrediente')->searchable()->sortable(),
                TextColumn::make('stock')->label('Existencia')->alignEnd()->sortable()
                    ->formatStateUsing(fn (Producto $record, $state): string => $cantidad($record, $state))
                    ->color(fn (Producto $record): ?string => match (true) {
                        (float) $record->stock < 0 => 'danger',
                        (float) $record->stock <= (float) $record->stock_minimo => 'warning',
                        default => null,
                    }),
                TextColumn::make('gastado')->label('Gastado en 7 días')->alignEnd()
                    ->state(fn (Producto $record): string => $cantidad($record, $record->gastado ?? 0)),
                TextColumn::make('costo')->label('Costo')->money('DOP')->alignEnd()
                    ->visible(fn (): bool => auth()->user()?->can('productos.ver_costo') ?? false),
                TextColumn::make('stock_minimo')->label('Avisar en')->alignEnd()->toggleable(isToggledHiddenByDefault: true)
                    ->formatStateUsing(fn (Producto $record, $state): string => $cantidad($record, $state)),
            ])
            ->filters([
                TernaryFilter::make('activo')->label('Activo')->default(true),
                Filter::make('bajos')->label('Por acabarse')->query(fn (Builder $query) => $query->bajoMinimo()),
            ])
            ->recordActions([EditAction::make(), ...ProductoResource::accionesDeExistencia()])
            ->defaultSort('nombre');
    }

    public static function getEloquentQuery(): Builder
    {
        // Vendido menos anulado o devuelto en los últimos 7 días.
        $gastado = MovimientoInventario::withoutGlobalScopes()
            ->selectRaw("COALESCE(SUM(CASE WHEN tipo = 'salida' THEN cantidad ELSE -cantidad END), 0)")
            ->whereColumn('producto_id', 'productos.id')
            ->whereIn('origen', [OrigenMovimiento::VENTA->value, OrigenMovimiento::ANULACION->value, OrigenMovimiento::DEVOLUCION_VENTA->value])
            ->where('created_at', '>=', now()->subDays(7));

        return parent::getEloquentQuery()->where('es_insumo', true)->select('productos.*')->selectSub($gastado, 'gastado');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListIngredientes::route('/'),
            'create' => Pages\CreateIngrediente::route('/create'),
            'edit' => Pages\EditIngrediente::route('/{record}/edit'),
        ];
    }
}
