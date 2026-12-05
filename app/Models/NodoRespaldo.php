<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/** PC de respaldo de una tienda, registrada en el VPS. El token solo se guarda como hash. */
class NodoRespaldo extends Model
{
    protected $table = 'nodos_respaldo';

    protected $fillable = ['empresa_id', 'sucursal_id', 'nombre', 'token_hash', 'activo', 'ultimo_contacto_en', 'ultima_ip'];

    protected $hidden = ['token_hash'];

    protected $casts = [
        'activo' => 'boolean',
        'ultimo_contacto_en' => 'datetime',
    ];

    /** Crea el nodo y devuelve [nodo, token en claro]; el token no se puede volver a ver. */
    public static function registrar(Empresa $empresa, string $nombre, ?int $sucursalId = null): array
    {
        $token = 'vxn_'.Str::random(48);

        $nodo = self::create([
            'empresa_id' => $empresa->id,
            'sucursal_id' => $sucursalId,
            'nombre' => $nombre,
            'token_hash' => hash('sha256', $token),
        ]);

        return [$nodo, $token];
    }

    public static function porToken(?string $token): ?self
    {
        if (! is_string($token) || $token === '') {
            return null;
        }

        return self::where('token_hash', hash('sha256', $token))->where('activo', true)->first();
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function sucursal(): BelongsTo
    {
        return $this->belongsTo(Sucursal::class);
    }

    public function bloquesNcf(): HasMany
    {
        return $this->hasMany(BloqueNcfRespaldo::class);
    }
}
