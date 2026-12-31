<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\TipoPromocion;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Promocion extends Model
{
    use LogsActivity;

    public const DIAS = [1 => 'Lunes', 2 => 'Martes', 3 => 'Miércoles', 4 => 'Jueves', 5 => 'Viernes', 6 => 'Sábado', 7 => 'Domingo'];

    protected $table = 'promociones';

    protected $fillable = [
        'empresa_id',
        'nombre',
        'tipo',
        'valor',
        'fecha_inicio',
        'fecha_fin',
        'dias',
        'hora_inicio',
        'hora_fin',
        'activa',
    ];

    protected $casts = [
        'tipo' => TipoPromocion::class,
        'valor' => 'decimal:2',
        'fecha_inicio' => 'date',
        'fecha_fin' => 'date',
        'dias' => 'array',
        'activa' => 'boolean',
    ];

    // ── Relaciones ──────────────────────────────────────────────

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function productos(): BelongsToMany
    {
        return $this->belongsToMany(Producto::class, 'promocion_producto')
            ->withTimestamps();
    }

    // ── Scopes ──────────────────────────────────────────────────

    /**
     * Promociones activas y cuya vigencia cubra la fecha indicada.
     */
    public function scopeVigentes(Builder $query, ?string $fecha = null): Builder
    {
        $fecha ??= now()->toDateString();

        return $query
            ->where('activa', true)
            ->where('fecha_inicio', '<=', $fecha)
            ->where('fecha_fin', '>=', $fecha);
    }

    public function scopeActivas(Builder $query): Builder
    {
        return $query->where('activa', true);
    }

    // ── Helpers ─────────────────────────────────────────────────

    /**
     * ¿Vale en este momento? Sin días, todos; sin horas, el día entero. Si termina antes de lo que empieza
     * (10 p. m. a 2 a. m.) cruza la medianoche, y la madrugada cuenta como la noche anterior.
     */
    public function aplicaEn(CarbonInterface $momento): bool
    {
        $dia = CarbonImmutable::parse($momento);
        [$inicio, $fin] = [$this->hora('hora_inicio'), $this->hora('hora_fin')];

        if ($inicio !== null && $fin !== null) {
            $hora = $dia->format('H:i');

            if ($inicio < $fin ? ($hora < $inicio || $hora >= $fin) : ($hora < $inicio && $hora >= $fin)) {
                return false;
            }

            if ($inicio >= $fin && $hora < $fin) {
                $dia = $dia->subDay();
            }
        }

        return $this->activa
            && $this->fecha_inicio->toDateString() <= $dia->toDateString()
            && $this->fecha_fin->toDateString() >= $dia->toDateString()
            && (blank($this->dias) || in_array($dia->dayOfWeekIso, array_map(intval(...), $this->dias), true));
    }

    /** "Lun, Mar, 5:00 p. m. a 7:00 p. m." o "Todo el día". */
    public function cuandoTexto(): string
    {
        $dias = blank($this->dias) || count($this->dias) === 7 ? null
            : implode(', ', array_map(fn ($d) => mb_substr(self::DIAS[(int) $d], 0, 3), collect($this->dias)->sort()->all()));
        $texto = fn (string $h): string => str_replace(['am', 'pm'], ['a. m.', 'p. m.'], CarbonImmutable::parse($h)->format('g:i a'));
        $horas = $this->hora('hora_inicio') === null || $this->hora('hora_fin') === null ? null
            : $texto($this->hora('hora_inicio')).' a '.$texto($this->hora('hora_fin'));

        return implode(', ', array_filter([$dias, $horas])) ?: 'Todo el día';
    }

    private function hora(string $campo): ?string
    {
        return filled($this->{$campo}) ? substr((string) $this->{$campo}, 0, 5) : null;
    }

    // ── Auditoría ───────────────────────────────────────────────

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['nombre', 'tipo', 'valor', 'fecha_inicio', 'fecha_fin', 'dias', 'hora_inicio', 'hora_fin', 'activa'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('Promociones');
    }
}
