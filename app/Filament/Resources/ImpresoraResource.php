<?php

namespace App\Filament\Resources;

use App\Enums\AnchoPapel;
use App\Enums\Modulo;
use App\Enums\ModuloImpresion;
use App\Enums\TipoConexionImpresora;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Filament\Resources\ImpresoraResource\Pages;
use App\Models\Impresora;
use App\Observers\ImpresoraObserver;
use App\Services\Impresion\ColaImpresionService;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;
use Mike42\Escpos\Exception\ImageSizeException;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\Printer;

class ImpresoraResource extends Resource
{
    use RestringidoPorModulo;

    protected static ?string $model = Impresora::class;

    public static function modulo(): Modulo
    {
        return Modulo::IMPRESORAS;
    }

    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedPrinter;

    protected static ?string $navigationLabel = 'Impresoras';

    protected static ?string $modelLabel = 'Impresora';

    protected static ?string $pluralModelLabel = 'Impresoras';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'impresoras';

    protected static string|\UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components([
                TextInput::make('nombre')
                    ->label('Nombre')
                    ->required()
                    ->maxLength(255),

                TextInput::make('descripcion')
                    ->label('Descripción')
                    ->maxLength(255),

                Select::make('tipo_conexion')
                    ->label('Tipo de conexión')
                    ->options(collect(TipoConexionImpresora::cases())->mapWithKeys(
                        fn (TipoConexionImpresora $tipo) => [$tipo->value => $tipo->etiqueta()]
                    ))
                    ->required()
                    ->native(false)
                    ->live()
                    ->helperText('App en la tablet: la mejor con Vendix en la nube; la tablet se lo manda a la impresora por la red del local. Red: solo si el servidor está en el mismo local. Navegador: sale el diálogo para elegir la impresora.'),

                Select::make('modulo')
                    ->label('Módulo')
                    ->options(collect(ModuloImpresion::cases())->mapWithKeys(
                        fn (ModuloImpresion $modulo) => [$modulo->value => $modulo->etiqueta()]
                    ))
                    ->required()
                    ->native(false),

                TextInput::make('nombre_sistema')
                    ->label('Nombre de la impresora en Windows')
                    ->placeholder('Vacío = la predeterminada de esa PC')
                    ->helperText('Tal como sale en Configuración → Impresoras de la PC de la caja (o en la página del agente). Requiere el agente de impresión instalado en esa PC.')
                    ->maxLength(150)
                    ->visible(fn (Get $get) => $get('tipo_conexion') === TipoConexionImpresora::AGENTE->value),
                TextInput::make('ip')
                    ->label('Dirección IP')
                    ->ip()
                    ->rule(fn (Get $get) => fn (string $attribute, mixed $value, \Closure $fail) => $get('tipo_conexion') === TipoConexionImpresora::TABLET->value && ! ImpresoraObserver::ipLocal((string) $value)
                        ? $fail('Debe ser la IP de la impresora en la red del local, por ejemplo 192.168.1.100.') : null)
                    ->helperText('La que sale en el papel de prueba de la impresora. Ponla fija para que no cambie.')
                    ->visible(fn (Get $get) => self::llevaIp($get))
                    ->required(fn (Get $get) => self::llevaIp($get)),

                TextInput::make('puerto')
                    ->label('Puerto')
                    ->numeric()
                    ->integer()
                    ->default(9100)
                    ->visible(fn (Get $get) => self::llevaIp($get))
                    ->required(fn (Get $get) => self::llevaIp($get)),

                Select::make('ancho_papel')
                    ->label('Ancho de papel')
                    ->options(collect(AnchoPapel::cases())->mapWithKeys(
                        fn (AnchoPapel $ancho) => [$ancho->value => $ancho->etiqueta()]
                    ))
                    ->default(AnchoPapel::MM80->value)
                    ->required()
                    ->native(false),

                Toggle::make('abre_gaveta')
                    ->label('Tiene la gaveta de dinero conectada')
                    ->helperText('La gaveta va por cable a la impresora. Se abre al cobrar en efectivo, al abrir y cerrar la caja y con las entradas y salidas; nunca con una comanda.')
                    ->visible(fn (Get $get): bool => $get('modulo') === ModuloImpresion::FACTURACION->value && $get('tipo_conexion') !== TipoConexionImpresora::NAVEGADOR->value),
                Toggle::make('predeterminada')
                    ->label('Predeterminada de su módulo')
                    ->helperText('Solo puede haber una predeterminada por módulo; marcar esta desmarca automáticamente cualquier otra.'),

                Toggle::make('activa')
                    ->label('Activa')
                    ->default(true),
            ]);
    }

    private static function llevaIp(Get $get): bool
    {
        return in_array($get('tipo_conexion'), [TipoConexionImpresora::RED->value, TipoConexionImpresora::TABLET->value], true);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nombre')
                    ->label('Nombre')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('tipo_conexion')
                    ->label('Tipo')
                    ->badge()
                    ->formatStateUsing(fn (TipoConexionImpresora $state) => $state->etiqueta())
                    ->color(fn (TipoConexionImpresora $state) => $state === TipoConexionImpresora::RED ? 'info' : 'gray'),

                TextColumn::make('destino')
                    ->label('Destino')
                    ->getStateUsing(fn (Impresora $record) => match (true) {
                        $record->esDeRed(), $record->esDeTablet() => "{$record->ip}:{$record->puerto}",
                        $record->esDeAgente() => 'Agente: '.($record->nombre_sistema ?: 'predeterminada'),
                        default => 'Navegador',
                    })
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('ancho_papel')
                    ->label('Ancho')
                    ->formatStateUsing(fn (AnchoPapel $state) => $state->etiqueta())
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('modulo')
                    ->label('Módulo')
                    ->formatStateUsing(fn (ModuloImpresion $state) => $state->etiqueta())
                    ->badge(),

                IconColumn::make('predeterminada')
                    ->label('Predeterminada')
                    ->boolean(),

                ToggleColumn::make('activa')
                    ->label('Activa'),
            ])
            ->filters([
                SelectFilter::make('modulo')
                    ->label('Módulo')
                    ->options(collect(ModuloImpresion::cases())->mapWithKeys(
                        fn (ModuloImpresion $modulo) => [$modulo->value => $modulo->etiqueta()]
                    )),

                SelectFilter::make('tipo_conexion')
                    ->label('Tipo de conexión')
                    ->options(collect(TipoConexionImpresora::cases())->mapWithKeys(
                        fn (TipoConexionImpresora $tipo) => [$tipo->value => $tipo->etiqueta()]
                    )),

                TernaryFilter::make('activa')->label('Activa'),
            ])
            ->recordActions([
                Action::make('probarImpresion')
                    ->label('Probar impresión')
                    ->icon(Heroicon::OutlinedPrinter)
                    ->color('gray')
                    ->action(fn (Impresora $record, $livewire) => static::probarImpresion($record, $livewire))
                    ->url(fn (Impresora $record) => $record->imprimeDirecto()
                        ? null
                        : route('impresoras.prueba', $record), shouldOpenInNewTab: true),
            ]);
    }

    /**
     * Solo se ejecuta para impresoras de RED: para NAVEGADOR, la acción usa ->url() (arriba)
     * en vez de ->action(), porque abrir una pestaña es cosa del navegador, no del servidor.
     */
    protected static function probarImpresion(Impresora $record, $livewire = null): void
    {
        if ($record->esDeAgente()) {
            // El navegador se lo pasa al agente de esta PC; si no responde, avisa allí mismo.
            $conector = new DummyPrintConnector;
            $p = new Printer($conector);
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->text("Prueba de impresion\n{$record->nombre}\n".now()->format('d/m/Y H:i')."\nAgente local OK\n");
            $p->feed();
            $p->cut();
            $datos = base64_encode($conector->getData());
            $p->close();
            $livewire?->dispatch('imprimir-agente', impresora: (string) ($record->nombre_sistema ?? ''), datos: $datos,
                titulo: 'Vendix prueba', url: route('impresoras.prueba', $record), avisarExito: true);

            return;
        }

        if ($record->esDeTablet()) {
            $conector = new DummyPrintConnector;
            $p = new Printer($conector);
            $p->setJustification(Printer::JUSTIFY_CENTER);
            $p->text("Prueba de impresion\n".Str::ascii($record->nombre)."\n".now()->format('d/m/Y h:i A')."\nVendix en la tablet OK\n");
            $p->feed(2);
            $p->cut();
            $datos = $conector->getData();
            $p->close();
            $r = app(ColaImpresionService::class)->encolar($record, $datos, 'Prueba de impresión', '', auth()->user());
            $livewire?->dispatch('imprimir-tablet');
            $aviso = Notification::make()->title($r['exito'] ? 'Prueba enviada' : 'La tablet no está conectada')
                ->body($r['exito'] ? 'Debe salir en unos segundos. Si no, mira «Papeles en cola».' : $r['error']);
            $r['exito'] ? $aviso->success()->send() : $aviso->danger()->send();

            return;
        }

        if (! $record->esDeRed()) {
            return;
        }

        try {
            $conector = new NetworkPrintConnector($record->ip, $record->puerto ?? 9100, 3);
            $impresora = new Printer($conector);
            $impresora->setJustification(Printer::JUSTIFY_CENTER);
            $impresora->text("Prueba de impresion\n{$record->nombre}\n".now()->format('d/m/Y H:i')."\n");
            $impresora->feed();
            $impresora->cut();
            $impresora->close();
        } catch (ImageSizeException|\Exception $e) {
            Notification::make()
                ->title('No se pudo imprimir la prueba')
                ->body("Error de conexión con {$record->ip}:{$record->puerto} — {$e->getMessage()}")
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Prueba de impresión enviada')
            ->body("Se envió correctamente a {$record->ip}:{$record->puerto}.")
            ->success()
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListImpresoras::route('/'),
            'create' => Pages\CreateImpresora::route('/create'),
            'edit' => Pages\EditImpresora::route('/{record}/edit'),
        ];
    }
}
