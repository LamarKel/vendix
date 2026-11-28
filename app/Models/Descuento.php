<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Spatie\Activitylog\LogOptions;
use Spatie\Activitylog\Traits\LogsActivity;

class Descuento extends Model
{
    use HasFactory;
    use LogsActivity;

    protected $fillable = ['empresa_id', 'nombre', 'porcentaje', 'en_pos', 'en_cotizaciones', 'activo'];

    protected $casts = [
        'porcentaje' => 'decimal:2',
        'activo' => 'boolean',
        'en_pos' => 'boolean',
        'en_cotizaciones' => 'boolean',
    ];

    public function scopeActivos(Builder $query): Builder
    {
        return $query->where('activo', true);
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function getActivitylogOptions(): LogOptions
    {
        return LogOptions::defaults()
            ->logOnly(['nombre', 'porcentaje', 'activo'])
            ->logOnlyDirty()
            ->dontSubmitEmptyLogs()
            ->useLogName('Descuentos');
    }
}
