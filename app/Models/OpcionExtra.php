<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\UnidadIngrediente;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

class OpcionExtra extends Model
{
    protected $table = 'opciones_extra';

    protected $fillable = ['grupo_extra_id', 'nombre', 'precio', 'producto_id', 'cantidad', 'unidad', 'orden', 'activa'];

    protected $casts = [
        'precio' => 'decimal:2', 'cantidad' => 'decimal:3', 'unidad' => UnidadIngrediente::class, 'orden' => 'integer', 'activa' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::saving(function (self $opcion): void {
            if ($opcion->producto_id === null) {
                $opcion->cantidad = $opcion->unidad = null;

                return;
            }

            $producto = Producto::withoutGlobalScopes()->find($opcion->producto_id);

            if ($producto === null || (int) $producto->empresa_id !== (int) $opcion->grupo?->empresa_id) {
                throw new InvalidArgumentException('Ese producto no pertenece a esta empresa.');
            }

            $base = UnidadIngrediente::tryFrom((string) $producto->unidad_base) ?? UnidadIngrediente::UNIDAD;
            $opcion->cantidad ??= 1;
            $opcion->unidad ??= $base;

            if (! $opcion->unidad->convertible($base)) {
                throw new InvalidArgumentException("«{$producto->nombre}» se lleva por {$producto->unidad_base}: escoge otra unidad.");
            }
        });
    }

    public function grupo(): BelongsTo
    {
        return $this->belongsTo(GrupoExtra::class, 'grupo_extra_id');
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
