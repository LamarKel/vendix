<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DetalleDespacho extends Model
{
    protected $fillable = ['despacho_id', 'detalle_venta_id', 'cantidad'];

    protected $casts = ['cantidad' => 'decimal:3'];

    public function despacho(): BelongsTo
    {
        return $this->belongsTo(Despacho::class);
    }

    public function detalleVenta(): BelongsTo
    {
        return $this->belongsTo(DetalleVenta::class);
    }
}
