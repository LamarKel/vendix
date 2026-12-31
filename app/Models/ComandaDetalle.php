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
        'nota', 'extras', 'incluye', 'envio', 'enviado_en', 'anulado_en', 'anulado_por', 'motivo_anulacion', 'cuenta', 'pedido_en',
    ];

    protected $casts = [
        'cantidad' => 'decimal:3',
        'precio_unitario' => 'decimal:2',
        'extras' => 'array',
        'incluye' => 'array',
        'envio' => 'integer',
        'cuenta' => 'integer',
        'enviado_en' => 'datetime',
        'pedido_en' => 'datetime',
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

    /** Iguala el mismo plato pedido igual (tamaño, extras, nota): para juntar lo que se dividió. */
    public function claveDePlato(): string
    {
        return json_encode([$this->producto_id, $this->presentacion_id, (string) $this->precio_unitario, $this->extras, $this->incluye, $this->nota]);
    }

    /** "Queso extra, Tocineta" o null. */
    public function extrasTexto(): ?string
    {
        return $this->extras ? implode(', ', array_column($this->extras, 'nombre')) : null;
    }

    /** "2", "1/3" (compartido entre tres), "1 1/2". */
    public function cantidadTexto(): string
    {
        $entero = (int) $this->cantidad;
        $resto = (float) $this->cantidad - $entero;

        if ($resto > 0.0015) {
            for ($n = 2; $n <= 20; $n++) {
                $k = (int) round($resto * $n);

                // 1/3 se guarda como 0.333 y 0.334.
                if ($k > 0 && $k < $n && abs($resto - $k / $n) < 0.0015) {
                    return ($entero > 0 ? $entero.' ' : '')."{$k}/{$n}";
                }
            }
        }

        return rtrim(rtrim((string) $this->cantidad, '0'), '.');
    }
}
