<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Lugar donde se prepara y sale una parte de la comanda: Cocina, Barra, Postres... */
class AreaComanda extends Model
{
    protected $table = 'areas_comanda';

    protected $fillable = ['empresa_id', 'nombre', 'impresora_id', 'activa'];

    protected $casts = ['activa' => 'boolean'];

    protected $attributes = ['activa' => true];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function impresora(): BelongsTo
    {
        return $this->belongsTo(Impresora::class);
    }

    public function categorias(): HasMany
    {
        return $this->hasMany(Categoria::class);
    }

    public function productos(): HasMany
    {
        return $this->hasMany(Producto::class);
    }
}
