<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Números de NCF apartados en el VPS para que una PC de respaldo facture sin internet. */
class BloqueNcfRespaldo extends Model
{
    protected $table = 'bloques_ncf_respaldo';

    protected $fillable = ['id', 'empresa_id', 'nodo_respaldo_id', 'tipo_comprobante', 'prefijo', 'desde', 'hasta', 'usado_hasta', 'vencimiento', 'estado'];

    protected $casts = [
        'desde' => 'integer',
        'hasta' => 'integer',
        'usado_hasta' => 'integer',
        'vencimiento' => 'date',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function nodo(): BelongsTo
    {
        return $this->belongsTo(NodoRespaldo::class, 'nodo_respaldo_id');
    }

    /** Cuántos números quedan sin usar. */
    public function disponibles(): int
    {
        $siguiente = $this->usado_hasta === null ? $this->desde : $this->usado_hasta + 1;

        return max(0, $this->hasta - $siguiente + 1);
    }
}
