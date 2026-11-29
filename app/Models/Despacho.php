<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Conduce: una salida de mercancía de una venta ya cobrada. */
class Despacho extends Model
{
    protected $fillable = [
        'empresa_id', 'venta_id', 'secuencia', 'tipo', 'recibe', 'chofer', 'vehiculo', 'direccion', 'notas', 'user_id',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(DetalleDespacho::class);
    }

    public function numero(): string
    {
        return 'CD-'.str_pad((string) $this->secuencia, 6, '0', STR_PAD_LEFT);
    }

    public function esEnvio(): bool
    {
        return $this->tipo === 'envio';
    }
}
