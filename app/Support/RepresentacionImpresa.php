<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\EstadoFiscal;
use App\Enums\TipoComprobante;
use App\Models\Venta;
use App\Services\Dgii\EcfBuilder;
use SimpleSoftwareIO\QrCode\Facades\QrCode;

/**
 * Reglas de la Representación Impresa (RI) de un e-CF:
 *
 * - El QR y el código de seguridad salen SIEMPRE que el e-CF esté firmado (tiene código de
 *   seguridad), esté o no aceptado todavía por la DGII: la RI se entrega en el momento de la venta
 *   y el cliente la valida después escaneando el QR.
 * - Mientras la DGII no lo acepte, sale la leyenda oficial de contingencia (72 horas).
 * - Un e-CF rechazado no lleva QR: no tiene validez fiscal y hay que corregirlo.
 * - La URL del QR es la que devuelve el PAC; si no la trae, se arma con el formato de consulta de
 *   timbre de la DGII (ConsultaTimbre / ConsultaTimbreFC para consumo menor de RD$250,000).
 */
class RepresentacionImpresa
{
    public const LEYENDA_CONTINGENCIA = 'e-CF emitido en modalidad de Contingencia, el cual podrá ser consultado para su validez fiscal, a partir de las setenta y dos (72) horas.';

    public const LEYENDA_SIN_FIRMA = 'e-CF pendiente de firma: este documento aún no tiene validez fiscal. Solicite el comprobante definitivo.';

    public const UMBRAL_CONSUMO = 250000;

    /** Títulos exactos por tipo, como los exige la DGII en la certificación. */
    public const TITULOS = [
        '31' => 'Factura de Crédito Fiscal Electrónica',
        '32' => 'Factura de Consumo Electrónica',
        '33' => 'Nota de Débito Electrónica',
        '34' => 'Nota de Crédito Electrónica',
        '41' => 'Compras Electrónico',
        '43' => 'Gastos Menores Electrónico',
        '44' => 'Regímenes Especiales Electrónico',
        '45' => 'Gubernamental Electrónico',
        '46' => 'Comprobante de Exportaciones Electrónico',
        '47' => 'Comprobante para Pagos al Exterior Electrónico',
    ];

    /** CodigoModificacion del formato e-CF, en palabras (la RI lo exige así). */
    public const CODIGOS_MODIFICACION = [
        '1' => 'Anula el NCF modificado',
        '2' => 'Corrige texto del comprobante modificado',
        '3' => 'Corrige montos del NCF modificado',
        '4' => 'Reemplazo de NCF emitido en contingencia',
    ];

    public static function urlTimbre(Venta $venta): ?string
    {
        if (! $venta->esElectronica() || $venta->estado_fiscal === EstadoFiscal::RECHAZADO) {
            return null;
        }

        if (filled($venta->dgii_url)) {
            return $venta->dgii_url;
        }

        if (blank($venta->codigo_seguridad) || blank($venta->ncf)) {
            return null; // aún sin firmar: no hay timbre que consultar
        }

        $ambiente = strtolower((string) ($venta->ambiente?->value ?? $venta->ambiente ?? 'eCF'));
        $rncEmisor = preg_replace('/\D/', '', (string) $venta->empresa?->rnc);
        $total = number_format((float) $venta->total, 2, '.', '');
        $codigo = rawurlencode((string) $venta->codigo_seguridad);

        if ($venta->tipo_comprobante === TipoComprobante::FACTURA_CONSUMO && (float) $venta->total < self::UMBRAL_CONSUMO) {
            return "https://fc.dgii.gov.do/{$ambiente}/ConsultaTimbreFC?RncEmisor={$rncEmisor}&ENCF={$venta->ncf}&MontoTotal={$total}&CodigoSeguridad={$codigo}";
        }

        $rncComprador = preg_replace('/\D/', '', (string) $venta->cliente?->documento);
        $fechaEmision = $venta->fecha?->format('d-m-Y');
        $fechaFirma = rawurlencode((string) $venta->ecf_fecha_firma?->format('d-m-Y H:i:s'));

        return "https://ecf.dgii.gov.do/{$ambiente}/ConsultaTimbre?RncEmisor={$rncEmisor}&RncComprador={$rncComprador}&ENCF={$venta->ncf}"
            ."&FechaEmision={$fechaEmision}&MontoTotal={$total}&FechaFirma={$fechaFirma}&CodigoSeguridad={$codigo}";
    }

    /** Leyenda a imprimir debajo del total (null = ninguna). */
    public static function leyenda(Venta $venta): ?string
    {
        if (! $venta->esElectronica() || $venta->estado_fiscal?->esAceptado()) {
            return null;
        }

        if ($venta->estado_fiscal === EstadoFiscal::RECHAZADO) {
            return 'e-CF RECHAZADO por la DGII: este documento no tiene validez fiscal. Solicite su corrección.';
        }

        return blank($venta->codigo_seguridad) ? self::LEYENDA_SIN_FIRMA : self::LEYENDA_CONTINGENCIA;
    }

    /** Código de modificación de una nota de crédito o débito, en palabras (la RI lo exige así). */
    public static function motivoModificacion(Venta $venta): ?string
    {
        $codigo = $venta->esElectronica() ? (app(EcfBuilder::class)->informacionReferencia($venta)['InformacionReferencia']['CodigoModificacion'] ?? null) : null;

        return self::CODIGOS_MODIFICACION[$codigo] ?? null;
    }

    /**
     * QR para el `src` de una imagen. PNG si la instalación tiene imagick; si no, SVG: sin imagick el PNG
     * lanzaba una excepción y el ticket o el PDF no salía.
     */
    public static function qrSrc(Venta $venta): ?string
    {
        $url = self::urlTimbre($venta);

        if ($url === null) {
            return null;
        }

        $formato = extension_loaded('imagick') ? 'png' : 'svg';

        return 'data:image/'.($formato === 'png' ? 'png' : 'svg+xml').';base64,'
            .base64_encode((string) QrCode::format($formato)->size(240)->margin(1)->generate($url));
    }

    /**
     * El ticket se pide justo después de cobrar, cuando la cola puede estar firmando el e-CF. Espera unos
     * segundos a que lleguen el QR y el código de seguridad; si no llegan, se imprime con el aviso.
     */
    public static function esperarFirma(Venta $venta, ?float $segundos = null): void
    {
        $limite = microtime(true) + ($segundos ?? (float) config('dgii.espera_impresion', 4));

        while ($venta->esElectronica() && ! $venta->estaAnulada() && blank($venta->codigo_seguridad)
            && in_array($venta->estado_fiscal, [EstadoFiscal::PENDIENTE, EstadoFiscal::EN_PROCESO], true)) {
            $campos = ['ncf', 'codigo_seguridad', 'dgii_url', 'ecf_fecha_firma', 'estado_fiscal', 'ambiente'];
            $ahora = Venta::query()->whereKey($venta->id)->first($campos);

            if ($ahora !== null) {
                $venta->forceFill($ahora->only($campos))->syncOriginal();
            }

            if (filled($venta->codigo_seguridad) || microtime(true) >= $limite) {
                return;
            }

            usleep(250_000);
        }
    }
}
