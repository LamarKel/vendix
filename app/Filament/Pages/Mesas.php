<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\ModoImpresionPos;
use App\Enums\Modulo;
use App\Enums\ModuloImpresion;
use App\Enums\TipoComanda;
use App\Enums\TipoVenta;
use App\Filament\Concerns\RegistraMovimientosDeCaja;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Models\AreaRestaurante;
use App\Models\ArqueoCaja;
use App\Models\Caja as CajaRegistradora;
use App\Models\Categoria;
use App\Models\Cliente;
use App\Models\Comanda;
use App\Models\ComandaDetalle;
use App\Models\Empresa;
use App\Models\Mesa;
use App\Models\Producto;
use App\Models\TurnoDelivery;
use App\Services\ArqueoCajaService;
use App\Services\ComandaService;
use App\Services\DeliveryService;
use App\Services\ExtrasService;
use App\Services\Impresion\GavetaService;
use App\Services\Impresion\ImpresionComandaService;
use App\Services\Impresion\ImpresionService;
use App\Services\PlanoService;
use App\Services\PromocionService;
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
use Livewire\Attributes\Locked;
use RuntimeException;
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
    use RegistraMovimientosDeCaja;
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

    public bool $cobrando = false;

    /** Repartiendo la cuenta de la mesa en varias. */
    public bool $dividiendo = false;

    /** Qué parte de una cuenta dividida se está cobrando. */
    public ?int $cuentaCobro = null;

    /** Entre cuántos se paga (una sola factura); 0 = paga uno. */
    public int $personasCobro = 0;

    public bool $viendoCaja = false;

    /** Cuadre que se enseña antes de cerrar la caja. @var array<string, mixed>|null */
    #[Locked]
    public ?array $revision = null;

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

    /** Productos con una oferta que vale ahora mismo => su nombre, para que el mesero la ofrezca. @return array<int, string> */
    public function ofertasDeHoy(): array
    {
        $ofertas = [];
        foreach (app(PromocionService::class)->vigentes($this->empresa()) as $promocion) {
            foreach ($promocion->productos as $producto) {
                $ofertas[$producto->id] = $promocion->nombre;
            }
        }

        return $ofertas;
    }

    /** @return array<string, string> nombre de la oferta => descuento */
    public function ofertasDe(Comanda $comanda): array
    {
        return app(ComandaService::class)->totales($comanda)['ofertas'];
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
        $this->editando = $this->cobrando = $this->dividiendo = false;
        $this->cuentaCobro = null;
        $this->personasCobro = 0;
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

    /** $cuenta: solo esa parte, si la cuenta está dividida. */
    public function imprimirCuenta(?int $cuenta = null): void
    {
        $comanda = $this->intentar(fn (ComandaService $s) => $s->pedirCuenta($this->empresa(), (int) $this->comandaId, auth()->user()));

        if ($comanda !== null) {
            $cuenta = $comanda->dividida() ? $cuenta : null;
            $documento = DocumentoComanda::cuenta($comanda, $cuenta);

            if ($documento->lineas !== []) {
                $this->mandarAImprimir($comanda, $documento, route('comandas.imprimir', [$comanda, 'cuenta', ...($cuenta ? ['cuenta' => $cuenta] : [])]), 'Cuenta enviada a la impresora');
            }
        }
    }

    // ---------------------------------------------------------------- Dividir la cuenta

    public function abrirDivision(): void
    {
        $comanda = $this->comanda();
        $this->dividiendo = $comanda !== null && ! $comanda->dividida() && $comanda->tipo !== TipoComanda::DELIVERY && $this->puede('comandas.dividir');
    }

    /** Cada unidad por separado, para tocarla. @return array<int, array{linea: int, texto: string, precio: string}> */
    public function unidadesPorDividir(Comanda $comanda): array
    {
        return $comanda->detalles->whereNull('anulado_en')->flatMap(fn (ComandaDetalle $d) => array_map(fn (string $u): array => [
            'linea' => $d->id,
            'texto' => ($u === '1' ? '' : (clone $d)->setAttribute('cantidad', $u)->cantidadTexto().' x ').$d->descripcion.($d->extras ? ' + '.$d->extrasTexto() : ''),
            'precio' => number_format((float) $d->precio_unitario * (float) $u, 2),
        ], ComandaService::unidades($d)))->values()->all();
    }

    /** @param array<int, mixed> $reparto viene del navegador: lo valida ComandaService::dividir() */
    public function dividir(array $reparto): void
    {
        if ($this->intentar(fn (ComandaService $s) => $s->dividir($this->empresa(), (int) $this->comandaId, auth()->user(), $reparto)) !== null) {
            $this->dividiendo = false;
        }
    }

    public function quitarDivision(): void
    {
        $this->intentar(fn (ComandaService $s) => $s->quitarDivision($this->empresa(), (int) $this->comandaId, auth()->user()));
    }

    /** Partes iguales: una sola factura que pagan entre varios. */
    public function cobrarEntre(int $personas): void
    {
        $this->dividiendo = false;
        $this->abrirCobro();
        $this->personasCobro = $this->cobrando ? max(2, min(ComandaService::MAX_CUENTAS, $personas)) : 0;
    }

    /** @return array<int, string> cuenta => total */
    public function totalesPorCuenta(Comanda $comanda): array
    {
        return app(ComandaService::class)->totalesPorCuenta($comanda);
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
            ->modalDescription('Queda registrado quién lo anuló y por qué. Sale un aviso donde se prepara.')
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
                    $this->imprimirAreas($comanda, DocumentoComanda::anulacionPorArea($comanda, $detalle), ['anulacion', 'linea' => $detalle->id], 'Producto anulado', 'Producto anulado');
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

    // ---------------------------------------------------------------- Caja

    /** Para RegistraMovimientosDeCaja. */
    public function arqueoAbierto(): ?ArqueoCaja
    {
        return $this->arqueo();
    }

    /** Abre la ventana de la caja: el fondo si está cerrada; efectivo y cierre si está abierta. */
    public function verCaja(): void
    {
        $this->viendoCaja = $this->puede('comandas.cobrar');
        $this->revision = null;
    }

    /** @return Collection<int, CajaRegistradora> */
    public function cajasRegistradoras(): Collection
    {
        return app(ArqueoCajaService::class)->cajasRegistradoras($this->empresa());
    }

    /** El turno siempre queda en una caja registradora. @param mixed $fondo y $cajaId vienen del navegador */
    public function abrirCaja($fondo, $cajaId = null): void
    {
        if (! $this->puede('comandas.cobrar')) {
            return;
        }

        try {
            if (! is_numeric($fondo) || (float) $fondo < 0 || (float) $fondo > 999999) {
                throw new RuntimeException('Escribe el fondo con el que abres la caja.');
            }
            $servicio = app(ArqueoCajaService::class);
            $caja = $servicio->cajaParaAbrir($this->empresa(), is_numeric($cajaId) ? (int) $cajaId : null);
            $servicio->abrir((string) $fondo, (int) auth()->id(), $this->empresa(), $caja);
        } catch (Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();

            return;
        }

        $this->viendoCaja = false;
        $this->pulsarGaveta();
        $this->abrirCobro();
        Notification::make()->title("Turno abierto en {$caja->nombre}")->success()->send();
    }

    /** Cuentas sin cobrar, para avisar antes de cerrar la caja. */
    public function cuentasAbiertas(): int
    {
        return Comanda::query()->where('empresa_id', $this->empresa()->id)->vivas()->count();
    }

    /**
     * Ya contó: le enseña lo que debe haber. true = pasar a la revisión.
     *
     * @param  array<int|string, mixed>  $billetes  denominación => cantidad
     * @param  mixed  $total  solo si no se contó por billetes
     */
    public function revisarCierre(array $billetes, $total = null): bool
    {
        $this->revision = $this->conMiCaja($billetes, $total, fn (ArqueoCaja $arqueo, string $efectivo, ?array $conteo): array => app(ArqueoCajaService::class)
            ->revisarCierre($arqueo, $efectivo, (int) auth()->id(), conteoBilletes: $conteo));

        return $this->revision !== null;
    }

    /**
     * Cierra la caja de quien está usando la pantalla (nunca la de otro).
     *
     * @param  array<int|string, mixed>  $billetes
     * @param  mixed  $total
     */
    public function cerrarCaja(array $billetes, $total = null): void
    {
        $cerrado = $this->conMiCaja($billetes, $total, fn (ArqueoCaja $arqueo, string $efectivo, ?array $conteo): ArqueoCaja => app(ArqueoCajaService::class)
            ->cerrar($arqueo, $efectivo, null, (int) auth()->id(), conteoBilletes: $conteo));

        if ($cerrado === null) {
            return;
        }

        $this->viendoCaja = $this->cobrando = false;
        $this->revision = null;
        $dif = (float) $cerrado->diferencia;
        Notification::make()
            ->title('Caja cerrada')
            ->body($dif == 0.0 ? 'Cuadró exacto.' : ($dif > 0 ? 'Sobran RD$ ' : 'Faltan RD$ ').number_format(abs($dif), 2))
            ->status($dif == 0.0 ? 'success' : 'warning')
            ->persistent()
            ->actions([
                Action::make('imprimirCierre')->label('Imprimir cierre')->button()
                    ->url(route('arqueos-caja.pdf', $cerrado), shouldOpenInNewTab: true),
            ])
            ->send();
    }

    /** Valida lo contado (viene del navegador) y ejecuta sobre la caja propia; null = no se pudo y ya se avisó. */
    /** Dar menudo o contar el dinero: abre sin cobrar, y queda anotado para el dueño. */
    public function abrirGaveta(): void
    {
        $arqueo = $this->arqueo();

        if ($arqueo === null || ! $this->puede('comandas.cobrar') || ! $this->tieneGaveta()) {
            return;
        }

        $arqueo->increment('gaveta_sin_venta');
        $this->pulsarGaveta();
    }

    private function conMiCaja(array $billetes, mixed $total, callable $hacer): mixed
    {
        $arqueo = $this->arqueo();

        if ($arqueo === null || ! $this->puede('comandas.cobrar')) {
            return null;
        }

        try {
            if ($total !== null && (! is_numeric($total) || (float) $total < 0 || (float) $total > 99999999)) {
                throw new RuntimeException('Escribe el efectivo que contaste.');
            }

            return $hacer($arqueo, (string) ($total ?? '0'), $total !== null ? null : array_map(fn ($v): int => is_numeric($v) ? (int) $v : 0, $billetes));
        } catch (Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();

            return null;
        }
    }

    // ---------------------------------------------------------------- Cobro

    /** Pantalla de cobro con sus propios números: en una tablet el teclado del sistema tapa media pantalla. */
    public function puedeCobrar(): bool
    {
        return $this->puede('comandas.cobrar') && $this->arqueo() !== null;
    }

    public function abrirCobro(?int $cuenta = null): void
    {
        if ($this->comandaId !== null && $this->puedeCobrar()) {
            $this->intentar(fn (ComandaService $s) => $s->actualizarTotal($this->empresa(), (int) $this->comandaId));
        }

        $comanda = $this->comanda();
        $this->cuentaCobro = $comanda?->dividida() ? $cuenta : null;
        $this->personasCobro = 0;
        // Dividida: se cobra cuenta por cuenta.
        $this->cobrando = $this->puedeCobrar() && $comanda !== null && (! $comanda->dividida() || isset($this->totalesPorCuenta($comanda)[$cuenta]));
    }

    /** @return array{comprobantes: array<string, string>, comprobante: ?string, motoristas: array<int, string>} */
    public function datosCobro(Comanda $comanda): array
    {
        return [
            'comprobantes' => ComprobanteVenta::opciones($this->empresa()),
            'comprobante' => ComprobanteVenta::porDefecto($this->empresa()),
            'motoristas' => $comanda->tipo !== TipoComanda::DELIVERY ? [] : TurnoDelivery::query()
                ->where('empresa_id', $this->empresa()->id)->where('estado', 'abierto')
                ->with('motorista:id,name')->orderBy('abierto_en')->get()
                ->mapWithKeys(fn (TurnoDelivery $t) => [$t->id => $t->motorista?->name])->all(),
        ];
    }

    /** @return array<int, array{id: int, nombre: string, documento: ?string}> */
    public function buscarClientes(string $texto): array
    {
        $texto = trim($texto);

        if (! $this->puede('comandas.cobrar') || mb_strlen($texto) < 2) {
            return [];
        }

        return Cliente::query()
            ->where('empresa_id', $this->empresa()->id)->where('activo', true)
            ->where(fn (Builder $q) => $q->whereLikeSinAcentos('nombre', $texto)
                ->orWhere('documento', 'ilike', '%'.addcslashes($texto, '%_\\').'%'))
            ->orderBy('nombre')->limit(20)->get(['id', 'nombre', 'documento'])
            ->map(fn (Cliente $c) => $c->only(['id', 'nombre', 'documento']))->all();
    }

    /** @param array<string, mixed> $pago viene del navegador: ComandaService y VentaService validan montos, cliente y motorista */
    public function cobrar(array $pago): void
    {
        $comanda = $this->comanda();
        $dato = fn (string $clave): ?string => is_scalar($pago[$clave] ?? null) && $pago[$clave] !== '' ? (string) $pago[$clave] : null;
        $comprobante = $dato('comprobante');

        $r = $comanda === null ? null : $this->intentar(function (ComandaService $s) use ($pago, $dato, $comprobante): array {
            if ($comprobante !== null && ! array_key_exists($comprobante, ComprobanteVenta::opciones($this->empresa()))) {
                throw new RuntimeException('Ese comprobante ya no está disponible. Elige otro.');
            }

            return $s->cobrar($this->empresa(), (int) $this->comandaId, auth()->user(), [
                'cuenta' => $this->cuentaCobro, 'pagos' => is_array($pago['pagos'] ?? null) ? $pago['pagos'] : [],
                'forma_pago' => (string) $dato('forma_pago'), 'efectivo' => $dato('efectivo'), 'tarjeta' => $dato('tarjeta'), 'aprobacion' => $dato('aprobacion'),
                'comprobante' => $comprobante, 'cliente_id' => $dato('cliente_id') === null ? null : (int) $dato('cliente_id'),
                'turno_id' => $dato('turno_id') === null ? null : (int) $dato('turno_id'),
                'cobra_motorista' => (bool) ($pago['cobra_motorista'] ?? false),
            ]);
        });

        if ($r === null) {
            return;
        }

        // Quedan otras partes por cobrar: la cuenta de la mesa sigue a la vista.
        $this->cobrando = false;
        $this->cuentaCobro = null;

        if ($this->comanda() === null) {
            $this->soltar();
        }

        if ($r['envio'] !== null) {
            $this->imprimirCocina($comanda->refresh(), $r['envio']);
        }

        $venta = $r['venta'];

        // Antes que la factura, que puede esperar la firma del e-CF.
        if (app(GavetaService::class)->tocaAbrirla($venta)) {
            $this->pulsarGaveta();
        }

        $previsualizar = ($this->arqueo()?->caja?->modo_impresion_pos ?? $this->empresa()->config()->modo_impresion_pos) === ModoImpresionPos::PREVISUALIZAR;
        $impresion = app(ImpresionService::class);
        $this->despachar(
            $impresion->imprimirTicket($venta, $previsualizar ? null : $impresion->resolverImpresora(ModuloImpresion::FACTURACION, auth()->user())),
            'Factura '.$venta->referencia().' cobrada'.((float) $venta->vuelto > 0 ? '. Devuelta: RD$ '.number_format((float) $venta->vuelto, 2) : ''),
        );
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
        $this->imprimirAreas($comanda, DocumentoComanda::cocinaPorArea($comanda, $envio, $copia), ['cocina', 'envio' => $envio, 'copia' => $copia ? 1 : 0],
            'Comanda enviada', 'Pedido anotado. Esto no sale en comanda: entrégalo tú.');
    }

    /**
     * @param  array<int, DocumentoComanda>  $documentos  un papel por área
     * @param  array<int|string, mixed>  $ruta
     */
    private function imprimirAreas(Comanda $comanda, array $documentos, array $ruta, string $titulo, string $sinPapel): void
    {
        if ($documentos === []) {
            Notification::make()->title($sinPapel)->success()->send();

            return;
        }

        $resultados = app(ImpresionComandaService::class)->imprimirPorArea($comanda, $this->empresa(), auth()->user(), $documentos,
            fn (string $areas): string => route('comandas.imprimir', [$comanda, ...$ruta, 'areas' => $areas]));

        foreach ($resultados as $r) {
            $nombres = count($documentos) === 1 && $r['areas'] === [null] ? [] : array_map(fn (?string $a) => $a ?? 'Cocina', $r['areas']);
            $this->despachar($r, $titulo.($nombres === [] ? '' : ': '.implode(', ', $nombres)));
        }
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
        } elseif ($resultado['modo'] === 'tablet') {
            $this->dispatch('imprimir-tablet');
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
