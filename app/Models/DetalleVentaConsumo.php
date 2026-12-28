<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Lo que una línea vendida sacó del inventario por combo, receta o extra, en la unidad del producto. */
class DetalleVentaConsumo extends Model
{
    protected $table = 'detalle_venta_consumos';

    protected $fillable = ['detalle_venta_id', 'producto_id', 'cantidad'];

    protected $casts = ['cantidad' => 'decimal:3'];

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }
}
