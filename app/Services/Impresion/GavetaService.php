<?php

declare(strict_types=1);

namespace App\Services\Impresion;

use App\Enums\FormaPago;
use App\Enums\ModuloImpresion;
use App\Models\Impresora;
use App\Models\User;
use App\Models\Venta;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Throwable;

/**
 * Gaveta de dinero conectada a la impresora de facturación: la abre un comando que manda Vendix, nunca
 * el papel. Solo abre cuando se mueve efectivo; una comanda, una cuenta o una reimpresión no la abren.
 */
class GavetaService
{
    /** ESC p en los dos pines: cada marca de gaveta usa uno de los dos. */
    public const PULSO = "\x1bp\x00\x32\xfa\x1bp\x01\x32\xfa";

    /** Si la impresora estaba apagada, que no se abra sola cuando ya no hay nadie. */
    private const SEGUNDOS_VIGENCIA = 20;

    public function __construct(private readonly ImpresionService $impresion, private readonly ColaImpresionService $cola) {}

    /** La impresora con gaveta del usuario, o null si no tiene. */
    public function impresora(?User $usuario): ?Impresora
    {
        $impresora = $this->impresion->resolverImpresora(ModuloImpresion::FACTURACION, $usuario);

        return $impresora?->abre_gaveta && $impresora->imprimeDirecto() ? $impresora : null;
    }

    /** Entró efectivo a esta caja (lo que cobra el motorista entra cuando rinde). */
    public function tocaAbrirla(Venta $venta): bool
    {
        // Pago exacto en efectivo sin escribir lo recibido: monto_efectivo queda en null.
        $efectivo = $venta->forma_pago === FormaPago::EFECTIVO || (float) $venta->monto_efectivo > 0;

        return $efectivo && ! $venta->entregaDelivery()->where('cobra_motorista', true)->exists();
    }

    /**
     * Nunca lanza: que la gaveta no abra no puede impedir un cobro (se abre con su llave).
     *
     * @return array{0: string, 1: array<string, mixed>}|null el evento que la página debe mandar al navegador
     */
    public function abrir(?User $usuario): ?array
    {
        try {
            $impresora = $this->impresora($usuario);

            if ($impresora === null) {
                return null;
            }

            if ($impresora->esDeTablet()) {
                $this->cola->encolar($impresora, self::PULSO, 'Abrir gaveta', '', $usuario, self::SEGUNDOS_VIGENCIA);

                return ['imprimir-tablet', []];
            }

            if ($impresora->esDeAgente()) {
                return ['imprimir-agente', ['impresora' => (string) $impresora->nombre_sistema, 'datos' => base64_encode(self::PULSO), 'titulo' => 'Vendix gaveta', 'url' => '', 'silencioso' => true]];
            }

            $conector = new NetworkPrintConnector($impresora->ip, $impresora->puerto ?? 9100, 2);
            $conector->write(self::PULSO);
            $conector->finalize();
        } catch (Throwable $e) {
            report($e);
        }

        return null;
    }
}
