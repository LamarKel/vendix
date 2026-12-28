<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\EstadoComanda;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/** No guarda si está ocupada: lo dice su comanda viva (una sola por mesa, índice único parcial). */
class Mesa extends Model
{
    /** Medidas del plano; la pantalla lo escala al tamaño que tenga. */
    public const PLANO_ANCHO = 1200;

    public const PLANO_ALTO = 700;

    protected $fillable = [
        'empresa_id', 'area_restaurante_id', 'nombre', 'capacidad',
        'forma', 'x', 'y', 'ancho', 'alto', 'giro', 'activa', 'unida_comanda_id',
    ];

    protected $casts = [
        'activa' => 'boolean', 'capacidad' => 'integer',
        'x' => 'integer', 'y' => 'integer', 'ancho' => 'integer', 'alto' => 'integer', 'giro' => 'integer',
    ];

    protected $attributes = ['activa' => true, 'capacidad' => 4, 'forma' => 'cuadrada', 'ancho' => 100, 'alto' => 100, 'giro' => 0];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function area(): BelongsTo
    {
        return $this->belongsTo(AreaRestaurante::class, 'area_restaurante_id');
    }

    public function comandas(): HasMany
    {
        return $this->hasMany(Comanda::class);
    }

    public function comandaViva(): HasOne
    {
        return $this->hasOne(Comanda::class)->whereIn('estado', EstadoComanda::vivas());
    }

    /** Cuenta de otra mesa a la que esta quedó unida. Al cerrarse esa cuenta, deja de contar sola. */
    public function comandaUnida(): BelongsTo
    {
        return $this->belongsTo(Comanda::class, 'unida_comanda_id')->whereIn('estado', EstadoComanda::vivas());
    }

    /** La cuenta que ocupa la mesa, propia o por estar unida a otra; null si está libre. */
    public function cuenta(): ?Comanda
    {
        return $this->comandaViva ?? $this->comandaUnida;
    }

    public function scopeLibres(Builder $query): Builder
    {
        return $query->where('activa', true)->whereDoesntHave('comandaViva')->whereDoesntHave('comandaUnida');
    }

    /**
     * Sillas alrededor de la mesa, para dibujarlas: lado y posición (0-100 %) a lo largo de ese lado, o
     * ángulo si es redonda. El editor repite este reparto en JavaScript (mesas.blade.php).
     *
     * @return array<int, array{lado: string, pos: float}>
     */
    public function sillas(): array
    {
        $n = min(12, max(1, $this->capacidad));

        if ($this->forma === 'redonda') {
            return array_map(fn (int $i) => ['lado' => 'giro', 'pos' => 360 / $n * $i], range(0, $n - 1));
        }

        $razon = $this->ancho / max(1, $this->alto);
        $lados = match (true) {
            $n <= 2 || $razon >= 1.3 => $razon < 1 / 1.3 ? ['izq', 'der'] : ['arriba', 'abajo'],
            $razon <= 1 / 1.3 => ['izq', 'der'],
            default => ['arriba', 'abajo', 'izq', 'der'],
        };

        $sillas = [];
        foreach ($lados as $i => $lado) {
            $k = intdiv($n, count($lados)) + ($i < $n % count($lados) ? 1 : 0);
            for ($j = 0; $j < $k; $j++) {
                $sillas[] = ['lado' => $lado, 'pos' => ($j + 0.5) * 100 / $k];
            }
        }

        return $sillas;
    }
}
