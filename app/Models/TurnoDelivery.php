<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class TurnoDelivery extends Model
{
    protected $table = 'turnos_delivery';

    protected $fillable = [
        'empresa_id', 'motorista_id', 'abierto_por', 'arqueo_caja_id', 'fondo', 'estado', 'abierto_en',
        'cerrado_en', 'cerrado_por', 'arqueo_cierre_id', 'efectivo_esperado', 'efectivo_contado',
        'diferencia', 'conteo_billetes', 'notas',
    ];

    protected $casts = [
        'fondo' => 'decimal:2',
        'efectivo_esperado' => 'decimal:2',
        'efectivo_contado' => 'decimal:2',
        'diferencia' => 'decimal:2',
        'conteo_billetes' => 'array',
        'abierto_en' => 'datetime',
        'cerrado_en' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function motorista(): BelongsTo
    {
        return $this->belongsTo(User::class, 'motorista_id');
    }

    public function abiertoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'abierto_por');
    }

    public function cerradoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cerrado_por');
    }

    public function entregas(): HasMany
    {
        return $this->hasMany(EntregaDelivery::class);
    }

    public function estaAbierto(): bool
    {
        return $this->estado === 'abierto';
    }
}
