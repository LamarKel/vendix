<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\FormaPago;
use App\Enums\OrigenVenta;
use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Models\Comanda;
use App\Models\DetalleVenta;
use App\Models\Empresa;
use App\Models\SecuenciaNcf;
use App\Models\Venta;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Lo que dice una factura, una sola vez para el PDF, el ticket del navegador y la térmica: datos del
 * negocio, de la factura, totales y pago. Las reglas del e-CF (QR, leyenda) van en RepresentacionImpresa.
 */
final class FacturaImpresa
{
    /** Título: el tipo de comprobante, o "Factura" si se vendió sin comprobante fiscal. */
    public static function titulo(Venta $venta): string
    {
        if ($venta->esElectronica() && isset(RepresentacionImpresa::TITULOS[$venta->tipo_comprobante->value])) {
            return RepresentacionImpresa::TITULOS[$venta->tipo_comprobante->value];
        }

        if ($venta->tipo_comprobante !== null) {
            return str_replace(' (física)', '', $venta->etiquetaComprobante());
        }

        return $venta->venta_modificada_id !== null ? 'Devolución' : 'Factura';
    }

    /** @return array<int, string> líneas de contacto bajo el nombre */
    public static function negocio(Empresa $empresa): array
    {
        return array_values(array_filter([
            $empresa->nombre_comercial && $empresa->nombre_comercial !== $empresa->razon_social ? $empresa->razon_social : null,
            $empresa->rnc ? "RNC: {$empresa->rnc}" : null,
            $empresa->direccion,
            implode(', ', array_filter([$empresa->municipio, $empresa->provincia])) ?: null,
            $empresa->telefono ? "Tel: {$empresa->telefono}" : null,
            $empresa->whatsapp ? "WhatsApp: {$empresa->whatsapp}" : null,
            $empresa->email,
        ]));
    }

    /** @return array<string, string> datos de la factura, sin los del cliente */
    public static function datos(Venta $venta): array
    {
        $ecf = $venta->esElectronica();
        // La representación impresa del e-CF lleva las fechas como dd-mm-aaaa.
        $dia = $ecf ? 'd-m-Y' : 'd/m/Y';

        return array_filter([
            'Factura No.' => $venta->numeroTexto(),
            $venta->esElectronica() ? 'e-NCF' : 'NCF' => $venta->ncf ?? 'Sin comprobante fiscal',
            $ecf ? 'Fecha vencimiento' : 'Válido hasta' => self::vencimientoNcf($venta)?->format($dia),
            $ecf ? 'e-NCF modificado' : 'NCF modificado' => $venta->ncf_modifica,
            'Motivo' => $ecf ? RepresentacionImpresa::motivoModificacion($venta) : null,
            $ecf ? 'Fecha de emisión' : 'Fecha' => $venta->fecha->format($dia.' h:i A'),
            'Condición' => $venta->esACredito() ? 'Crédito' : 'Contado',
            'Vence' => $venta->esACredito() ? $venta->fecha_limite_pago?->format('d/m/Y') : null,
            'Moneda' => self::moneda($venta),
            'Atendido por' => $venta->user?->name,
            'Servicio' => $venta->origen === OrigenVenta::RESTAURANTE ? Comanda::where('venta_id', $venta->id)->first()?->titulo() : null,
        ], 'filled');
    }

    /** Artículo como sale en la factura. En un e-CF lo exento lleva una «E» delante. */
    public static function articulo(Venta $venta, DetalleVenta $detalle): string
    {
        return ($venta->esElectronica() && $detalle->tasa_itbis === TasaItbis::EXENTO ? 'E ' : '').$detalle->descripcion;
    }

    /** @return array<string, string> */
    public static function cliente(Venta $venta): array
    {
        return array_filter([
            'Cliente' => $venta->nombreCliente(),
            'RNC/Cédula' => $venta->cliente?->documento,
        ], 'filled');
    }

    /**
     * Del bruto al total. Bruto = suma de los artículos sin ITBIS y antes del descuento.
     *
     * @return array<string, string> etiqueta => monto con formato
     */
    public static function totales(Venta $venta): array
    {
        $n = fn (mixed $v): string => number_format((float) $v, 2);
        $hay = fn (mixed $v): bool => (float) $v > 0;
        $filas = ['Monto bruto' => $n($venta->subtotal)];

        if ($hay($venta->descuento)) {
            $filas['Descuento'] = '-'.$n($venta->descuento);
            $filas['Subtotal'] = $n($venta->subtotalNeto());
        }

        $gravado = bcadd((string) $venta->monto_gravado_18, (string) $venta->monto_gravado_16, 2);

        if ($venta->esElectronica()) {
            // Renglones que la DGII revisa en la representación impresa.
            $gravado = bcadd($gravado, (string) $venta->monto_gravado_0, 2);

            return [...$filas, ...array_filter([
                'Subtotal gravado' => $hay($gravado) ? $n($gravado) : null,
                'Subtotal exento' => $hay($venta->monto_exento) ? $n($venta->monto_exento) : null,
                'ITBIS 18%' => $hay($venta->itbis_18) ? $n($venta->itbis_18) : null,
                'ITBIS 16%' => $hay($venta->itbis_16) ? $n($venta->itbis_16) : null,
            ]), 'Total ITBIS' => $n($venta->total_itbis)];
        }

        if ($hay($venta->monto_exento)) {
            if ($hay($gravado)) {
                $filas['Monto gravado'] = $n($gravado);
            }
            $filas['Monto exento'] = $n($venta->monto_exento);
        }

        // Con las dos tasas se separan; con una sola (o ninguna) basta el total.
        if ($hay($venta->itbis_18) && $hay($venta->itbis_16)) {
            $filas['ITBIS 18%'] = $n($venta->itbis_18);
            $filas['ITBIS 16%'] = $n($venta->itbis_16);
        } else {
            $filas[$hay($venta->itbis_16) ? 'ITBIS 16%' : ($hay($venta->itbis_18) ? 'ITBIS 18%' : 'ITBIS')] = $n($venta->total_itbis);
        }

        return $filas;
    }

    /** @return array<string, string> */
    public static function pago(Venta $venta): array
    {
        if ($venta->forma_pago === null || $venta->esACredito()) {
            return [];
        }

        $s = self::simbolo($venta);
        $n = fn (mixed $v): ?string => (float) ($v ?? 0) > 0 ? $s.' '.number_format((float) $v, 2) : null;
        $mixto = $venta->forma_pago === FormaPago::MIXTO;

        return array_filter([
            // Mixto: debajo sale cuánto fue de cada forma.
            'Forma de pago' => $mixto ? 'Mixto' : $venta->forma_pago->etiqueta(),
            $mixto ? 'Efectivo' : 'Recibido' => $mixto || $venta->forma_pago === FormaPago::EFECTIVO ? $n($venta->monto_efectivo) : null,
            'Tarjeta' => $mixto ? $n($venta->monto_tarjeta) : null,
            'Aprobación' => $venta->aprobacion_tarjeta,
            'Transferencia' => $mixto ? $n($venta->monto_transferencia) : null,
            'Devuelta' => $n($venta->vuelto),
        ], 'filled');
    }

    public static function simbolo(Venta $venta): string
    {
        return in_array($venta->moneda, ['DOP', null, ''], true) ? 'RD$' : ($venta->moneda === 'USD' ? 'US$' : $venta->moneda);
    }

    public static function moneda(Venta $venta): string
    {
        return match (self::simbolo($venta)) {
            'RD$' => 'Peso dominicano (RD$)',
            'US$' => 'Dólar (US$)',
            default => (string) $venta->moneda,
        };
    }

    /** Vencimiento de la secuencia del NCF. No aplica a consumo ni a notas de crédito. */
    private static function vencimientoNcf(Venta $venta): ?CarbonInterface
    {
        if (blank($venta->ncf) || $venta->tipo_comprobante?->esNotaCredito()
            || in_array($venta->tipo_comprobante, [TipoComprobante::FACTURA_CONSUMO, TipoComprobante::FACTURA_CONSUMO_FISICA], true)) {
            return null;
        }

        return SecuenciaNcf::where('empresa_id', $venta->empresa_id)->where('tipo_comprobante', $venta->tipo_comprobante)->get()
            ->first(function (SecuenciaNcf $s) use ($venta): bool {
                $numero = str_starts_with((string) $venta->ncf, (string) $s->prefijo) ? substr((string) $venta->ncf, strlen((string) $s->prefijo)) : '';

                return ctype_digit($numero) && (int) $numero >= $s->secuencia_desde && (int) $numero <= $s->secuencia_hasta;
            })?->vencimiento;
    }

    /**
     * Logo listo para la térmica: PNG sobre blanco, de hasta $ancho x 200 puntos. null si no hay o no se
     * puede leer: un logo malo nunca impide imprimir.
     */
    public static function logoTermico(Empresa $empresa, int $ancho): ?string
    {
        try {
            $ruta = $empresa->logo ? Storage::disk('public')->path($empresa->logo) : null;
            $imagen = $ruta !== null && is_file($ruta) && function_exists('imagecreatefromstring')
                ? @imagecreatefromstring((string) file_get_contents($ruta)) : false;

            if ($imagen === false) {
                return null;
            }

            [$w, $h] = [imagesx($imagen), imagesy($imagen)];
            $escala = min($ancho / $w, 200 / $h, 1);
            [$nw, $nh] = [max(1, (int) round($w * $escala)), max(1, (int) round($h * $escala))];
            $lienzo = imagecreatetruecolor($nw, $nh);
            imagefill($lienzo, 0, 0, imagecolorallocate($lienzo, 255, 255, 255));
            imagecopyresampled($lienzo, $imagen, 0, 0, 0, 0, $nw, $nh, $w, $h);
            $destino = tempnam(sys_get_temp_dir(), 'logo').'.png';
            imagepng($lienzo, $destino);

            return $destino;
        } catch (Throwable) {
            return null;
        }
    }
}
