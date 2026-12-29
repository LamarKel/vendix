<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoComanda;
use App\Enums\TipoComanda;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** Cuenta abierta de una mesa, para llevar o de delivery. Solo la escribe ComandaService. */
class Comanda extends Model
{
    protected $fillable = [
        'empresa_id', 'numero', 'tipo', 'mesa_id', 'mesero_id', 'comensales',
        'cliente_nombre', 'telefono', 'direccion', 'estado', 'total', 'ultimo_envio',
        'venta_id', 'cerrada_en', 'cerrada_por', 'motivo_cancelacion', 'cuentas', 'dividida_de',
    ];

    protected $casts = [
        'tipo' => TipoComanda::class,
        'estado' => EstadoComanda::class,
        'total' => 'decimal:2',
        'numero' => 'integer',
        'comensales' => 'integer',
        'ultimo_envio' => 'integer',
        'cuentas' => 'integer',
        'cerrada_en' => 'datetime',
    ];

    protected $attributes = ['estado' => 'abierta', 'total' => 0, 'ultimo_envio' => 0, 'comensales' => 1, 'cuentas' => 1];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function mesa(): BelongsTo
    {
        return $this->belongsTo(Mesa::class);
    }

    /** Otras mesas que ocupa esta cuenta. */
    public function mesasUnidas(): HasMany
    {
        return $this->hasMany(Mesa::class, 'unida_comanda_id')->orderBy('id');
    }

    public function mesero(): BelongsTo
    {
        return $this->belongsTo(User::class, 'mesero_id');
    }

    public function venta(): BelongsTo
    {
        return $this->belongsTo(Venta::class);
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(ComandaDetalle::class)->orderBy('id');
    }

    /** Partes de esta cuenta que ya se cobraron aparte. */
    public function partesCobradas(): HasMany
    {
        return $this->hasMany(self::class, 'dividida_de')->orderBy('id');
    }

    public function dividida(): bool
    {
        return $this->cuentas > 1;
    }

    public function scopeVivas(Builder $query): Builder
    {
        return $query->whereIn('estado', EstadoComanda::vivas());
    }

    public function etiquetaNumero(): string
    {
        return 'C-'.str_pad((string) $this->numero, 4, '0', STR_PAD_LEFT);
    }

    /** "Mesa 4", "Mesa 4 + 5", "Para llevar: Ana"... lo que identifica la cuenta en pantalla y en papel. */
    public function titulo(): string
    {
        if ($this->tipo === TipoComanda::MESA) {
            return 'Mesa '.implode(' + ', [$this->mesa?->nombre, ...$this->mesasUnidas->pluck('nombre')]);
        }

        return $this->tipo->etiqueta().($this->cliente_nombre ? ': '.$this->cliente_nombre : '');
    }
}
