<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ComandaDetalle extends Model
{
    protected $table = 'comanda_detalles';

    protected $fillable = [
        'comanda_id', 'producto_id', 'presentacion_id', 'descripcion', 'cantidad', 'precio_unitario',
        'nota', 'extras', 'incluye', 'envio', 'enviado_en', 'anulado_en', 'anulado_por', 'motivo_anulacion',
    ];

    protected $casts = [
        'cantidad' => 'decimal:3',
        'precio_unitario' => 'decimal:2',
        'extras' => 'array',
        'incluye' => 'array',
        'envio' => 'integer',
        'enviado_en' => 'datetime',
        'anulado_en' => 'datetime',
    ];

    public function comanda(): BelongsTo
    {
        return $this->belongsTo(Comanda::class);
    }

    public function producto(): BelongsTo
    {
        return $this->belongsTo(Producto::class);
    }

    public function anuladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'anulado_por');
    }

    public function enviado(): bool
    {
        return $this->envio !== null;
    }

    public function anulado(): bool
    {
        return $this->anulado_en !== null;
    }

    public function importe(): string
    {
        return bcmul((string) $this->precio_unitario, (string) $this->cantidad, 2);
    }

    /** "Queso extra, Tocineta" o null. */
    public function extrasTexto(): ?string
    {
        return $this->extras ? implode(', ', array_column($this->extras, 'nombre')) : null;
    }

    public function cantidadTexto(): string
    {
        return rtrim(rtrim((string) $this->cantidad, '0'), '.');
    }
}
