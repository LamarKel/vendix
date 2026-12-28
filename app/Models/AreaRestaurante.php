<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Salón, terraza, barra... Agrupa las mesas en pestañas. */
class AreaRestaurante extends Model
{
    protected $table = 'areas_restaurante';

    protected $fillable = ['empresa_id', 'nombre', 'orden', 'activa', 'elementos'];

    protected $casts = ['activa' => 'boolean', 'orden' => 'integer', 'elementos' => 'array'];

    protected $attributes = ['activa' => true, 'orden' => 0, 'elementos' => '[]'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function mesas(): HasMany
    {
        return $this->hasMany(Mesa::class)->orderBy('id');
    }
}
