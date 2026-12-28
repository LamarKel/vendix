<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\FormaPago;
use App\Enums\ModoImpresionPos;
use App\Enums\ModuloImpresion;
use App\Enums\Modulo;
use App\Enums\TipoComanda;
use App\Enums\TipoVenta;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Models\ArqueoCaja;
use App\Models\AreaRestaurante;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\TurnoDelivery;
use App\Services\ArqueoCajaService;
use App\Services\ComandaService;
use App\Services\DeliveryService;
use App\Services\ExtrasService;
use App\Services\Impresion\ImpresionComandaService;
use App\Services\Impresion\ImpresionService;
use App\Services\PlanoService;
use App\Support\ComprobanteVenta;
use App\Support\DocumentoComanda;
use App\Support\MensajeError;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Support\Enums\Width;
use Filament\Support\Exceptions\Halt;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Throwable;
use UnitEnum;

/**
 * Pantalla de trabajo del restaurante, completa (sin menú lateral, como el POS táctil): solo el plano
 * del local. La cuenta sale al tocar una mesa; al agregar productos, el menú con fotos ocupa la
 * pantalla. Con mesas.administrar el plano se edita ahí mismo (PlanoService). Las reglas de la cuenta
 * viven en ComandaService.
 */
class Mesas extends Page
{
    use RestringidoPorModulo;

    protected string $view = 'filament.pages.mesas';

    protected static string $layout = 'filament-panels::components.layout.base';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSquares2x2;

    protected static string|UnitEnum|null $navigationGroup = 'Restaurante';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Mesas';

    protected static ?string $title = 'Mesas';

    protected static ?string $slug = 'mesas';

    /** Pestaña de las órdenes sin mesa (para llevar y delivery). */
    public const ZONA_ORDENES = 'ordenes';

    /** Id del área, o ZONA_ORDENES. */
    public string $zona = '';

    /** Mesa libre tocada, a la espera de "Abrir mesa". */
    public ?int $mesaId = null;

    public ?int $comandaId = null;

    public bool $agregando = false;

    public bool $editando = false;

    /** Plato tocado que tiene extras: se elige antes de agregarlo. @var array{producto: int, presentacion: ?int}|null */
    public ?array $eligiendo = null;

    public ?int $categoriaId = null;

    public string $busqueda = '';

    public static function modulo(): Modulo
    {
        return Modulo::RESTAURANTE;
    }

    public static function puedeAccederPorPermiso(): bool
    {
        $u = auth()->user();

        return (bool) ($u?->can('comandas.tomar') || $u?->can('comandas.cobrar'));
    }

    public function mount(): void
    {
        $this->zona = (string) ($this->areas()->first()?->id ?? self::ZONA_ORDENES);
    }

    // ---------------------------------------------------------------- Consultas

    private function empresa(): Empresa
    {
        return Filament::getTenant();
    }

    public function nombreNegocio(): string
    {
        return (string) ($this->empresa()->nombre_comercial ?: $this->empresa()->razon_social);
    }

    /** @return Collection<int, AreaRestaurante> */
    public function areas(): Collection
    {
        return AreaRestaurante::query()
            ->where('empresa_id', $this->empresa()->id)
            ->where('activa', true)
            ->orderBy('orden')->orderBy('id')
            ->get();
    }

    /** @return Collection<int, Mesa> */
    public function mesas(): Collection
    {
        return Mesa::query()
            ->where('empresa_id', $this->empresa()->id)
            ->where('area_restaurante_id', (int) $this->zona)
            // Una mesa desactivada con la cuenta abierta sigue saliendo hasta que se cobre.
            ->where(fn (Builder $q) => $q->where('activa', true)->orWhereHas('comandaViva')->orWhereHas('comandaUnida'))
            ->with(['comandaViva', 'comandaUnida.mesa:id,nombre'])
            ->orderBy('id')
            ->get();
    }

    /** @return Collection<int, Comanda> Para llevar y delivery sin cobrar. */
    public function ordenes(): Collection
    {
        return Comanda::query()
            ->where('empresa_id', $this->empresa()->id)
            ->vivas()
            ->where('tipo', '!=', TipoComanda::MESA->value)
            ->orderBy('id')
            ->get();
    }

    public function comanda(): ?Comanda
    {
        if ($this->comandaId === null) {
            return null;
        }

        return Comanda::query()
            ->where('empresa_id', $this->empresa()->id)
            ->vivas()
            ->with(['mesa.area', 'mesasUnidas', 'mesero:id,name', 'detalles'])
            ->find($this->comandaId);
    }

    public function mesaLibre(): ?Mesa
    {
        return $this->mesaId === null ? null : Mesa::query()
            ->where('empresa_id', $this->empresa()->id)->libres()
            ->find($this->mesaId);
    }

    /** @return Collection<int, Categoria> */
    public function categorias(): Collection
    {
        return Categoria::query()
            ->where('empresa_id', $this->empresa()->id)
            ->where('activo', true)
            ->whereHas('productos', fn (Builder $q) => $q->vendibles())
            ->orderBy('nombre')
            ->get();
    }

    /**
     * Menú: un botón por producto, o uno por presentación cuando tiene varias (los tamaños).
     *
     * @return Collection<int, array{producto_id: int, presentacion_id: ?int, nombre: string, detalle: ?string, precio: string, imagen: ?string}>
     */
    public function menu(): Collection
    {
        $texto = trim($this->busqueda);

        return Producto::query()
            ->where('empresa_id', $this->empresa()->id)
            ->vendibles()
            ->where('tipo_venta', '!=', TipoVenta::PESADO->value)
            ->where('codigo', '!=', DeliveryService::CODIGO_ENVIO)
            ->when($this->categoriaId !== null && $texto === '', fn (Builder $q) => $q->where('categoria_id', $this->categoriaId))
            ->when($texto !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                ->whereLikeSinAcentos('nombre', $texto)
                ->orWhere('codigo', 'ilike', '%'.addcslashes($texto, '%_\\').'%')))
            ->with(['presentaciones' => fn ($q) => $q->where('activa', true)->orderByDesc('es_base')->orderBy('precio')])
            ->orderBy('nombre')
            ->limit(80)
            ->get()
            ->flatMap(function (Producto $p) {
                $imagen = $p->imagen ? Storage::disk('public')->url($p->imagen) : null;

                if ($p->presentaciones->count() < 2) {
                    return [['imagen' => $imagen, 'producto_id' => $p->id, 'presentacion_id' => null, 'nombre' => $p->nombre, 'detalle' => null,
                        'precio' => (string) ($p->presentaciones->firstWhere('es_base', true)?->precio ?? $p->precio)]];
                }

                return $p->presentaciones->map(fn ($pr) => ['imagen' => $imagen, 'producto_id' => $p->id, 'presentacion_id' => $pr->id,
                    'nombre' => $p->nombre, 'detalle' => $pr->nombre, 'precio' => (string) $pr->precio])->all();
            });
    }

    public function puede(string $permiso): bool
    {
        return (bool) auth()->user()?->can($permiso);
    }

    private function arqueo(): ?ArqueoCaja
    {
        return app(ArqueoCajaService::class)->arqueoAbiertoDe((int) auth()->id(), $this->empresa());
    }

    // ---------------------------------------------------------------- Navegación

    public function verZona(string $zona): void
    {
        $this->zona = $zona;
        $this->soltar();
    }

    public function tocarMesa(int $mesaId): void
    {
        $mesa = Mesa::where('empresa_id', $this->empresa()->id)->with(['comandaViva', 'comandaUnida'])->find($mesaId);
        $this->soltar();
        $this->comandaId = $mesa?->cuenta()?->id;
        $this->mesaId = $this->comandaId === null ? $mesa?->id : null;
    }

    public function verOrden(int $comandaId): void
    {
        $this->soltar();
        $this->comandaId = $comandaId;
    }

    public function verMenu(bool $ver = true): void
    {
        $this->agregando = $ver;
        $this->eligiendo = null;
        $this->busqueda = '';
        $this->categoriaId = null;
    }

    /** Vuelve al plano limpio. */
    public function cerrarCuenta(): void
    {
        $this->soltar();
    }

    private function soltar(): void
    {
        $this->editando = false;
        $this->comandaId = $this->mesaId = null;
        $this->verMenu(false);
    }

    // ---------------------------------------------------------------- Plano

    public function area(): ?AreaRestaurante
    {
        return $this->zona === self::ZONA_ORDENES ? null : AreaRestaurante::query()
            ->where('empresa_id', $this->empresa()->id)->find((int) $this->zona);
    }

    public function editarPlano(): void
    {
        $this->soltar();
        $this->editando = $this->area() !== null && $this->puede('mesas.administrar');
    }

    /** Lo que recibe el editor del navegador al abrirse. */
    public function datosPlano(): array
    {
        $area = $this->area();

        return ['mesas' => app(PlanoService::class)->mesas($area), 'elementos' => $area->elementos ?? []];
    }

    /**
     * @param  array<int, mixed>  $mesas
     * @param  array<int, mixed>  $elementos
     */
    public function guardarPlano(array $mesas, array $elementos): bool
    {
        try {
            app(PlanoService::class)->guardar($this->empresa(), (int) $this->zona, auth()->user(), $mesas, $elementos);
        } catch (Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();

            return false;
        }

        $this->editando = false;
        Notification::make()->title('Plano guardado')->success()->send();

        return true;
    }

    public function nuevaAreaAction(): Action
    {
        return Action::make('nuevaArea')
            ->label('Nueva área')
            ->color('gray')
            ->visible(fn (): bool => $this->puede('mesas.administrar'))
            ->modalWidth(Width::Small)
            ->modalSubmitActionLabel('Crear y dibujar')
            ->schema([
                TextInput::make('nombre')->label('Nombre')->placeholder('Salón, Terraza, Segundo piso')->required()->maxLength(60)
                    ->unique(AreaRestaurante::class, 'nombre', modifyRuleUsing: fn ($rule) => $rule->where('empresa_id', $this->empresa()->id))
                    ->validationMessages(['unique' => 'Ya existe un área con ese nombre.']),
            ])
            ->action(function (array $data): void {
                $area = AreaRestaurante::create(['empresa_id' => $this->empresa()->id, 'nombre' => trim($data['nombre']), 'orden' => $this->areas()->max('orden') + 1]);
                $this->zona = (string) $area->id;
                $this->editarPlano();
            });
    }

    // ---------------------------------------------------------------- Orden

    public function abrirMesa(int $comensales = 1): void
    {
        $comanda = $this->intentar(fn (ComandaService $s) => $s->abrirMesa($this->empresa(), (int) $this->mesaId, auth()->user(), $comensales));

        if ($comanda !== null) {
            $this->mesaId = null;
            $this->comandaId = $comanda->id;
            $this->verMenu();
        }
    }

    /** Toque en el menú: si el plato tiene extras se pregunta; si no, se agrega de una vez. */
    public function tocarPlato(int $productoId, ?int $presentacionId = null): void
    {
        $this->eligiendo = ['producto' => $productoId, 'presentacion' => $presentacionId];

        if ($this->plato() === null) {
            $this->agregar($productoId, $presentacionId);
        }
    }

    /** @return array{producto_id: int, presentacion_id: ?int, nombre: string, precio: string, grupos: Collection}|null */
    public function plato(): ?array
    {
        $producto = $this->eligiendo === null ? null : Producto::query()
            ->where('empresa_id', $this->empresa()->id)->vendibles()->find((int) ($this->eligiendo['producto'] ?? 0));
        $grupos = $producto === null ? collect() : app(ExtrasService::class)->grupos($this->empresa(), $producto);

        if ($grupos->isEmpty()) {
            return null;
        }

        $id = $this->eligiendo['presentacion'] ?? null;
        $tamano = $id === null ? $producto->presentacionBase() : $producto->presentaciones()->where('activa', true)->find((int) $id);

        return [
            'producto_id' => $producto->id, 'presentacion_id' => $id === null ? null : $tamano?->id,
            'nombre' => $producto->nombre.($id !== null && $tamano !== null ? " - {$tamano->nombre}" : ''),
            'precio' => (string) ($tamano?->precio ?? $producto->precio), 'grupos' => $grupos,
        ];
    }

    /** @param array<int, mixed> $opciones */
    public function agregar(int $productoId, ?int $presentacionId = null, array $opciones = [], string $nota = ''): void
    {
        $detalle = $this->intentar(fn (ComandaService $s) => $s->agregar($this->empresa(), (int) $this->comandaId, auth()->user(), $productoId, $presentacionId, $opciones, $nota));

        if ($detalle !== null) {
            $this->eligiendo = null;
        }
    }

    public function sumar(int $detalleId, int $delta): void
    {
        $this->intentar(fn (ComandaService $s) => $s->cambiarCantidad($this->empresa(), (int) $this->comandaId, auth()->user(), $detalleId, $delta < 0 ? -1 : 1));
    }

    public function anotar(int $detalleId, string $nota): void
    {
        $this->intentar(fn (ComandaService $s) => $s->anotar($this->empresa(), (int) $this->comandaId, auth()->user(), $detalleId, $nota));
    }

    public function enviar(): void
    {
        $envio = $this->intentar(fn (ComandaService $s) => $s->enviar($this->empresa(), (int) $this->comandaId, auth()->user()));

        if ($envio !== null) {
            $this->verMenu(false);
            $this->imprimirCocina($this->comanda(), $envio);
        }
    }

    /** Otra copia del último envío (se trabó el papel, se perdió la comanda...). */
    public function reimprimir(): void
    {
        $comanda = $this->comanda();

        if ($comanda !== null && $comanda->ultimo_envio > 0 && $this->puede('comandas.tomar')) {
            $this->imprimirCocina($comanda, $comanda->ultimo_envio, true);
        }
    }

    public function imprimirCuenta(): void
    {
        $comanda = $this->intentar(fn (ComandaService $s) => $s->pedirCuenta($this->empresa(), (int) $this->comandaId, auth()->user()));

        if ($comanda !== null) {
            $this->mandarAImprimir($comanda, DocumentoComanda::cuenta($comanda), route('comandas.imprimir', [$comanda, 'cuenta']), 'Cuenta impresa');
        }
    }

    // ---------------------------------------------------------------- Acciones con formulario

    public function nuevaOrdenAction(): Action
    {
        return Action::make('nuevaOrden')
            ->label('Nueva orden')
            ->icon(Heroicon::OutlinedPlus)
            ->visible(fn (): bool => $this->puede('comandas.tomar'))
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Tomar orden')
            ->schema([
                Select::make('tipo')->label('Tipo')->required()->live()->native(false)->selectablePlaceholder(false)
                    ->options([TipoComanda::LLEVAR->value => 'Para llevar', TipoComanda::DELIVERY->value => 'Delivery'])
                    ->default(TipoComanda::LLEVAR->value),
                TextInput::make('cliente_nombre')->label('Cliente')->required()->maxLength(120),
                TextInput::make('telefono')->label('Teléfono')->tel()->maxLength(30),
                Textarea::make('direccion')->label('Dirección')->rows(2)->maxLength(255)->minLength(3)
                    ->required(fn (Get $get): bool => $get('tipo') === TipoComanda::DELIVERY->value)
                    ->visible(fn (Get $get): bool => $get('tipo') === TipoComanda::DELIVERY->value),
            ])
            ->action(function (array $data): void {
                $comanda = $this->intentar(fn (ComandaService $s) => $s->abrirOrden($this->empresa(), TipoComanda::from($data['tipo']), auth()->user(), $data), detener: true);
                $this->zona = self::ZONA_ORDENES;
                $this->soltar();
                $this->comandaId = $comanda->id;
                $this->verMenu();
            });
    }

    public function moverAction(): Action
    {
        return Action::make('mover')
            ->label('Mover de mesa')
            ->link()->color('gray')
            ->modalWidth(Width::Small)
            ->modalSubmitActionLabel('Mover')
            ->schema([
                Select::make('mesa_id')->label('Mesa libre')->required()->searchable()
                    ->options(fn (): array => Mesa::query()
                        ->where('empresa_id', $this->empresa()->id)->libres()->with('area')->orderBy('area_restaurante_id')->orderBy('id')->get()
                        ->mapWithKeys(fn (Mesa $m) => [$m->id => "{$m->area->nombre} · Mesa {$m->nombre}"])->all()),
            ])
            ->action(function (array $data): void {
                $comanda = $this->intentar(fn (ComandaService $s) => $s->mover($this->empresa(), (int) $this->comandaId, auth()->user(), (int) $data['mesa_id']), detener: true);
                $this->zona = (string) $comanda->mesa->area_restaurante_id;
                Notification::make()->title("Cuenta movida a la mesa {$comanda->mesa->nombre}")->success()->send();
            });
    }

    public function unirAction(): Action
    {
        return Action::make('unir')
            ->label('Unir mesa')
            ->link()->color('gray')
            ->modalHeading(fn (): string => 'Unir a '.$this->comanda()?->titulo())
            ->modalDescription('Todo queda en una sola cuenta. Si la otra mesa ya tenía cuenta, sus artículos pasan a esta y después no se pueden separar.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Unir')
            ->schema([
                Select::make('mesas')->label('Mesas')->multiple()->required()->searchable()->native(false)
                    ->options(function (): array {
                        $mesas = Mesa::query()->where('empresa_id', $this->empresa()->id)->where('activa', true)
                            ->with(['area', 'comandaViva', 'comandaUnida'])->orderBy('area_restaurante_id')->orderBy('id')->get()
                            ->reject(fn (Mesa $m) => $m->cuenta()?->id === $this->comandaId);
                        $nombre = fn (Mesa $m): string => "{$m->area->nombre} · Mesa {$m->nombre}";

                        return array_filter([
                            'Libres' => $mesas->filter(fn (Mesa $m) => $m->cuenta() === null)->mapWithKeys(fn (Mesa $m) => [$m->id => $nombre($m)])->all(),
                            'Con cuenta abierta' => $mesas->filter(fn (Mesa $m) => $m->cuenta() !== null)
                                ->mapWithKeys(fn (Mesa $m) => [$m->id => $nombre($m).' (RD$ '.number_format((float) $m->cuenta()->total, 2).')'])->all(),
                        ]);
                    }),
            ])
            ->action(function (array $data): void {
                $comanda = $this->intentar(fn (ComandaService $s) => $s->unir($this->empresa(), (int) $this->comandaId, auth()->user(), $data['mesas']), detener: true);
                Notification::make()->title("{$comanda->titulo()}: una sola cuenta")->success()->send();
            });
    }

    public function separarAction(): Action
    {
        return Action::make('separar')
            ->label('Separar mesa')
            ->link()->color('gray')
            ->modalDescription('La mesa queda libre. Lo pedido se queda en esta cuenta.')
            ->modalWidth(Width::Small)
            ->modalSubmitActionLabel('Separar')
            ->schema([
                Select::make('mesa_id')->label('Mesa')->required()->native(false)
                    ->options(fn (): array => $this->comanda()?->mesasUnidas->mapWithKeys(fn (Mesa $m) => [$m->id => "Mesa {$m->nombre}"])->all() ?? []),
            ])
            ->action(function (array $data): void {
                $mesa = $this->intentar(fn (ComandaService $s) => $s->separar($this->empresa(), (int) $this->comandaId, auth()->user(), (int) $data['mesa_id']), detener: true);
                Notification::make()->title("Mesa {$mesa->nombre} libre")->success()->send();
            });
    }

    public function anularLineaAction(): Action
    {
        return Action::make('anularLinea')
            ->label('Anular')
            ->link()->color('danger')
            ->modalHeading('Anular producto enviado')
            ->modalDescription('Queda registrado quién lo anuló y por qué. Sale un aviso en cocina.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Anular')
            ->schema([
                TextInput::make('motivo')->label('Motivo')->required()->minLength(3)->maxLength(255),
                $this->campoPreparado(),
            ])
            ->action(function (array $data, array $arguments): void {
                $detalle = $this->intentar(fn (ComandaService $s) => $s->anularLinea($this->empresa(), (int) $this->comandaId, auth()->user(), (int) ($arguments['linea'] ?? 0), $data['motivo'], (bool) ($data['preparado'] ?? false)), detener: true);

                if ($detalle->envio > 0) {
                    $comanda = $this->comanda();
                    $this->mandarAImprimir($comanda, DocumentoComanda::anulacion($comanda, $detalle),
                        route('comandas.imprimir', [$comanda, 'anulacion', 'linea' => $detalle->id]), 'Producto anulado');
                }
            });
    }

    private function campoPreparado(): Toggle
    {
        return Toggle::make('preparado')
            ->label('La cocina ya lo preparó')
            ->helperText('Los ingredientes que se gastaron salen como merma.')
            ->visible(fn (): bool => $this->empresa()->controlaIngredientes());
    }

    public function cancelarAction(): Action
    {
        return Action::make('cancelar')
            ->label('Cancelar cuenta')
            ->link()->color('danger')
            ->modalDescription('La cuenta se cierra sin venta.')
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Cancelar cuenta')
            ->modalCancelActionLabel('Volver')
            ->schema([
                TextInput::make('motivo')->label('Motivo')->maxLength(255)
                    ->required(fn (): bool => (bool) $this->comanda()?->detalles->contains(fn ($d) => $d->envio > 0)),
                $this->campoPreparado()->visible(fn (): bool => $this->empresa()->controlaIngredientes()
                    && (bool) $this->comanda()?->detalles->contains(fn ($d) => $d->envio > 0 && ! $d->anulado())),
            ])
            ->action(function (array $data): void {
                $this->intentar(fn (ComandaService $s) => $s->cancelar($this->empresa(), (int) $this->comandaId, auth()->user(), (string) ($data['motivo'] ?? ''), (bool) ($data['preparado'] ?? false)), detener: true);
                $this->soltar();
                Notification::make()->title('Cuenta cancelada')->success()->send();
            });
    }

    public function abrirCajaAction(): Action
    {
        return Action::make('abrirCaja')
            ->label('Abrir caja')
            ->visible(fn (): bool => $this->puede('comandas.cobrar') && $this->arqueo() === null)
            ->modalWidth(Width::Small)
            ->schema([TextInput::make('fondo')->label('Fondo inicial')->prefix('RD$')->numeric()->minValue(0)->maxValue(999999)->default('0')->required()])
            ->action(function (array $data): void {
                try {
                    app(ArqueoCajaService::class)->abrir((string) $data['fondo'], (int) auth()->id(), $this->empresa());
                } catch (Throwable $e) {
                    Notification::make()->title(MensajeError::para($e))->danger()->send();

                    return;
                }
                Notification::make()->title('Caja abierta')->success()->send();
            });
    }

    public function cobrarAction(): Action
    {
        $efectivo = fn (Get $get): bool => FormaPago::tryFrom((string) $get('forma_pago'))?->incluyeEfectivo() ?? false;
        $mixto = fn (Get $get): bool => $get('forma_pago') === FormaPago::MIXTO->value;
        $total = fn (): float => (float) ($this->comanda()?->total ?? 0);
        $esDelivery = fn (): bool => $this->comanda()?->tipo === TipoComanda::DELIVERY;

        return Action::make('cobrar')
            ->label('Cobrar')
            ->color('primary')
            ->extraAttributes(['class' => 'w-full'])
            ->visible(fn (): bool => $this->puede('comandas.cobrar') && $this->arqueo() !== null)
            ->modalHeading(fn (): string => 'Cobrar '.$this->comanda()?->titulo())
            ->modalDescription(fn (): string => 'Total: RD$ '.number_format($total(), 2))
            ->modalWidth(Width::Medium)
            ->modalSubmitActionLabel('Cobrar')
            ->schema([
                Select::make('forma_pago')->label('Forma de pago')->required()->live()->native(false)->selectablePlaceholder(false)
                    ->options(collect(FormaPago::cases())->mapWithKeys(fn (FormaPago $f) => [$f->value => $f->etiqueta()]))
                    ->default(FormaPago::EFECTIVO->value),
                TextInput::make('tarjeta')->label('En tarjeta')->prefix('RD$')->numeric()->minValue(0)->required()
                    ->live(onBlur: true)->visible($mixto),
                TextInput::make('efectivo')->label('Efectivo recibido')->prefix('RD$')->numeric()->minValue(0)->required()
                    ->live(debounce: 400)->visible($efectivo)
                    ->helperText(function (Get $get) use ($total, $mixto): ?string {
                        if (! is_numeric($get('efectivo'))) {
                            return null;
                        }
                        $dif = (float) $get('efectivo') + ($mixto($get) ? (float) $get('tarjeta') : 0) - $total();

                        return ($dif < 0 ? 'Faltan RD$ ' : 'Devuelta: RD$ ').number_format(abs($dif), 2);
                    }),
                Select::make('comprobante')->label('Comprobante')->native(false)
                    ->options(fn (): array => ComprobanteVenta::opciones($this->empresa()))
                    ->default(fn (): ?string => ComprobanteVenta::porDefecto($this->empresa()))
                    ->selectablePlaceholder(false),
                Select::make('cliente_id')->label('Cliente')->placeholder('Al portador')->searchable()
                    ->helperText('Solo hace falta para factura de crédito fiscal.')
                    ->getSearchResultsUsing(fn (string $search): array => Cliente::query()
                        ->where('empresa_id', $this->empresa()->id)->where('activo', true)
                        ->where(fn (Builder $q) => $q->whereLikeSinAcentos('nombre', $search)
                            ->orWhere('documento', 'ilike', '%'.addcslashes($search, '%_\\').'%'))
                        ->orderBy('nombre')->limit(20)->pluck('nombre', 'id')->all())
                    ->getOptionLabelUsing(fn ($value): ?string => Cliente::where('empresa_id', $this->empresa()->id)->find($value)?->nombre),
                Select::make('turno_id')->label('Motorista')->native(false)->visible($esDelivery)
                    ->placeholder('Sin motorista asignado')
                    ->helperText('Salen los que tienen el delivery abierto en Ventas, Delivery.')
                    ->options(fn (): array => TurnoDelivery::query()->where('empresa_id', $this->empresa()->id)->where('estado', 'abierto')
                        ->with('motorista:id,name')->orderBy('abierto_en')->get()
                        ->mapWithKeys(fn (TurnoDelivery $t) => [$t->id => $t->motorista?->name])->all())
                    ->live(),
                Toggle::make('cobra_motorista')->label('El motorista cobra al entregar')->default(true)
                    ->visible(fn (Get $get): bool => $esDelivery() && filled($get('turno_id'))),
            ])
            ->action(function (array $data): void {
                $comanda = $this->comanda();
                $r = $this->intentar(fn (ComandaService $s) => $s->cobrar($this->empresa(), (int) $this->comandaId, auth()->user(), $data), detener: true);
                $this->soltar();

                if ($r['envio'] !== null) {
                    $this->imprimirCocina($comanda->refresh(), $r['envio']);
                }

                $venta = $r['venta'];
                $previsualizar = ($this->arqueo()?->caja?->modo_impresion_pos ?? $this->empresa()->config()->modo_impresion_pos) === ModoImpresionPos::PREVISUALIZAR;
                $impresion = app(ImpresionService::class);
                $this->despachar(
                    $impresion->imprimirTicket($venta, $previsualizar ? null : $impresion->resolverImpresora(ModuloImpresion::FACTURACION, auth()->user())),
                    'Venta '.($venta->ncf ?? '#'.$venta->id).' cobrada'.((float) $venta->vuelto > 0 ? '. Devuelta: RD$ '.number_format((float) $venta->vuelto, 2) : ''),
                );
            });
    }

    // ---------------------------------------------------------------- Ayudas

    /**
     * Ejecuta una operación del servicio y convierte cualquier fallo en un aviso legible. Con
     * $detener, el formulario se queda abierto para corregir.
     */
    private function intentar(Closure $operacion, bool $detener = false): mixed
    {
        try {
            return $operacion(app(ComandaService::class));
        } catch (Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();

            if ($detener) {
                throw new Halt;
            }

            return null;
        }
    }

    private function imprimirCocina(Comanda $comanda, int $envio, bool $copia = false): void
    {
        $this->mandarAImprimir($comanda, DocumentoComanda::cocina($comanda, $envio, $copia),
            route('comandas.imprimir', [$comanda, 'cocina', 'envio' => $envio, 'copia' => $copia ? 1 : 0]), 'Comanda enviada a cocina');
    }

    private function mandarAImprimir(Comanda $comanda, DocumentoComanda $documento, string $url, string $titulo): void
    {
        $servicio = app(ImpresionComandaService::class);
        $this->despachar($servicio->imprimir($comanda, $documento, $servicio->impresora($this->empresa(), auth()->user(), $documento->tipo), $url), $titulo);
    }

    /** @param array<string, mixed> $resultado */
    private function despachar(array $resultado, string $titulo): void
    {
        if ($resultado['modo'] === 'agente') {
            $this->dispatch('imprimir-agente', ...[...$resultado['agente'], 'url' => $resultado['url']]);
        } elseif ($resultado['modo'] === 'navegador') {
            $this->dispatch('abrir-ticket', url: $resultado['url']);
        }

        $aviso = Notification::make()->title($titulo);

        if ($resultado['exito']) {
            $aviso->success()->send();

            return;
        }

        $aviso->body($resultado['error'])->danger()->persistent()
            ->actions([Action::make('navegador')->label('Imprimir por navegador')->url($resultado['url'], shouldOpenInNewTab: true)->button()])
            ->send();
    }
}
