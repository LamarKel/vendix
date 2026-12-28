<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Lo que se pregunta al pedir un plato: "Extras", "Término de la carne", "Elige tu refresco"... */
class GrupoExtra extends Model
{
    protected $table = 'grupos_extras';

    protected $fillable = ['empresa_id', 'nombre', 'minimo', 'maximo', 'activo'];

    protected $casts = ['minimo' => 'integer', 'maximo' => 'integer', 'activo' => 'boolean'];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function opciones(): HasMany
    {
        return $this->hasMany(OpcionExtra::class)->orderBy('orden')->orderBy('id');
    }

    public function productos(): BelongsToMany
    {
        return $this->belongsToMany(Producto::class, 'grupo_extra_producto');
    }

    public function regla(): string
    {
        return match (true) {
            $this->minimo > 0 && $this->minimo === $this->maximo => $this->minimo === 1 ? 'Elige 1' : "Elige {$this->minimo}",
            $this->minimo > 0 => "Elige {$this->minimo} o más".($this->maximo ? ", hasta {$this->maximo}" : ''),
            $this->maximo !== null => "Opcional, hasta {$this->maximo}",
            default => 'Opcional',
        };
    }
}
