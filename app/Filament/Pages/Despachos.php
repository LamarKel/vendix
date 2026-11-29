<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Enums\EstadoDespacho;
use App\Enums\EstadoVenta;
use App\Enums\Modulo;
use App\Filament\Concerns\RestringidoPorModulo;
use App\Models\Despacho;
use App\Models\Empresa;
use App\Models\Venta;
use App\Services\DespachoService;
use App\Support\MensajeError;
use BackedEnum;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Collection;
use Livewire\Attributes\Locked;
use UnitEnum;

/**
 * Patio/almacén de ferretería: facturas cobradas con mercancía por entregar. Se despacha por
 * partes y cada salida imprime su conduce (CD-000001) para que firme quien recibe.
 */
class Despachos extends Page
{
    use RestringidoPorModulo;

    protected string $view = 'filament.pages.despachos';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBoxArrowDown;

    protected static string|UnitEnum|null $navigationGroup = 'Ventas';

    protected static ?int $navigationSort = 7;

    protected static ?string $navigationLabel = 'Despachos';

    protected static ?string $title = 'Despachos (pendiente de entrega)';

    protected static ?string $slug = 'despachos';

    public string $busqueda = '';

    #[Locked]
    public ?int $ventaId = null;

    /** @var array<int|string, string> detalle_venta_id => cantidad a despachar ahora */
    public array $cantidades = [];

    public string $tipo = 'retiro';

    public string $recibe = '';

    public string $chofer = '';

    public string $vehiculo = '';

    public string $direccion = '';

    public string $notas = '';

    public string $ncfParaDespacho = '';

    public static function modulo(): Modulo
    {
        return Modulo::VENTAS_DESPACHOS;
    }

    public static function puedeAccederPorPermiso(): bool
    {
        return (bool) auth()->user()?->can('despachos.ver');
    }

    private function empresa(): Empresa
    {
        return Filament::getTenant();
    }

    public function puedeDespachar(): bool
    {
        return (bool) auth()->user()?->can('despachos.despachar');
    }

    /** @return Collection<int, Venta> */
    public function pendientes(): Collection
    {
        $q = Venta::query()
            ->where('empresa_id', $this->empresa()->id)
            ->whereIn('estado_despacho', [EstadoDespacho::PENDIENTE->value, EstadoDespacho::PARCIAL->value])
            ->where('estado', '!=', EstadoVenta::ANULADA->value)
            ->with('cliente:id,nombre,telefono,direccion')
            ->withCount('despachos')
            ->oldest('fecha');

        $texto = trim($this->busqueda);
        if ($texto !== '') {
            $q->where(fn ($w) => $w->where('ncf', 'ilike', "%{$texto}%")
                ->orWhereHas('cliente', fn ($c) => $c->where('nombre', 'ilike', "%{$texto}%"))
                ->orWhere('id', ctype_digit($texto) ? (int) $texto : 0));
        }

        return $q->limit(50)->get();
    }

    public function ventaSeleccionada(): ?Venta
    {
        return $this->ventaId === null ? null : Venta::query()
            ->where('empresa_id', $this->empresa()->id)
            ->with(['cliente', 'despachos' => fn ($q) => $q->latest('id'), 'despachos.user:id,name'])
            ->find($this->ventaId);
    }

    /** @return Collection<int, array<string, mixed>> */
    public function lineas(): Collection
    {
        $venta = $this->ventaSeleccionada();

        return $venta ? app(DespachoService::class)->lineas($venta) : collect();
    }

    public function seleccionar(int $ventaId): void
    {
        $venta = Venta::where('empresa_id', $this->empresa()->id)->whereNotNull('estado_despacho')->find($ventaId);
        if ($venta === null) {
            return;
        }

        $this->ventaId = $venta->id;
        $this->cantidades = [];
        $this->tipo = 'retiro';
        $this->recibe = (string) ($venta->cliente?->nombre ?? '');
        $this->direccion = (string) ($venta->cliente?->direccion ?? '');
        $this->chofer = $this->vehiculo = $this->notas = '';
    }

    public function cerrarSeleccion(): void
    {
        $this->ventaId = null;
        $this->cantidades = [];
    }

    /** Llena todas las líneas con lo que queda pendiente. */
    public function todoLoPendiente(): void
    {
        $this->cantidades = $this->lineas()
            ->filter(fn ($l) => bccomp($l['pendiente'], '0', 3) > 0)
            ->mapWithKeys(fn ($l) => [$l['detalle_id'] => rtrim(rtrim($l['pendiente'], '0'), '.')])
            ->all();
    }

    public function despachar(): void
    {
        if ($this->ventaId === null) {
            return;
        }

        try {
            $despacho = app(DespachoService::class)->despachar($this->empresa(), $this->ventaId, $this->cantidades, [
                'tipo' => $this->tipo,
                'recibe' => $this->recibe,
                'chofer' => $this->chofer,
                'vehiculo' => $this->vehiculo,
                'direccion' => $this->direccion,
                'notas' => $this->notas,
            ], auth()->user());
        } catch (\Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();

            return;
        }

        Notification::make()->title('Conduce '.$despacho->numero().' listo')->success()->send();
        $this->dispatch('abrir-conduce', url: route('despachos.pdf', $despacho));

        $this->cantidades = [];
        if ($despacho->venta->fresh()->estado_despacho === EstadoDespacho::COMPLETO) {
            $this->ventaId = null;
        }
    }

    /** Una factura hecha sin marcar "se despacha después". */
    public function mandarADespacho(): void
    {
        $texto = trim($this->ncfParaDespacho);
        $venta = Venta::where('empresa_id', $this->empresa()->id)
            ->where(fn ($q) => $q->where('ncf', $texto)->orWhere('id', ctype_digit($texto) ? (int) $texto : 0))
            ->first();

        if ($venta === null) {
            Notification::make()->title('No encontré esa factura (NCF o número).')->danger()->send();

            return;
        }

        try {
            app(DespachoService::class)->marcarParaDespacho($this->empresa(), $venta->id, auth()->user());
        } catch (\Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();

            return;
        }

        $this->ncfParaDespacho = '';
        $this->seleccionar($venta->id);
    }

    /** @return Collection<int, Despacho> */
    public function recientes(): Collection
    {
        return Despacho::query()
            ->where('empresa_id', $this->empresa()->id)
            ->with(['venta:id,ncf,cliente_id', 'venta.cliente:id,nombre', 'user:id,name'])
            ->withCount('detalles')
            ->latest('id')
            ->limit(15)
            ->get();
    }
}
