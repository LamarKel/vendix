<?php

namespace App\Filament\Resources;

use App\Enums\MetodoCosto;
use App\Enums\Modulo;
use App\Enums\OrigenMovimiento;
use App\Enums\TasaItbis;
use App\Enums\TipoMovimiento;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Exceptions\StockInsuficienteException;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Filament\Resources\ProductoResource\Pages;
use App\Filament\Resources\ProductoResource\RestauranteProducto;
use App\Models\Categoria;
use App\Models\Producto;
use App\Services\CostoPrecioService;
use App\Services\InventarioService;
use App\Services\LocalidadService;
use App\Services\RequisicionService;
use App\Support\ExistenciaVisible;
use App\Support\MensajeError;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class ProductoResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = Producto::class;

    public static function modulo(): Modulo
    {
        return Modulo::MAESTROS_PRODUCTOS;
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationLabel = 'Productos';

    protected static ?string $modelLabel = 'Producto';

    protected static ?string $pluralModelLabel = 'Productos';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static string|\UnitEnum|null $navigationGroup = 'Inventario';

    protected static ?int $navigationSort = 1;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                // Pestañas en vez de tarjetas: una cosa a la vez y la pantalla no se alarga.
                Tabs::make('producto')
                    ->columnSpanFull()
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('General')
                            ->icon('heroicon-o-identification')
                            ->columns(2)
                            ->components([
                                TextInput::make('codigo')
                                    ->label('Código')
                                    ->required()
                                    ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', Filament::getTenant()->id))
                                    ->validationMessages(['unique' => 'Ya existe un producto con este código.'])
                                    ->maxLength(50),

                                TextInput::make('codigo_barra')
                                    ->label('Código de barras')
                                    ->helperText('Escanea o escribe el código de barras.')
                                    ->unique(ignoreRecord: true, modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', Filament::getTenant()->id))
                                    ->validationMessages(['unique' => 'Ya existe un producto con este código de barras.'])
                                    ->maxLength(50),

                                TextInput::make('nombre')
                                    ->label('Nombre')
                                    ->required()
                                    ->maxLength(255),

                                Select::make('tipo')
                                    ->label('Tipo')
                                    ->options([
                                        TipoProducto::PRODUCTO->value => 'Producto',
                                        TipoProducto::SERVICIO->value => 'Servicio',
                                    ])
                                    ->required()
                                    ->default(TipoProducto::PRODUCTO->value),

                                Select::make('tipo_venta')
                                    ->label('Tipo de venta')
                                    ->options([
                                        TipoVenta::CONTABLE->value => TipoVenta::CONTABLE->etiqueta(),
                                        TipoVenta::PESADO->value => TipoVenta::PESADO->etiqueta(),
                                    ])
                                    ->required()
                                    ->default(TipoVenta::CONTABLE->value)
                                    ->live()
                                    ->afterStateUpdated(function (Get $get, callable $set, ?string $state): void {
                                        if ($state === TipoVenta::PESADO->value) {
                                            $set('unidad_base', $get('unidad_base') === 'unidad' ? 'libra' : $get('unidad_base'));

                                            return;
                                        }

                                        $set('unidad_base', 'unidad');
                                        $set('precio_por_peso', null);
                                    }),

                                Select::make('unidad_base')
                                    ->label('Unidad de peso')
                                    ->options([
                                        'libra' => 'Libra (lb)',
                                        'kilogramo' => 'Kilogramo (kg)',
                                    ])
                                    ->required()
                                    ->default('libra')
                                    ->visible(fn (Get $get): bool => $get('tipo_venta') === TipoVenta::PESADO->value),

                                Select::make('categoria_id')
                                    ->label('Categoría')
                                    // Scope manual obligatorio — Filament NO aplica tenant scope dentro de
                                    // ->relationship(), ni siquiera dentro de su propio Resource.
                                    ->relationship('categoria', 'nombre', modifyQueryUsing: fn (Builder $query) => $query->where('empresa_id', Filament::getTenant()->id))
                                    ->searchable()
                                    ->preload()
                                    ->live()
                                    ->nullable(),

                                Textarea::make('descripcion')
                                    ->label('Descripción')
                                    ->rows(2)
                                    ->columnSpanFull(),

                                FileUpload::make('imagen')
                                    ->label('Foto del producto')
                                    ->image()
                                    ->imageEditor()
                                    ->directory('productos')
                                    ->disk('public')
                                    ->maxSize(2048) // 2 MB
                                    ->imageResizeMode('cover')
                                    ->imageCropAspectRatio('1:1')
                                    ->imageResizeTargetWidth('400')
                                    ->imageResizeTargetHeight('400')
                                    ->columnSpanFull(),
                            ]),

                        Tab::make('Precios')
                            ->icon('heroicon-o-currency-dollar')
                            ->columns(2)
                            ->components([
                                TextInput::make('precio')
                                    ->label('Precio de venta')
                                    ->numeric()
                                    ->prefix('RD$')
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    // Un solo precio: la presentación base muestra y guarda este mismo.
                                    ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                                        foreach ($get('presentaciones') ?? [] as $clave => $fila) {
                                            if ($fila['es_base'] ?? false) {
                                                $set("presentaciones.{$clave}.precio", $state);
                                            }
                                        }
                                    })
                                    ->required(fn (Get $get): bool => $get('tipo_venta') !== TipoVenta::PESADO->value)
                                    ->hidden(fn (Get $get): bool => $get('tipo_venta') === TipoVenta::PESADO->value)
                                    ->helperText('El que se cobra. Si vende por tamaños o cajas, el precio de cada una va en Presentaciones.'),

                                TextInput::make('precio_por_peso')
                                    ->label('Precio por unidad de peso')
                                    ->numeric()
                                    ->prefix('RD$')
                                    ->minValue(0)
                                    ->required(fn (Get $get): bool => $get('tipo_venta') === TipoVenta::PESADO->value)
                                    ->visible(fn (Get $get): bool => $get('tipo_venta') === TipoVenta::PESADO->value),

                                TextInput::make('costo')
                                    ->label('Costo')
                                    ->numeric()
                                    ->prefix('RD$')
                                    ->minValue(0)
                                    ->default(0)
                                    ->live(onBlur: true)
                                    ->helperText(fn (): string => match (Filament::getTenant()->config()->metodo_costo) {
                                        MetodoCosto::MANUAL => 'Sin ITBIS. Método manual: las compras no cambian este costo.',
                                        MetodoCosto::ULTIMA_COMPRA => 'Sin ITBIS. Se actualiza con cada compra (costo de la última compra).',
                                        MetodoCosto::PROMEDIO_PONDERADO => 'Sin ITBIS. Se recalcula con cada compra (promedio ponderado).',
                                    })
                                    ->visible(fn (): bool => auth()->user()?->can('productos.ver_costo') ?? false),

                                TextInput::make('margen_ganancia')
                                    ->label('% de ganancia')
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(1000)
                                    ->suffix('%')
                                    ->live(onBlur: true)
                                    ->placeholder(function (Get $get): string {
                                        $margenCategoria = self::categoriaDelFormulario($get)?->margen_ganancia;

                                        return $margenCategoria !== null ? "{$margenCategoria} % (de la categoría)" : 'Sin porcentaje';
                                    })
                                    ->helperText('Sobre el costo. Vacío = usa el de la categoría.')
                                    ->visible(fn (): bool => auth()->user()?->can('productos.ver_costo') ?? false),

                                TextEntry::make('precio_sugerido_preview')
                                    ->label('Precio sugerido')
                                    ->visible(fn (): bool => auth()->user()?->can('productos.ver_costo') ?? false)
                                    ->state(function (Get $get): string {
                                        $tipoVenta = TipoVenta::tryFrom((string) $get('tipo_venta'));
                                        $tasa = TasaItbis::tryFrom((string) $get('tasa_itbis'));

                                        if ($tasa === null) {
                                            return '—';
                                        }

                                        $producto = new Producto([
                                            'costo' => filled($get('costo')) ? $get('costo') : 0,
                                            'margen_ganancia' => filled($get('margen_ganancia')) ? $get('margen_ganancia') : null,
                                            'tasa_itbis' => $tasa,
                                            'tipo_venta' => $tipoVenta ?? TipoVenta::CONTABLE,
                                        ]);
                                        $producto->setRelation('categoria', self::categoriaDelFormulario($get));

                                        $sugerido = app(CostoPrecioService::class)->precioSugerido($producto, Filament::getTenant());

                                        return $sugerido === null ? 'Sin porcentaje de ganancia o sin costo' : 'RD$ '.number_format((float) $sugerido, 2);
                                    }),

                                Select::make('tasa_itbis')
                                    ->label('Tasa ITBIS')
                                    ->options([
                                        TasaItbis::DIECIOCHO->value => '18 %',
                                        TasaItbis::DIECISEIS->value => '16 %',
                                        TasaItbis::CERO->value => '0 %',
                                        TasaItbis::EXENTO->value => 'Exento',
                                    ])
                                    ->required()
                                    ->default(TasaItbis::DIECIOCHO->value),
                            ]),

                        Tab::make('Presentaciones')
                            ->icon('heroicon-o-squares-2x2')
                            ->visible(fn (Get $get): bool => $get('tipo_venta') !== TipoVenta::PESADO->value)
                            ->components([
                                Text::make('Unidad, six-pack, caja… cada una con su código de barras y su precio (el de la base se pone en la pestaña Precios). El factor es cuántas unidades base trae (la base tiene factor 1); el stock siempre se lleva en la unidad base.')
                                    ->color('gray')
                                    ->columnSpanFull(),
                                Repeater::make('presentaciones')
                                    ->relationship()
                                    ->hiddenLabel()
                                    ->table([
                                        Repeater\TableColumn::make('Nombre')->markAsRequired(),
                                        Repeater\TableColumn::make('Factor')->markAsRequired()->width('110px'),
                                        Repeater\TableColumn::make('Código de barras'),
                                        Repeater\TableColumn::make('Precio')->markAsRequired()->width('170px'),
                                        Repeater\TableColumn::make('Base')->width('70px'),
                                        Repeater\TableColumn::make('Activa')->width('70px'),
                                    ])
                                    ->schema([
                                        TextInput::make('nombre')
                                            ->hiddenLabel()
                                            ->placeholder('Unidad, Six-pack, Caja…')
                                            ->required()
                                            ->maxLength(50),

                                        TextInput::make('factor')
                                            ->hiddenLabel()
                                            ->numeric()
                                            ->required()
                                            ->minValue(0.001)
                                            ->default(1)
                                            ->live(onBlur: true),

                                        TextInput::make('codigo_barra')
                                            ->hiddenLabel()
                                            ->maxLength(50)
                                            ->distinct()
                                            ->unique(
                                                table: 'producto_presentaciones',
                                                column: 'codigo_barra',
                                                ignoreRecord: true,
                                                modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', Filament::getTenant()->id),
                                            )
                                            ->validationMessages([
                                                'distinct' => 'Este código de barras ya se usó en otra presentación de este producto.',
                                                'unique' => 'Ya existe otra presentación (de cualquier producto de esta empresa) con este código de barras.',
                                            ]),

                                        TextInput::make('precio')
                                            ->hiddenLabel()
                                            ->numeric()
                                            ->prefix('RD$')
                                            ->required()
                                            ->minValue(0)
                                            // El de la base es el «Precio de venta» de la pestaña Precios.
                                            ->disabled(fn (Get $get): bool => (bool) $get('es_base'))
                                            ->dehydrated()
                                            ->dehydrateStateUsing(fn (Get $get, mixed $state): mixed => $get('es_base') ? ($get('../../precio') ?? $state) : $state)
                                            // Sugerido (base × factor) como texto de fondo: no ocupa una línea.
                                            ->placeholder(fn (Get $get): string => number_format((float) ($get('../../precio') ?? 0) * (float) ($get('factor') ?? 0), 2)),

                                        Toggle::make('es_base')
                                            ->hiddenLabel()
                                            ->default(false)
                                            ->live()
                                            ->afterStateUpdated(fn (Get $get, Set $set, mixed $state) => $state ? $set('precio', $get('../../precio')) : null),

                                        Toggle::make('activa')
                                            ->hiddenLabel()
                                            ->default(true),
                                    ])
                                    ->defaultItems(1)
                                    ->default([
                                        ['nombre' => 'Unidad', 'factor' => 1, 'precio' => 0, 'es_base' => true, 'activa' => true],
                                    ])
                                    ->minItems(1)
                                    ->addActionLabel('Agregar presentación')
                                    ->mutateRelationshipDataBeforeCreateUsing(
                                        fn (array $data): array => [...$data, 'empresa_id' => Filament::getTenant()->id],
                                    )
                                    ->rule(static function () {
                                        return function (string $attribute, mixed $value, \Closure $fail): void {
                                            $items = collect($value ?? []);
                                            $bases = $items->filter(fn ($item) => (bool) ($item['es_base'] ?? false));

                                            if ($bases->count() !== 1) {
                                                $fail('Debe haber exactamente una presentación marcada como base.');

                                                return;
                                            }

                                            if ((float) ($bases->first()['factor'] ?? 0) !== 1.0) {
                                                $fail('La presentación marcada como base debe tener factor 1.');
                                            }
                                        };
                                    })
                                    ->columnSpanFull(),
                            ]),

                        Tab::make('Restaurante')
                            ->icon('heroicon-o-building-storefront')
                            ->visible(fn (Get $get): bool => $get('tipo_venta') !== TipoVenta::PESADO->value && Filament::getTenant()->tieneModulo(Modulo::RESTAURANTE))
                            ->components(RestauranteProducto::campos()),

                        Tab::make('Inventario')
                            ->icon('heroicon-o-archive-box')
                            ->columns(2)
                            ->components([
                                Toggle::make('controla_stock')
                                    ->label('Controla stock')
                                    ->default(false)
                                    ->live()
                                    ->disabled(fn (?Producto $record): bool => (bool) $record?->partes()->exists())
                                    ->helperText(fn (?Producto $record): ?string => $record?->partes()->exists() ? 'Es un combo o tiene receta: rebaja lo que lleva, no una existencia propia.' : null)
                                    ->columnSpanFull(),

                                // Solo lectura: el stock se mueve exclusivamente vía InventarioService
                                // (acción "Ajustar stock", ventas, compras), nunca editando este campo a mano.
                                TextInput::make('stock')
                                    ->label('Stock actual')
                                    ->numeric()
                                    ->default(0)
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->hidden(fn (Get $get): bool => ! $get('controla_stock')),

                                TextInput::make('stock_minimo')
                                    ->label('Stock mínimo')
                                    ->numeric()
                                    ->minValue(0)
                                    ->default(0)
                                    ->hidden(fn (Get $get): bool => ! $get('controla_stock')),

                                Toggle::make('activo')
                                    ->label('Activo')
                                    ->default(true)
                                    ->columnSpanFull(),
                            ]),
                    ]),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('codigo')
                    ->label('Código')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('codigo_barra')
                    ->label('Código de barras')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where(
                            fn (Builder $q) => $q->where('codigo_barra', 'ilike', "%{$search}%")
                                ->orWhereHas('presentaciones', fn (Builder $p) => $p->where('codigo_barra', 'ilike', "%{$search}%")),
                        );
                    })
                    ->toggleable()
                    ->copyable()
                    ->placeholder('—'),

                ImageColumn::make('imagen')
                    ->label('Foto')
                    ->disk('public')
                    ->circular()
                    ->defaultImageUrl(fn () => null)
                    ->toggleable(),

                TextColumn::make('nombre')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('categoria.nombre')
                    ->label('Categoría')
                    ->placeholder('—')
                    ->sortable(),

                TextColumn::make('tipo')
                    ->label('Tipo')
                    ->formatStateUsing(fn ($state) => match ($state) {
                        TipoProducto::PRODUCTO => 'Producto',
                        TipoProducto::SERVICIO => 'Servicio',
                        default => $state,
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('tipo_venta')
                    ->label('Venta')
                    ->formatStateUsing(fn (?TipoVenta $state): string => $state?->etiqueta() ?? '—')
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('precio')
                    ->label('Precio')
                    ->formatStateUsing(fn (Producto $record): string => $record->tipo_venta === TipoVenta::PESADO
                        ? ($record->precio_por_peso !== null ? 'RD$ '.number_format((float) $record->precio_por_peso, 2).' / '.$record->unidad_base : '—')
                        : 'RD$ '.number_format((float) $record->precio, 2))
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('tasa_itbis')
                    ->label('ITBIS')
                    ->formatStateUsing(fn ($state) => match ($state) {
                        TasaItbis::DIECIOCHO => '18 %',
                        TasaItbis::DIECISEIS => '16 %',
                        TasaItbis::CERO => '0 %',
                        TasaItbis::EXENTO => 'Exento',
                        default => $state,
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('stock')
                    ->label('Stock')
                    ->numeric(decimalPlaces: 2)
                    ->alignEnd()
                    ->sortable()
                    ->placeholder('—'),

                ToggleColumn::make('activo')
                    ->label('Activo')
                    ->disabled(fn (): bool => ! auth()->user()?->can('productos.desactivar'))
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('tipo')
                    ->label('Tipo')
                    ->options([
                        TipoProducto::PRODUCTO->value => 'Producto',
                        TipoProducto::SERVICIO->value => 'Servicio',
                    ]),
                SelectFilter::make('categoria_id')
                    ->label('Categoría')
                    // Scope manual obligatorio — Filament NO aplica tenant scope dentro de
                    // ->relationship(), ni siquiera dentro de su propio Resource.
                    ->relationship('categoria', 'nombre', modifyQueryUsing: fn (Builder $query) => $query->where('empresa_id', Filament::getTenant()->id))
                    ->searchable()
                    ->preload(),
                TernaryFilter::make('activo')->label('Activo')->default(true),
            ])
            ->recordActions([
                ...self::accionesDeExistencia(),
            ])
            ->defaultSort('nombre');
    }

    /** Ver existencias y ajustar: también las usa IngredienteResource. @return array<int, Action> */
    public static function accionesDeExistencia(): array
    {
        return [
            Action::make('existencias')
                ->label('Existencias')
                ->icon('heroicon-o-map-pin')
                ->color('gray')
                ->visible(fn (Producto $record): bool => $record->controla_stock && (auth()->user()?->can('inventario.ver_localidades') || auth()->user()?->can('productos.ver')))
                ->modalHeading(fn (Producto $record) => "Existencias — {$record->nombre}")
                ->modalContent(fn (Producto $record) => view('filament.modales.existencias-producto', [
                    'datos' => ExistenciaVisible::paraProducto($record, auth()->user(), Filament::getTenant()),
                ]))
                ->modalSubmitAction(false)
                ->modalCancelActionLabel('Cerrar'),
            Action::make('ajustarStock')
                ->label('Ajustar stock')
                ->icon('heroicon-o-adjustments-horizontal')
                ->visible(fn (): bool => auth()->user()?->can('inventario.ajustar') ?? false)
                ->schema([
                    Select::make('tipo')
                        ->label('Tipo')
                        ->options([
                            TipoMovimiento::ENTRADA->value => 'Entrada',
                            TipoMovimiento::SALIDA->value => 'Salida',
                            TipoMovimiento::AJUSTE->value => 'Ajuste',
                        ])
                        ->required(),

                    Select::make('localidad_id')
                        ->label('Localidad')
                        ->helperText('Solo las localidades de tu sucursal.')
                        ->options(fn () => array_replace([], ...array_values(RequisicionResource::opcionesLocalidades(soloMiSucursal: true))))
                        ->default(fn () => app(LocalidadService::class)->localidadDeVenta(
                            app(LocalidadService::class)->sucursalDe(Filament::getTenant(), auth()->user())
                        )->id)
                        ->required(),

                    TextInput::make('cantidad')
                        ->label('Cantidad')
                        ->numeric()
                        ->required()
                        ->minValue(0.001),

                    Textarea::make('observacion')
                        ->label('Observación')
                        ->rows(2),
                ])
                ->action(function (Producto $record, array $data): void {
                    try {
                        // La localidad viene del formulario: se revalida empresa y sucursal.
                        $localidad = filled($data['localidad_id'] ?? null)
                            ? app(LocalidadService::class)->localidadDeEmpresa(Filament::getTenant(), (int) $data['localidad_id'])
                            : null;

                        if ($localidad !== null && ! app(RequisicionService::class)->esDeSuSucursal(auth()->user(), $localidad)) {
                            throw new \RuntimeException('No puedes ajustar una localidad de otra sucursal.');
                        }

                        DB::transaction(fn () => app(InventarioService::class)->registrarMovimiento(
                            $record,
                            TipoMovimiento::from($data['tipo']),
                            OrigenMovimiento::AJUSTE,
                            (string) $data['cantidad'],
                            null,
                            auth()->id(),
                            $data['observacion'] ?? null,
                            localidad: $localidad,
                        ));
                    } catch (StockInsuficienteException|\RuntimeException $e) {
                        Notification::make()->title(MensajeError::para($e))->danger()->send();

                        return;
                    }

                    Notification::make()->title('Stock ajustado')->success()->send();
                }),
        ];
    }

    /** Categoría elegida en el formulario, solo de la empresa activa (categoria_id es client-controllable). */
    private static function categoriaDelFormulario(Get $get): ?Categoria
    {
        $categoriaId = $get('categoria_id');

        return filled($categoriaId)
            ? Categoria::where('empresa_id', Filament::getTenant()->id)->find($categoriaId)
            : null;
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->where('es_insumo', false)->with(['categoria']);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListProductos::route('/'),
            'create' => Pages\CreateProducto::route('/create'),
            'edit' => Pages\EditProducto::route('/{record}/edit'),
        ];
    }
}
