<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\MotivoMovimientoCaja;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MovimientoCaja extends Model
{
    protected $table = 'movimientos_caja';

    protected $fillable = [
        'empresa_id', 'arqueo_caja_id', 'user_id', 'autorizado_por', 'tipo', 'motivo', 'monto', 'concepto',
    ];

    protected $casts = [
        'motivo' => MotivoMovimientoCaja::class,
        'monto' => 'decimal:2',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function arqueo(): BelongsTo
    {
        return $this->belongsTo(ArqueoCaja::class, 'arqueo_caja_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function autorizador(): BelongsTo
    {
        return $this->belongsTo(User::class, 'autorizado_por');
    }

    public function esSalida(): bool
    {
        return $this->tipo === 'salida';
    }
}
