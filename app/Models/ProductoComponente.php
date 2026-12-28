<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UnidadIngrediente;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * Parte de un producto: lo que trae un combo (tipo combo) o un ingrediente de su receta (tipo
 * receta). Quien los rebaja del inventario al vender es App\Services\ConsumoService.
 */
class ProductoComponente extends Model
{
    public const COMBO = 'combo';

    public const RECETA = 'receta';

    protected $table = 'producto_componentes';

    protected $fillable = [
        'empresa_id', 'producto_id', 'tipo', 'componente_id', 'presentacion_id', 'componente_presentacion_id', 'cantidad', 'unidad',
    ];

    protected $casts = ['cantidad' => 'decimal:3', 'unidad' => UnidadIngrediente::class];

    protected static function booted(): void
    {
        // Los ids vienen del formulario: todo tiene que ser de la misma empresa y sin ciclos.
        static::saving(function (self $parte): void {
            $producto = Producto::withoutGlobalScopes()->find($parte->producto_id);
            $componente = Producto::withoutGlobalScopes()->find($parte->componente_id);
            $parte->unidad ??= UnidadIngrediente::UNIDAD;

            if ($producto === null || $componente === null
                || (int) $producto->empresa_id !== (int) $parte->empresa_id
                || (int) $componente->empresa_id !== (int) $parte->empresa_id) {
                throw new InvalidArgumentException('Ese producto no pertenece a esta empresa.');
            }

            if ($producto->id === $componente->id) {
                throw new InvalidArgumentException("«{$producto->nombre}» no puede llevarse a sí mismo.");
            }

            if (bccomp((string) $parte->cantidad, '0', 3) <= 0) {
                throw new InvalidArgumentException("La cantidad de «{$componente->nombre}» debe ser mayor que cero.");
            }

            foreach (['presentacion_id' => $producto, 'componente_presentacion_id' => $componente] as $campo => $dueno) {
                if ($parte->{$campo} !== null && ! ProductoPresentacion::where('producto_id', $dueno->id)->whereKey($parte->{$campo})->exists()) {
                    throw new InvalidArgumentException("Ese tamaño no es de «{$dueno->nombre}».");
                }
            }

            if ($parte->tipo === self::COMBO) {
                if ($componente->es_insumo) {
                    throw new InvalidArgumentException("«{$componente->nombre}» es un ingrediente: va en la receta, no en el combo.");
                }

                if ($componente->partes()->where('tipo', self::COMBO)->exists() || self::where('tipo', self::COMBO)->where('componente_id', $producto->id)->exists()) {
                    throw new InvalidArgumentException('Un combo no puede llevar otro combo.');
                }

                return;
            }

            if (! $componente->controla_stock) {
                throw new InvalidArgumentException("«{$componente->nombre}» no lleva inventario: no se puede usar en una receta.");
            }

            if (! $parte->unidad->convertible(UnidadIngrediente::tryFrom((string) $componente->unidad_base) ?? UnidadIngrediente::UNIDAD)) {
                throw new InvalidArgumentException("«{$componente->nombre}» se lleva por {$componente->unidad_base}: escoge otra unidad en la receta.");
            }
        });

        // Un plato con receta o un combo no lleva existencia propia: se mueve lo que lo compone.
        static::saved(fn (self $parte) => Producto::withoutGlobalScopes()->whereKey($parte->producto_id)->where('controla_stock', true)->update(['controla_stock' => false]));
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function componente(): BelongsTo
    {
        return $this->belongsTo(Producto::class, 'componente_id');
    }

    public function presentacion(): BelongsTo
    {
        return $this->belongsTo(ProductoPresentacion::class, 'presentacion_id');
    }

    public function componentePresentacion(): BelongsTo
    {
        return $this->belongsTo(ProductoPresentacion::class, 'componente_presentacion_id');
    }

    /** "2 x Papas fritas - Grande", como sale en la comanda. */
    public function texto(): string
    {
        $tamano = $this->componentePresentacion;

        return rtrim(rtrim((string) $this->cantidad, '0'), '.').' x '.$this->componente->nombre
            .($tamano !== null && ! $tamano->es_base ? " - {$tamano->nombre}" : '');
    }
}
