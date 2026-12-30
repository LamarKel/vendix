<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoTrabajoImpresion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Un papel en la cola de la tablet. Ver App\Services\Impresion\ColaImpresionService. */
class TrabajoImpresion extends Model
{
    protected $table = 'trabajos_impresion';

    protected $fillable = [
        'empresa_id', 'impresora_id', 'user_id', 'tablet_impresion_id', 'titulo', 'datos', 'estado', 'intentos', 'error',
        'disponible_en', 'vence_en', 'tomado_en', 'impreso_en',
    ];

    protected $hidden = ['datos'];

    protected $casts = [
        'estado' => EstadoTrabajoImpresion::class,
        'intentos' => 'integer',
        'disponible_en' => 'datetime',
        'vence_en' => 'datetime',
        'tomado_en' => 'datetime',
        'impreso_en' => 'datetime',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function impresora(): BelongsTo
    {
        return $this->belongsTo(Impresora::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function tablet(): BelongsTo
    {
        return $this->belongsTo(TabletImpresion::class, 'tablet_impresion_id');
    }
}
