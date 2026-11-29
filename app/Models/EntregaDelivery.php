<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoEntrega;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EntregaDelivery extends Model
{
    protected $table = 'entregas_delivery';

    protected $fillable = [
        'empresa_id', 'venta_id', 'turno_delivery_id', 'estado', 'cliente_nombre', 'telefono', 'direccion',
        'cobra_motorista', 'salio_en', 'entregado_en',
    ];

    protected $casts = [
        'estado' => EstadoEntrega::class,
        'cobra_motorista' => 'boolean',
        'salio_en' => 'datetime',
        'entregado_en' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    public function turno(): BelongsTo
    {
        return $this->belongsTo(TurnoDelivery::class, 'turno_delivery_id');
    }
}
