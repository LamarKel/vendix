<?php

declare(strict_types=1);

namespace App\Services\Impresion;

use App\Enums\EstadoTrabajoImpresion;
use App\Models\Impresora;
use App\Models\TabletImpresion;
use App\Models\TrabajoImpresion;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Impresión sin diálogo desde la tablet: el servidor está en la nube y no ve la impresora del local,
 * así que deja cada papel en una cola y la app de Vendix (app-tablet/) lo recoge y se lo manda a la
 * impresora por la red.
 *
 * - Si la impresora falla se reintenta sola hasta que el papel vence: una comanda de hace una hora no
 *   debe salir de golpe cuando enciendan la impresora. Vencido, se reimprime a mano.
 * - Un papel tomado sin respuesta (la app se cerró) vuelve a la cola. La app recuerda lo que ya
 *   imprimió, así que no sale dos veces.
 */
class ColaImpresionService
{
    public const MINUTOS_VIGENCIA = 15;

    private const SEGUNDOS_REINTENTO = 5;

    private const SEGUNDOS_SIN_RESPUESTA = 60;

    private const POR_TANDA = 5;

    /** @return array{modo: 'tablet', exito: bool, error: ?string, url: string} con la forma que devuelven los servicios de impresión */
    public function encolar(Impresora $impresora, string $bytes, string $titulo, string $url, ?User $usuario = null, ?int $segundosVigencia = null): array
    {
        TrabajoImpresion::create([
            'empresa_id' => $impresora->empresa_id,
            'impresora_id' => $impresora->id,
            'user_id' => $usuario?->id,
            'titulo' => mb_substr($titulo, 0, 150),
            'datos' => base64_encode($bytes),
            'estado' => EstadoTrabajoImpresion::PENDIENTE,
            'disponible_en' => now(),
            'vence_en' => now()->addSeconds($segundosVigencia ?? self::MINUTOS_VIGENCIA * 60),
        ]);

        $conectada = $this->hayTabletConectada($impresora->empresa_id);

        return ['modo' => 'tablet', 'exito' => $conectada, 'url' => $url, 'error' => $conectada ? null
            : 'La tablet que imprime no está conectada. Abre en ella la app de Vendix: el papel sale solo si se conecta en los próximos '.self::MINUTOS_VIGENCIA.' minutos.'];
    }

    public function hayTabletConectada(int $empresaId): bool
    {
        return TabletImpresion::query()->where('empresa_id', $empresaId)->where('activa', true)
            ->where('ultimo_contacto_en', '>', now()->subSeconds(TabletImpresion::SEGUNDOS_CONECTADA))->exists();
    }

    /**
     * Los papeles que le tocan a la tablet, ya marcados como suyos, del más viejo al más nuevo.
     *
     * @return Collection<int, TrabajoImpresion>
     */
    public function tomar(TabletImpresion $tablet): Collection
    {
        return DB::transaction(function () use ($tablet) {
            $this->vencer($tablet->empresa_id);

            $trabajos = TrabajoImpresion::query()
                ->where('empresa_id', $tablet->empresa_id)
                ->where(fn ($q) => $q
                    ->where(fn ($p) => $p->where('estado', EstadoTrabajoImpresion::PENDIENTE)->where('disponible_en', '<=', now()))
                    ->orWhere(fn ($p) => $p->where('estado', EstadoTrabajoImpresion::IMPRIMIENDO)->where('tomado_en', '<', now()->subSeconds(self::SEGUNDOS_SIN_RESPUESTA))))
                ->with('impresora')
                ->orderBy('id')
                ->limit(self::POR_TANDA)
                ->lock('for update skip locked')
                ->get();

            foreach ($trabajos as $trabajo) {
                $trabajo->update(['estado' => EstadoTrabajoImpresion::IMPRIMIENDO, 'tablet_impresion_id' => $tablet->id, 'tomado_en' => now()]);
            }

            return $trabajos;
        });
    }

    /** Lo que contesta la tablet. Un papel de otra empresa se ignora. */
    public function anotarResultado(TabletImpresion $tablet, int $trabajoId, bool $exito, ?string $error): void
    {
        DB::transaction(function () use ($tablet, $trabajoId, $exito, $error) {
            $trabajo = TrabajoImpresion::query()->where('empresa_id', $tablet->empresa_id)->lockForUpdate()->find($trabajoId);

            if ($trabajo === null || $trabajo->estado === EstadoTrabajoImpresion::IMPRESO) {
                return;
            }

            // Salió: vale aunque entre tanto venciera o lo cancelaran.
            if ($exito) {
                $trabajo->update(['estado' => EstadoTrabajoImpresion::IMPRESO, 'impreso_en' => now(), 'error' => null]);

                return;
            }

            $trabajo->fill(['intentos' => $trabajo->intentos + 1, 'error' => mb_substr((string) $error, 0, 255) ?: 'La impresora no respondió.']);

            if ($trabajo->estado === EstadoTrabajoImpresion::IMPRIMIENDO) {
                $trabajo->fill(['estado' => EstadoTrabajoImpresion::PENDIENTE, 'disponible_en' => now()->addSeconds(self::SEGUNDOS_REINTENTO)]);
            }

            $trabajo->save();
        });
    }

    /** Un papel nuevo igual al anterior (con otro id, para que la tablet no lo tome por repetido). */
    public function reimprimir(TrabajoImpresion $trabajo, ?User $usuario): array
    {
        if ($trabajo->impresora === null || ! $trabajo->impresora->activa || ! $trabajo->impresora->esDeTablet()) {
            throw new RuntimeException('Esa impresora ya no está activa o cambió de tipo de conexión.');
        }

        if (in_array($trabajo->estado, [EstadoTrabajoImpresion::PENDIENTE, EstadoTrabajoImpresion::IMPRIMIENDO], true)) {
            throw new RuntimeException('Ese papel todavía está en espera: sale solo en cuanto responda la impresora.');
        }

        return $this->encolar($trabajo->impresora, (string) base64_decode($trabajo->datos), $trabajo->titulo, '', $usuario);
    }

    public function cancelar(TrabajoImpresion $trabajo): void
    {
        TrabajoImpresion::query()->whereKey($trabajo->id)->where('empresa_id', $trabajo->empresa_id)
            ->whereIn('estado', [EstadoTrabajoImpresion::PENDIENTE, EstadoTrabajoImpresion::IMPRIMIENDO])
            ->update(['estado' => EstadoTrabajoImpresion::CANCELADO]);
    }

    public function vencer(?int $empresaId = null): void
    {
        TrabajoImpresion::query()
            ->when($empresaId !== null, fn ($q) => $q->where('empresa_id', $empresaId))
            ->where('vence_en', '<', now())
            ->where(fn ($q) => $q->where('estado', EstadoTrabajoImpresion::PENDIENTE)
                ->orWhere(fn ($p) => $p->where('estado', EstadoTrabajoImpresion::IMPRIMIENDO)->where('tomado_en', '<', now()->subSeconds(self::SEGUNDOS_SIN_RESPUESTA))))
            ->update(['estado' => EstadoTrabajoImpresion::VENCIDO]);
    }

    /** Los papeles viejos no se guardan: la venta y la comanda sí, y se reimprimen desde ahí. */
    public function limpiar(int $dias = 7): int
    {
        return TrabajoImpresion::query()->where('created_at', '<', now()->subDays($dias))->delete();
    }
}
