<?php

namespace App\Filament\Pages;

use App\Enums\DocumentoImpreso;
use App\Enums\FormaReembolso;
use App\Enums\MetodoCosto;
use App\Enums\ModoImpresionPos;
use App\Enums\Modulo;
use App\Enums\RedondeoPrecio;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Models\Empresa;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use UnitEnum;

class ManageFacturacion extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 2;

    protected static ?string $navigationLabel = 'Ajustes de facturación';

    protected static ?string $title = 'Facturación';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('facturacion.administrar') ?? false;
    }

    public function mount(): void
    {
        $config = $this->empresa()->config();

        $this->form->fill([
            'aplica_itbis' => $config->aplica_itbis,
            'precio_incluye_itbis' => $config->precio_incluye_itbis,
            'tasa_itbis_defecto' => $config->tasa_itbis_defecto,
            // Sin e-CF, el de fábrica (32) no está en la lista y el campo salía vacío: se enseña el que se usa de verdad.
            'tipo_comprobante_defecto' => TipoComprobante::defectoParaEmpresa($config, $this->empresa()->usaEcf())->value,
            'permite_ventas_sin_comprobante' => $config->permite_ventas_sin_comprobante,
            'moneda' => $config->moneda,
            'modo_impresion_pos' => $config->modo_impresion_pos?->value,
            'metodo_costo' => $config->metodo_costo?->value,
            'redondeo_precio' => $config->redondeo_precio?->value,
            'permite_stock_negativo' => $config->permite_stock_negativo,
            'acepta_devoluciones' => $config->acepta_devoluciones,
            'devolucion_plazo_dias' => $config->devolucion_plazo_dias,
            'devolucion_reembolsos' => collect($config->reembolsosPermitidos())->map(fn (FormaReembolso $f) => $f->value)->all(),
            'devolucion_monto_supervisor' => $config->devolucion_monto_supervisor,
            'color_primario' => $config->color_primario,
            'color_secundario' => $config->color_secundario,
            'color_accent_pos' => $config->color_accent_pos,
            'compras_a_recepcion' => $config->compras_a_recepcion,
            'requisicion_sucursal_requiere_aprobacion' => $config->requisicion_sucursal_requiere_aprobacion,
            'delivery_rendir_cada_entrega' => $config->delivery_rendir_cada_entrega,
            'dias_alerta_recepcion' => $config->dias_alerta_recepcion,
            'antirrobo_umbral_anulaciones' => $config->antirrobo_umbral_anulaciones,
            'antirrobo_umbral_descuentos' => $config->antirrobo_umbral_descuentos,
            'antirrobo_umbral_devoluciones' => $config->antirrobo_umbral_devoluciones,
            'antirrobo_umbral_ajustes' => $config->antirrobo_umbral_ajustes,
            'textos_documentos' => collect(DocumentoImpreso::cases())->mapWithKeys(
                fn (DocumentoImpreso $doc) => [$doc->value => collect($doc->campos())->mapWithKeys(
                    fn (string $campo) => [$campo => $config->textoDocumento($doc, $campo)]
                )->all()]
            )->all(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(2)
            ->components([
                Toggle::make('aplica_itbis')
                    ->label('La empresa cobra ITBIS')
                    ->columnSpanFull(),

                Toggle::make('precio_incluye_itbis')
                    ->label('Los precios ya incluyen ITBIS')
                    ->helperText('Si está activo, el precio del producto se toma como precio final y el ITBIS se calcula por dentro. Si está inactivo, el ITBIS se suma aparte sobre el precio del producto.')
                    ->columnSpanFull(),

                Select::make('tasa_itbis_defecto')
                    ->label('Tasa de ITBIS por defecto')
                    ->options(collect(TasaItbis::cases())->mapWithKeys(
                        fn (TasaItbis $tasa) => [$tasa->value => $tasa === TasaItbis::CERO ? '0 % (Exento)' : "{$tasa->value} %"]
                    ))
                    ->required(),

                Select::make('tipo_comprobante_defecto')
                    ->label('Tipo de comprobante por defecto')
                    ->helperText('Solo tipos de venta. Los electrónicos (e-CF) solo aparecen si la empresa tiene e-CF habilitado.')
                    ->options(fn () => collect(TipoComprobante::cases())
                        ->filter(fn (TipoComprobante $tipo) => $tipo->esDeVenta())
                        ->filter(fn (TipoComprobante $tipo) => $tipo->esFisico() || $this->empresa()->usaEcf())
                        ->mapWithKeys(fn (TipoComprobante $tipo) => [$tipo->value => "{$tipo->value} — {$tipo->etiqueta()}"]))
                    ->required(),

                Toggle::make('permite_ventas_sin_comprobante')
                    ->label('Permitir ventas sin comprobante fiscal')
                    ->helperText('Agrega "Sin comprobante" al POS (y lo usa por defecto en el POS táctil): la venta se registra sin NCF y no aparece en el 607. Solo para negocios NO obligados a emitir NCF — un contribuyente de ITBIS debe emitir comprobante en cada venta (Decreto 254-06).')
                    ->columnSpanFull(),

                Select::make('modo_impresion_pos')
                    ->label('Modo de impresión del POS')
                    ->options(collect(ModoImpresionPos::cases())->mapWithKeys(fn (ModoImpresionPos $m) => [$m->value => $m->etiqueta()]))
                    ->helperText('Directa: si hay impresora de red, imprime sin diálogo. Previsualizar: siempre abre el ticket en el navegador para elegir impresora. Cada caja registradora puede tener su propio ajuste.')
                    ->required(),

                Select::make('moneda')
                    ->label('Moneda')
                    ->options([
                        'DOP' => 'DOP — Peso dominicano',
                        'USD' => 'USD — Dólar estadounidense',
                    ])
                    ->required(),

                Section::make('Colores del PDF')
                    ->description('Se aplican a cotizaciones y otros documentos PDF generados por el sistema.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        ColorPicker::make('color_primario')
                            ->label('Color primario (acento)')
                            ->required(),

                        ColorPicker::make('color_secundario')
                            ->label('Color secundario (oscuro)')
                            ->required(),
                    ]),

                Section::make('Costo y precios')
                    ->description('Cómo se calcula el costo de tus productos y cómo se redondea el precio sugerido por el porcentaje de ganancia.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Select::make('metodo_costo')
                            ->label('Método de costo')
                            ->options(collect(MetodoCosto::cases())->mapWithKeys(fn (MetodoCosto $metodo) => [$metodo->value => $metodo->etiqueta()]))
                            ->live()
                            ->helperText(fn (Get $get): string => (MetodoCosto::tryFrom((string) $get('metodo_costo'))?->descripcion() ?? '')
                                .' Al cambiarlo, el costo actual de cada producto es el punto de partida; las compras anteriores no se recalculan.')
                            ->required(),

                        Select::make('redondeo_precio')
                            ->label('Redondeo del precio sugerido')
                            ->options(collect(RedondeoPrecio::cases())->mapWithKeys(fn (RedondeoPrecio $redondeo) => [$redondeo->value => $redondeo->etiqueta()]))
                            ->helperText('Siempre hacia arriba, para no perder margen. El precio sugerido nunca se aplica solo: lo revisas y apruebas al registrar la compra.')
                            ->required(),
                    ]),

                Section::make('Inventario')
                    ->columnSpanFull()
                    ->schema([
                        Toggle::make('permite_stock_negativo')
                            ->label('Permitir vender sin stock')
                            ->helperText('Para cuando la mercancía está en la tienda pero la compra todavía no se registró. Solo al vender: el producto queda en negativo, la venta queda marcada en el Kardex y sale una alerta hasta que entre la compra o se ajuste tras contar. Ajustes, anular compras y devolver al proveedor siguen sin poder dejar el stock en negativo.'),
                    ]),

                Section::make('Devoluciones de clientes')
                    ->description('Las reglas de tu negocio. La devolución siempre se registra en la caja de hoy; una caja cerrada no se toca.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Toggle::make('acepta_devoluciones')
                            ->label('Aceptar devoluciones')
                            ->live()
                            ->columnSpanFull(),

                        TextInput::make('devolucion_plazo_dias')
                            ->label('Plazo máximo (días desde la venta)')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(3650)
                            ->placeholder('Sin límite')
                            ->visible(fn (Get $get): bool => (bool) $get('acepta_devoluciones')),

                        TextInput::make('devolucion_monto_supervisor')
                            ->label('Necesita supervisor a partir de')
                            ->numeric()
                            ->minValue(0)
                            ->prefix('RD$')
                            ->placeholder('Nunca')
                            ->helperText('Por encima de este monto, solo un usuario con el permiso "Autorizar devoluciones" puede registrarla.')
                            ->visible(fn (Get $get): bool => (bool) $get('acepta_devoluciones')),

                        CheckboxList::make('devolucion_reembolsos')
                            ->label('Cómo se le puede devolver el dinero al cliente')
                            ->options(collect(FormaReembolso::cases())->mapWithKeys(fn (FormaReembolso $f) => [$f->value => $f->etiqueta()]))
                            ->helperText('Si la venta fue a crédito, primero se rebaja lo que el cliente debe; solo el resto se reembolsa.')
                            ->required(fn (Get $get): bool => (bool) $get('acepta_devoluciones'))
                            ->visible(fn (Get $get): bool => (bool) $get('acepta_devoluciones'))
                            ->columnSpanFull(),
                    ]),

                Section::make('Inventario por sucursal')
                    ->description('Cómo entra y se mueve la mercancía entre localidades y sucursales.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        Toggle::make('compras_a_recepcion')
                            ->label('Las compras entran a la localidad de recepción')
                            ->helperText('Encendido: toda compra entra a "Recibo" y alguien la ubica en el almacén. Apagado: entra directo a la localidad de venta.')
                            ->columnSpanFull(),
                        Toggle::make('requisicion_sucursal_requiere_aprobacion')
                            ->label('Las requisiciones entre sucursales requieren aprobación')
                            ->helperText('Encendido: un encargado las aprueba antes de que el almacén pueda despachar. Dentro de la misma sucursal nunca llevan aprobación.')
                            ->columnSpanFull(),
                        TextInput::make('dias_alerta_recepcion')
                            ->label('Avisar si hay mercancía en recepción sin ubicar por más de (días)')
                            ->numeric()->integer()->minValue(1)->maxValue(60)->required(),
                    ]),

                Section::make('Delivery')
                    ->description('Cuándo devuelve el motorista el dinero que cobra.')
                    ->columnSpanFull()
                    ->visible(fn () => Filament::getTenant()?->tieneModulo(Modulo::VENTAS_DELIVERY) ?? false)
                    ->schema([
                        Toggle::make('delivery_rendir_cada_entrega')
                            ->label('El motorista rinde el dinero de cada entrega al volver')
                            ->helperText('Encendido: al regresar entrega el efectivo de lo que cobró y la caja lo recibe ("Recibir dinero" en Ventas → Delivery); no se le puede asignar otro delivery mientras deba dinero. Apagado: se queda con el efectivo y lo entrega todo al cuadrar el turno.')
                            ->columnSpanFull(),
                    ]),

                Section::make('Control antirrobo')
                    ->description('A partir de cuánto, por persona y por día, el sistema avisa al dueño. Los faltantes de caja y de requisiciones avisan siempre.')
                    ->columnSpanFull()
                    ->columns(2)
                    ->schema([
                        TextInput::make('antirrobo_umbral_anulaciones')->label('Anulaciones de ventas por día')->numeric()->integer()->minValue(1)->required(),
                        TextInput::make('antirrobo_umbral_devoluciones')->label('Devoluciones de clientes por día')->numeric()->integer()->minValue(1)->required(),
                        TextInput::make('antirrobo_umbral_descuentos')->label('Descuentos dados por día')->numeric()->prefix('RD$')->minValue(0)->required(),
                        TextInput::make('antirrobo_umbral_ajustes')->label('Salidas por ajuste o merma por día')->numeric()->prefix('RD$')->minValue(0)->required(),
                    ]),

                Section::make('Punto de venta')
                    ->description('Apariencia del POS.')
                    ->columnSpanFull()
                    ->schema([
                        ColorPicker::make('color_accent_pos')
                            ->label('Color accent del POS')
                            ->helperText('Color principal que se usa en el POS (botones, tabs, badges).')
                            ->columnSpanFull(),
                    ]),

                Section::make('Textos en documentos impresos')
                    ->description('Texto propio para cada documento: políticas, garantía, plazos de retiro, cuentas bancarias, etc. Déjalo en blanco para no imprimir nada.')
                    ->columnSpanFull()
                    ->collapsible()
                    ->schema(fn () => $this->camposTextosDocumentos()),
            ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        // Los documentos de módulos apagados no están en el formulario: se conservan sus textos.
        $data['textos_documentos'] = array_replace_recursive(
            $this->empresa()->config()->textos_documentos ?? [],
            $data['textos_documentos'] ?? [],
        );

        $this->empresa()->config()->update($data);

        Notification::make()->title('Configuración guardada')->success()->send();
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label('Guardar')
                            ->submit('save')
                            ->keyBindings(['mod+s']),
                    ]),
                ]),
        ]);
    }

    /** @return array<int, Section> */
    private function camposTextosDocumentos(): array
    {
        return collect(DocumentoImpreso::cases())
            ->filter(fn (DocumentoImpreso $doc) => $doc->disponiblePara($this->empresa()))
            ->map(fn (DocumentoImpreso $doc) => Section::make($doc->etiqueta())
                ->compact()
                ->collapsible()
                ->collapsed()
                ->schema([
                    Textarea::make("textos_documentos.{$doc->value}.pie")
                        ->label('Pie del documento')
                        ->helperText($doc->ayudaPie())
                        ->rows(3)
                        ->maxLength(1000),
                    ...collect($doc->camposExtra())->map(
                        fn (string $etiqueta, string $campo) => Textarea::make("textos_documentos.{$doc->value}.{$campo}")
                            ->label($etiqueta)
                            ->rows(3)
                            ->maxLength(1000)
                    )->values()->all(),
                ]))
            ->values()
            ->all();
    }

    private function empresa(): Empresa
    {
        /** @var Empresa */
        return Filament::getTenant();
    }
}
