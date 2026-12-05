<?php

namespace App\Filament\Resources;

use App\Enums\EstadoCompra;
use App\Enums\EstadoPedidoCompra;
use App\Enums\Modulo;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Filament\Resources\PedidoCompraResource\Pages;
use App\Mail\PedidoCompraEnviado;
use App\Models\Compra;
use App\Models\PedidoCompra;
use App\Models\Producto;
use App\Services\PedidoCompraService;
use App\Support\MensajeError;
use Filament\Actions\Action;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\RepeatableEntry\TableColumn as InfolistTableColumn;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * RETIRADO: los pedidos de compra se unificaron con las Órdenes de Compra (OrdenCompraResource),
 * que son las que se usan desde ahora. Se mantiene solo como historial de solo lectura: fuera del
 * menú y sin crear nuevos. Los pedidos que estaban pendientes se pasaron a órdenes (migración
 * 2026_10_01_120000).
 */
class PedidoCompraResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = PedidoCompra::class;

    protected static bool $shouldRegisterNavigation = false;

    public static function canCreate(): bool
    {
        return false;
    }

    public static function modulo(): Modulo
    {
        return Modulo::COMPRAS_PEDIDOS;
    }

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-list';

    protected static ?string $navigationLabel = 'Pedidos de compra';

    protected static ?string $modelLabel = 'Pedido de compra';

    protected static ?string $pluralModelLabel = 'Pedidos de compra';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'pedidos-compra';

    protected static string|\UnitEnum|null $navigationGroup = 'Compras';

    protected static ?int $navigationSort = 2;

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->components([
            Section::make('Datos del pedido de compra')
                ->columnSpanFull()
                ->columns(3)
                ->schema([
                    Select::make('proveedor_id')
                        ->label('Proveedor')
                        // ->relationship() no hereda el scoping automático de Filament: sin
                        // modifyQueryUsing, se ven (y se pueden elegir) proveedores de otras
                        // empresas.
                        ->relationship('proveedor', 'nombre', modifyQueryUsing: fn (Builder $query) => $query->where('empresa_id', Filament::getTenant()->id))
                        ->searchable()
                        ->preload()
                        ->live()
                        ->required(),

                    DateTimePicker::make('fecha')
                        ->label('Fecha del pedido')
                        ->default(now())
                        ->required(),

                    Textarea::make('notas')
                        ->label('Notas')
                        ->rows(1)
                        ->columnSpanFull(),
                ]),

            Section::make('Agregar producto')
                ->columnSpanFull()
                ->columns(4)
                ->visible(fn (Get $get) => filled($get('proveedor_id')))
                ->schema([
                    Select::make('nueva_linea_producto_id')
                        ->label('Producto')
                        ->hiddenLabel()
                        ->placeholder('Selecciona un producto…')
                        ->options(function (Get $get) {
                            $proveedorId = $get('proveedor_id');

                            // Consulta directa a Producto: no hereda el scoping automático de
                            // Filament, así que se filtra a mano (ver nota en proveedor_id).
                            $query = Producto::query()->where('empresa_id', Filament::getTenant()->id)->activos();

                            if ($proveedorId) {
                                $query->whereHas('proveedores', fn (Builder $q) => $q->where('proveedores.id', $proveedorId));
                            }

                            return Producto::opcionesSelector($query);
                        })
                        ->searchable()
                        ->preload()
                        ->live()
                        ->afterStateUpdated(function ($state, callable $set, Get $get) {
                            $producto = $state ? Producto::find($state) : null;
                            $proveedorId = $get('proveedor_id');

                            $costoReferencia = ($producto && $proveedorId)
                                ? $producto->proveedores()->where('proveedores.id', $proveedorId)->first()?->pivot?->costo_referencia
                                : null;

                            $set('nueva_linea_costo_unitario', $costoReferencia ?? $producto?->costo ?? 0);
                        }),

                    TextInput::make('nueva_linea_cantidad')
                        ->label('Cantidad')
                        ->hiddenLabel()
                        ->placeholder('Cantidad')
                        ->numeric()
                        ->minValue(0.001)
                        ->default(1),

                    TextInput::make('nueva_linea_costo_unitario')
                        ->label('Costo estimado')
                        ->hiddenLabel()
                        ->placeholder('Costo estimado')
                        ->numeric()
                        ->prefix('RD$')
                        ->minValue(0)
                        ->extraInputAttributes(['wire:keydown.enter.prevent' => 'agregarLinea']),

                    Actions::make([
                        Action::make('agregarLinea')
                            ->label('Agregar')
                            ->icon('heroicon-o-plus')
                            ->action(function ($livewire) {
                                $livewire->agregarLinea();
                            }),
                    ]),
                ]),

            Repeater::make('lineas')
                ->label('Detalle de productos')
                ->table([
                    TableColumn::make('Producto')->markAsRequired(),
                    TableColumn::make('Cantidad')->markAsRequired(),
                    TableColumn::make('Costo estimado')->markAsRequired(),
                    TableColumn::make('ITBIS'),
                ])
                ->schema([
                    // Hidden porque los TextEntry de abajo son solo de vista (Entry::isDehydrated()
                    // siempre es false): sin estos campos el valor real no viaja al $data del submit.
                    Hidden::make('producto_id'),
                    Hidden::make('cantidad'),
                    Hidden::make('costo_unitario'),

                    TextEntry::make('producto_id')
                        ->hiddenLabel()
                        ->formatStateUsing(fn ($state) => Producto::find($state)?->nombre ?? '—'),

                    TextEntry::make('cantidad')
                        ->hiddenLabel()
                        ->numeric(decimalPlaces: 2),

                    TextEntry::make('costo_unitario')
                        ->hiddenLabel()
                        ->money('DOP'),

                    TextEntry::make('tasa_itbis_preview')
                        ->hiddenLabel()
                        ->state(function (Get $get) {
                            $producto = Producto::find($get('producto_id'));

                            return $producto ? $producto->tasa_itbis->porcentaje().' %' : '—';
                        }),
                ])
                ->addable(false)
                ->reorderable(false)
                ->minItems(1)
                ->required()
                ->columnSpanFull(),

            Section::make('Totales (estimado)')
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('resumen_totales')
                        ->hiddenLabel()
                        ->state(function (Get $get) {
                            $lineas = collect($get('lineas') ?? [])
                                ->filter(fn ($l) => filled($l['producto_id'] ?? null) && filled($l['cantidad'] ?? null) && filled($l['costo_unitario'] ?? null))
                                ->filter(fn ($l) => Producto::whereKey($l['producto_id'])->exists())
                                ->values()
                                ->all();

                            if (empty($lineas)) {
                                return 'Agrega al menos una línea con producto, cantidad y costo.';
                            }

                            $service = app(PedidoCompraService::class);
                            $calc = $service->calcularLineas($lineas, Filament::getTenant());
                            $totales = $service->calcularTotales($calc);

                            return sprintf(
                                'Subtotal: RD$%s   |   ITBIS: RD$%s   |   Total: RD$%s',
                                number_format($totales['subtotal'], 2),
                                number_format($totales['itbis'], 2),
                                number_format($totales['total'], 2),
                            );
                        }),
                ]),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Datos del pedido')
                ->columnSpanFull()
                ->columns(3)
                ->schema([
                    TextEntry::make('proveedor.nombre')->label('Proveedor'),
                    TextEntry::make('fecha')->label('Fecha')->dateTime('d/m/Y H:i'),
                    TextEntry::make('estado')->label('Estado')->badge()
                        ->formatStateUsing(fn (EstadoPedidoCompra $state) => $state->etiqueta())
                        ->color(fn (EstadoPedidoCompra $state) => $state->color()),
                    TextEntry::make('notas')->label('Notas')->placeholder('—')->columnSpanFull(),
                    TextEntry::make('enviado_en')->label('Enviado el')->dateTime('d/m/Y H:i')
                        ->visible(fn (PedidoCompra $record) => $record->fueEnviado()),
                    TextEntry::make('enviado_a')->label('Enviado a')
                        ->visible(fn (PedidoCompra $record) => $record->fueEnviado()),
                    TextEntry::make('subtotal')->label('Subtotal')->money('DOP'),
                    TextEntry::make('itbis')->label('ITBIS')->money('DOP'),
                    TextEntry::make('total')->label('Total')->money('DOP'),
                    TextEntry::make('motivo_cancelacion')->label('Motivo de cancelación')->placeholder('—')
                        ->visible(fn (PedidoCompra $record) => $record->estaCancelado()),
                    TextEntry::make('recibido_en')->label('Recibido el')->dateTime('d/m/Y H:i')
                        ->visible(fn (PedidoCompra $record) => $record->estaRecibido()),
                    TextEntry::make('compra_recibida')->label('Compra')
                        ->state(fn (PedidoCompra $record) => ($compra = self::compraVigente($record)) ? "Compra #{$compra->id}".($compra->ncf ? " · {$compra->ncf}" : '') : null)
                        ->url(fn (PedidoCompra $record) => ($compra = self::compraVigente($record)) ? CompraResource::getUrl('view', ['record' => $compra]) : null)
                        ->visible(fn (PedidoCompra $record) => $record->estaRecibido()),
                ]),

            RepeatableEntry::make('detalles')
                ->label('Detalle de productos')
                ->table([
                    InfolistTableColumn::make('Producto'),
                    InfolistTableColumn::make('Cantidad'),
                    InfolistTableColumn::make('Costo estimado'),
                    InfolistTableColumn::make('ITBIS'),
                    InfolistTableColumn::make('Subtotal'),
                ])
                ->schema([
                    TextEntry::make('producto.nombre')->hiddenLabel(),
                    TextEntry::make('cantidad')->hiddenLabel()->numeric(decimalPlaces: 2),
                    TextEntry::make('costo_unitario')->hiddenLabel()->money('DOP'),
                    TextEntry::make('itbis_monto')->hiddenLabel()->money('DOP'),
                    TextEntry::make('subtotal')->hiddenLabel()->money('DOP'),
                ])
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('proveedor.nombre')
                    ->label('Proveedor')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('fecha')
                    ->label('Fecha')
                    ->dateTime('d/m/Y')
                    ->sortable(),

                TextColumn::make('total')
                    ->label('Total')
                    ->money('DOP')
                    ->alignEnd()
                    ->sortable(),

                TextColumn::make('estado')
                    ->label('Estado')
                    ->badge()
                    ->formatStateUsing(fn (EstadoPedidoCompra $state) => $state->etiqueta())
                    ->color(fn (EstadoPedidoCompra $state) => $state->color()),

                IconColumn::make('enviado')
                    ->label('Enviado')
                    ->boolean()
                    ->state(fn (PedidoCompra $record) => $record->fueEnviado()),

                TextColumn::make('user.name')
                    ->label('Registrado por')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('proveedor_id')
                    ->label('Proveedor')
                    ->relationship('proveedor', 'nombre', modifyQueryUsing: fn (Builder $query) => $query->where('empresa_id', Filament::getTenant()->id))
                    ->searchable()
                    ->preload(),

                SelectFilter::make('estado')
                    ->label('Estado')
                    ->options(collect(EstadoPedidoCompra::cases())->mapWithKeys(fn (EstadoPedidoCompra $estado) => [$estado->value => $estado->etiqueta()])->all()),

                Filter::make('fecha')
                    ->schema([
                        DatePicker::make('desde')->label('Desde'),
                        DatePicker::make('hasta')->label('Hasta'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when($data['desde'] ?? null, fn (Builder $q, $desde) => $q->whereDate('fecha', '>=', $desde))
                            ->when($data['hasta'] ?? null, fn (Builder $q, $hasta) => $q->whereDate('fecha', '<=', $hasta));
                    }),
            ])
            ->recordActions([
                ViewAction::make(),

                Action::make('descargarPdf')
                    ->label('Descargar PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('gray')
                    ->url(fn (PedidoCompra $record) => route('pedidos-compra.pdf', $record), shouldOpenInNewTab: true),

                Action::make('enviarPorCorreo')
                    ->label('Enviar por correo')
                    ->icon('heroicon-o-envelope')
                    ->color('gray')
                    ->visible(fn (PedidoCompra $record): bool => $record->estaPendiente() && (auth()->user()?->can('compras.crear') ?? false))
                    ->schema([
                        TextInput::make('email')
                            ->label('Correo del proveedor')
                            ->email()
                            ->required()
                            ->default(fn (PedidoCompra $record) => $record->proveedor->email),
                    ])
                    ->action(function (PedidoCompra $record, array $data): void {
                        try {
                            Mail::to($data['email'])->send(new PedidoCompraEnviado($record));
                            app(PedidoCompraService::class)->marcarEnviado($record, $data['email'], auth()->id());
                        } catch (RuntimeException $e) {
                            Notification::make()->title(MensajeError::para($e))->danger()->send();

                            return;
                        }

                        Notification::make()->title('Pedido enviado por correo')->success()->send();
                    }),

                Action::make('cancelar')
                    ->label('Cancelar')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (PedidoCompra $record): bool => $record->estaPendiente() && (auth()->user()?->can('compras.anular') ?? false))
                    ->schema([
                        Textarea::make('motivo')
                            ->label('Motivo de cancelación')
                            ->required()
                            ->rows(2),
                    ])
                    ->action(function (PedidoCompra $record, array $data): void {
                        try {
                            app(PedidoCompraService::class)->cancelar($record, $data['motivo'], auth()->id());
                        } catch (RuntimeException $e) {
                            Notification::make()->title(MensajeError::para($e))->danger()->send();

                            return;
                        }

                        Notification::make()->title('Pedido cancelado')->success()->send();
                    }),
            ])
            ->defaultSort('fecha', 'desc');
    }

    /** La compra no anulada que recibió el pedido (si se anuló, el pedido ya volvió a pendiente). */
    private static function compraVigente(PedidoCompra $pedido): ?Compra
    {
        return $pedido->compras()->where('estado', '!=', EstadoCompra::ANULADA)->latest('id')->first();
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['proveedor', 'user']);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPedidosCompra::route('/'),
            'create' => Pages\CreatePedidoCompra::route('/create'),
            'view' => Pages\ViewPedidoCompra::route('/{record}'),
        ];
    }
}
