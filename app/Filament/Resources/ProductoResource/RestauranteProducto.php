<?php

declare(strict_types=1);

namespace App\Filament\Resources\ProductoResource;

use App\Enums\UnidadIngrediente;
use App\Filament\Resources\AreaComandaResource;
use App\Models\Producto;
use App\Models\ProductoComponente;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;

/** Pestaña "Restaurante" del producto: extras, lo que trae el combo y la receta. */
final class RestauranteProducto
{
    /** @return array<int, mixed> */
    public static function campos(): array
    {
        return [
            Section::make('Comanda')
                ->description('Un agua o una cerveza no tienen que salir en cocina. Las áreas y sus impresoras se crean en Restaurante, Dónde sale la comanda.')
                ->components([AreaComandaResource::campoSalida('Donde diga su categoría')]),

            Section::make('Extras')
                ->description('Lo que se pregunta al tocar este plato en Mesas. Los grupos se crean en Restaurante, Extras.')
                ->components([
                    Select::make('gruposExtras')
                        ->hiddenLabel()
                        ->placeholder('Sin extras')
                        ->relationship('gruposExtras', 'nombre', modifyQueryUsing: fn (Builder $query) => $query->where('grupos_extras.empresa_id', Filament::getTenant()->id))
                        ->multiple()->preload(),
                ]),

            Section::make('Combo')
                ->description('Si este producto es un combo, pon lo que trae. Se vende con su propio precio y rebaja la existencia de cada artículo.')
                ->components([
                    self::partes('combo', ProductoComponente::COMBO, 'Agregar artículo al combo')
                        ->table([
                            Repeater\TableColumn::make('Artículo')->markAsRequired(),
                            Repeater\TableColumn::make('Tamaño')->width('200px'),
                            Repeater\TableColumn::make('Cantidad')->markAsRequired()->width('130px'),
                        ])
                        ->schema([
                            self::producto(fn (Builder $q, ?Producto $record) => $q->vendibles()->whereDoesntHave('partes', fn (Builder $p) => $p->where('tipo', ProductoComponente::COMBO)), 'componente_presentacion_id'),
                            Select::make('componente_presentacion_id')->hiddenLabel()->placeholder('Normal')->native(false)
                                ->options(fn (Get $get): array => self::tamanos($get('componente_id'))),
                            self::cantidad(),
                        ]),
                ]),

            Section::make('Receta')
                ->description('Ingredientes de una unidad de este plato. Al venderlo salen del inventario; al anular la venta, vuelven.')
                ->visible(fn (): bool => Filament::getTenant()->controlaIngredientes())
                ->components([
                    self::partes('receta', ProductoComponente::RECETA, 'Agregar ingrediente')
                        ->live()
                        ->table([
                            Repeater\TableColumn::make('Ingrediente')->markAsRequired(),
                            Repeater\TableColumn::make('Cantidad')->markAsRequired()->width('130px'),
                            Repeater\TableColumn::make('Unidad')->markAsRequired()->width('170px'),
                            Repeater\TableColumn::make('Para')->width('190px'),
                        ])
                        ->schema([
                            self::producto(fn (Builder $q) => $q->where('activo', true)->where('controla_stock', true), 'unidad'),
                            self::cantidad(),
                            Select::make('unidad')->hiddenLabel()->required()->native(false)->selectablePlaceholder(false)->default(UnidadIngrediente::UNIDAD->value)
                                ->options(fn (Get $get): array => UnidadIngrediente::deReceta(self::buscar($get('componente_id'))?->unidad_base)),
                            Select::make('presentacion_id')->hiddenLabel()->placeholder('Todos los tamaños')->native(false)
                                ->options(fn (?ProductoComponente $record, mixed $livewire): array => self::tamanos($livewire->record?->getKey() ?? null)),
                        ]),
                    TextEntry::make('costo_receta')->label('Costo de la receta')
                        ->visible(fn (): bool => auth()->user()?->can('productos.ver_costo') ?? false)
                        ->state(fn (Get $get): string => self::costo($get('receta') ?? [], $get('precio'))),
                ]),
        ];
    }

    private static function partes(string $relacion, string $tipo, string $agregar): Repeater
    {
        return Repeater::make($relacion)
            ->relationship()
            ->hiddenLabel()
            ->defaultItems(0)
            ->addActionLabel($agregar)
            ->reorderable(false)
            ->mutateRelationshipDataBeforeCreateUsing(fn (array $data): array => [...$data, 'tipo' => $tipo, 'empresa_id' => Filament::getTenant()->id])
            ->columnSpanFull();
    }

    private static function producto(\Closure $filtro, string $dependiente): Select
    {
        return Select::make('componente_id')
            ->hiddenLabel()->required()->searchable()->live()
            ->options(function (mixed $livewire) use ($filtro): array {
                $propio = $livewire->record ?? null;

                return Producto::opcionesSelector($filtro(
                    Producto::query()->where('empresa_id', Filament::getTenant()->id)->when($propio, fn (Builder $q) => $q->whereKeyNot($propio->getKey())),
                    $propio,
                ));
            })
            ->afterStateUpdated(fn (Set $set, mixed $state) => $set($dependiente, $dependiente === 'unidad' ? UnidadIngrediente::sugerida(self::buscar($state)?->unidad_base) : null));
    }

    private static function cantidad(): TextInput
    {
        return TextInput::make('cantidad')->hiddenLabel()->numeric()->required()->minValue(0.001)->maxValue(99999)->default(1);
    }

    private static function buscar(mixed $id): ?Producto
    {
        return filled($id) ? Producto::query()->where('empresa_id', Filament::getTenant()->id)->find($id) : null;
    }

    /** @return array<int, string> tamaños de un producto; vacío si solo tiene uno */
    private static function tamanos(mixed $productoId): array
    {
        $tamanos = self::buscar($productoId)?->presentaciones()->where('activa', true)->orderByDesc('es_base')->orderBy('precio')->pluck('nombre', 'id')->all() ?? [];

        return count($tamanos) > 1 ? $tamanos : [];
    }

    /** Costo de lo escrito para todos los tamaños, y qué parte del precio es. */
    private static function costo(array $filas, mixed $precio): string
    {
        $total = '0';

        foreach ($filas as $f) {
            $producto = self::buscar($f['componente_id'] ?? null);
            $unidad = $f['unidad'] instanceof UnidadIngrediente ? $f['unidad'] : UnidadIngrediente::tryFrom((string) ($f['unidad'] ?? ''));
            $base = UnidadIngrediente::tryFrom((string) $producto?->unidad_base) ?? UnidadIngrediente::UNIDAD;

            if ($producto === null || filled($f['presentacion_id'] ?? null) || ! is_numeric($f['cantidad'] ?? null) || ! $unidad?->convertible($base)) {
                continue;
            }

            $total = bcadd($total, bcmul($unidad->convertir(number_format((float) $f['cantidad'], 3, '.', ''), $base), (string) $producto->costo, 6), 6);
        }

        if (bccomp($total, '0', 2) <= 0) {
            return 'Agrega ingredientes con costo para calcularlo.';
        }

        $texto = 'RD$ '.number_format((float) $total, 2);

        return is_numeric($precio) && (float) $precio > 0
            ? $texto.' ('.number_format((float) $total / (float) $precio * 100, 0).' % del precio de venta)'
            : $texto;
    }
}
