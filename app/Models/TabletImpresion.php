<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Tablet con la app de Vendix que imprime por la red del local. El token solo se guarda como hash. */
class TabletImpresion extends Model
{
    /** Sin preguntar por papeles en este tiempo, se da por desconectada (la app pregunta cada 3 s). */
    public const SEGUNDOS_CONECTADA = 60;

    protected $table = 'tablets_impresion';

    protected $fillable = ['empresa_id', 'nombre', 'token_hash', 'activa', 'ultimo_contacto_en', 'ultima_ip', 'version'];

    protected $hidden = ['token_hash'];

    protected $casts = ['activa' => 'boolean', 'ultimo_contacto_en' => 'datetime'];

    protected $attributes = ['activa' => true];

    /** @return array{0: self, 1: string} la tablet y su token en claro, que no se puede volver a ver */
    public static function vincular(Empresa $empresa, string $nombre): array
    {
        $token = 'vxt_'.Str::random(48);

        return [self::create(['empresa_id' => $empresa->id, 'nombre' => $nombre, 'token_hash' => hash('sha256', $token)]), $token];
    }

    public static function porToken(?string $token): ?self
    {
        return blank($token) ? null : self::query()->where('token_hash', hash('sha256', $token))->where('activa', true)->first();
    }

    public function conectada(): bool
    {
        return $this->activa && $this->ultimo_contacto_en?->gt(now()->subSeconds(self::SEGUNDOS_CONECTADA)) === true;
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }
}
