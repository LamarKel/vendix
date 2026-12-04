<?php

namespace App\Models;

use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Observers\ProductoObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

#[ObservedBy(ProductoObserver::class)]
class Producto extends Model
{
    use HasFactory;
    use LogsActivity;

    protected $fillable = [
        'empresa_id', 'codigo', 'codigo_barra', 'nombre', 'descripcion', 'imagen', 'tipo', 'categoria_id',
        'costo', 'precio', 'tasa_itbis', 'controla_stock',
        'stock', 'stock_minimo', 'activo',
        'tipo_venta', 'unidad_base', 'precio_por_peso', 'margen_ganancia',
    ];

    protected $casts = [
        'tipo' => TipoProducto::class,
        'tasa_itbis' => TasaItbis::class,
        'tipo_venta' => TipoVenta::class,
        'controla_stock' => 'boolean',
        'activo' => 'boolean',
        'costo' => 'decimal:2',
        'precio' => 'decimal:2',
        'stock' => 'decimal:3',
        'stock_minimo' => 'decimal:3',
        'precio_por_peso' => 'decimal:2',
        'margen_ganancia' => 'decimal:2',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function categoria(): BelongsTo
    {
        return $this->belongsTo(Categoria::class);
    }

    public function detalleVentas(): HasMany
    {
        return $this->hasMany(DetalleVenta::class);
    }

    public function detalleCompras(): HasMany
    {
        return $this->hasMany(DetalleCompra::class);
    }

    public function movimientosInventario(): HasMany
    {
        return $this->hasMany(MovimientoInventario::class);
    }

    public function proveedores(): BelongsToMany
    {
        return $this->belongsToMany(Proveedor::class, 'producto_proveedor')
            ->using(ProductoProveedor::class)
            ->withPivot(['es_principal', 'costo_referencia', 'codigo_proveedor'])
            ->withTimestamps();
    }

    public function proveedorPrincipal(): ?Proveedor
    {
        return $this->proveedores()->wherePivot('es_principal', true)->first();
    }

    public function presentaciones(): HasMany
    {
        return $this->hasMany(ProductoPresentacion::class);
    }

    public function presentacionBase(): ?ProductoPresentacion
    {
        return $this->presentaciones()->where('es_base', true)->first();
    }

    public function scopeBajoMinimo(Builder $query): Builder
    {
        return $query->where('controla_stock', true)
            ->whereColumn('stock', '<=', 'stock_minimo');
    }

    public function scopeProductos(Builder $query): Builder
    {
        return $query->where('tipo', TipoProducto::PRODUCTO->value);
    }

    public function scopeServicios(Builder $query): Builder
    {
        return $query->where('tipo', TipoProducto::SERVICIO->value);
    }

    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['codigo', 'codigo_barra', 'nombre', 'imagen', 'tipo', 'categoria_id', 'costo', 'precio', 'tasa_itbis', 'controla_stock', 'stock_minimo', 'activo', 'tipo_venta', 'unidad_base', 'precio_por_peso'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('Productos');
    }

    /**
     * Busca por nombre (sin acentos), código o código de barras (del producto o de una
     * presentación). Es la búsqueda de todo selector de productos.
     */
    public function scopeBuscarTexto(Builder $query, string $texto): Builder
    {
        $texto = trim($texto);

        return $query->where(fn (Builder $q) => $q
            ->whereLikeSinAcentos('nombre', $texto)
            ->orWhere('codigo', 'ilike', "%{$texto}%")
            ->orWhere('codigo_barra', 'ilike', "%{$texto}%")
            ->orWhereHas('presentaciones', fn (Builder $p) => $p->where('codigo_barra', 'ilike', "%{$texto}%")));
    }

    /** Texto que se muestra en un selector: nombre y, si tiene, su código de barras. */
    public function etiquetaSelector(): string
    {
        return $this->codigo_barra ? "{$this->nombre} · {$this->codigo_barra}" : $this->nombre;
    }

    /** [id => "Nombre · código de barras"] de la consulta dada, ordenado por nombre. */
    public static function opcionesSelector(Builder $query, ?int $limite = null): array
    {
        return $query->orderBy('nombre')
            ->when($limite, fn (Builder $q) => $q->limit($limite))
            ->get(['id', 'nombre', 'codigo_barra'])
            ->mapWithKeys(fn (self $p) => [$p->id => $p->etiquetaSelector()])
            ->all();
    }
}
