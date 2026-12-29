<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use App\Models\AreaComanda;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Categoría y producto: en qué área sale en la comanda (area_comanda_id) o si no sale (sin_comanda). */
trait TieneAreaDeComanda
{
    public function initializeTieneAreaDeComanda(): void
    {
        $this->mergeFillable(['area_comanda_id', 'sin_comanda', 'salida_comanda']);
        $this->mergeCasts(['sin_comanda' => 'boolean']);
    }

    public function areaComanda(): BelongsTo
    {
        return $this->belongsTo(AreaComanda::class);
    }

    /** Las dos columnas en un solo campo de formulario: id del área, 'ninguna' o null (no elegido). */
    protected function salidaComanda(): Attribute
    {
        return Attribute::make(
            get: fn (): int|string|null => $this->sin_comanda ? 'ninguna' : $this->area_comanda_id,
            set: fn (mixed $valor): array => [
                'sin_comanda' => $valor === 'ninguna',
                'area_comanda_id' => is_numeric($valor) ? (int) $valor : null,
            ],
        );
    }

    /** -1 = no sale; id del área; null = no dice nada (decide quien sigue). */
    public function destinoPropio(): ?int
    {
        return match (true) {
            (bool) $this->sin_comanda => -1,
            (bool) $this->areaComanda?->activa => $this->areaComanda->id,
            default => null,
        };
    }
}
