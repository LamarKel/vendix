<?php

namespace App\Services\Dgii;

use App\Enums\TasaItbis;
use App\Enums\TipoComprobante;
use App\Enums\TipoPago;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Exceptions\EcfInvalidoException;
use App\Models\DetalleVenta;
use App\Models\SecuenciaNcf;
use App\Models\Venta;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Arma el JSON del e-CF que se envía al PAC a partir de una Venta ya registrada (montos y
 * desglose de ITBIS calculados por VentaService/ImpuestoStrategy — este builder solo mapea, no
 * recalcula nada). Solo incluye los campos que efectivamente tienen valor.
 */
class EcfBuilder
{
    /** @return array<string, mixed> */
    public function construir(Venta $venta): array
    {
        $venta->loadMissing(['detalles.producto', 'cliente']);
        // montoItem() lee la configuración de la empresa desde cada línea: sin una consulta por línea.
        $venta->detalles->each->setRelation('venta', $venta);

        $this->validar($venta);

        $encabezado = [
            'Version' => '1.0',
            'IdDoc' => $this->idDoc($venta),
        ];

        $comprador = $this->comprador($venta);

        if ($comprador !== []) {
            $encabezado['Comprador'] = $comprador;
        }

        $encabezado['Totales'] = $this->totales($venta);

        // TODO (moneda extranjera): cuando venta.moneda !== 'DOP', agregar aquí
        // Encabezado.OtraMoneda { TipoMoneda, TipoCambio, MontoGravadoOtraMoneda1/2/3,
        // TotalITBISOtraMoneda, MontoTotalOtraMoneda } usando venta.tasa_cambio.

        return [
            'ECF' => [
                'Encabezado' => $encabezado,
                'DetallesItems' => [
                    'Item' => $venta->detalles->map(fn (DetalleVenta $detalle, int $indice) => $this->item($detalle, $indice))->all(),
                ],
                // TODO (propina legal, Ley 84-99): cuando aplique, agregar aquí
                // ImpuestosAdicionales con Codigo "001" y el monto correspondiente.
                ...$this->informacionReferencia($venta),
            ],
        ];
    }

    /**
     * Sección "InformacionReferencia" del formato e-CF (DGII): obligatoria en Notas de Crédito
     * (34) y Débito (33), que siempre modifican otro e-NCF. Va al final del ECF, no dentro de
     * IdDoc.
     *
     * CodigoModificacion (catálogo DGII): 1 = anula el NCF modificado (la Nota de Crédito que
     * emite VentaService::anular(), marcada con venta_modificada_id); 3 = corrige montos (una
     * nota registrada a mano con ncf_modifica, que ajusta la original sin anularla).
     *
     * @return array<string, mixed>
     */
    public function informacionReferencia(Venta $venta): array
    {
        if (blank($venta->ncf_modifica)) {
            return [];
        }

        $original = $this->ventaModificada($venta);
        $esAnulacionTotal = $venta->venta_modificada_id !== null
            && $original?->estaAnulada();

        $referencia = ['NCFModificado' => $venta->ncf_modifica];

        if ($original !== null) {
            $referencia['FechaNCFModificado'] = $original->fecha->format('d-m-Y');
        }

        $referencia['CodigoModificacion'] = match (true) {
            $esAnulacionTotal => '1',
            $venta->tipo_comprobante === TipoComprobante::NOTA_DEBITO => '3',
            $venta->venta_modificada_id !== null && $venta->tipo_comprobante === TipoComprobante::NOTA_CREDITO => '3',
            default => '3',
        };

        $razon = $esAnulacionTotal
            ? $original?->motivo_anulacion
            : $venta->motivo_anulacion;

        if (filled($razon)) {
            $referencia['RazonModificacion'] = Str::limit($razon, 87);
        }

        return ['InformacionReferencia' => $referencia];
    }

    private function ventaModificada(Venta $venta): ?Venta
    {
        if ($venta->esNotaCreditoDeAnulacion()) {
            return $venta->ventaModificada;
        }

        return Venta::query()
            ->where('empresa_id', $venta->empresa_id)
            ->where('ncf', $venta->ncf_modifica)
            ->first();
    }

    /**
     * Última barrera antes del PAC: un e-CF aceptado no se puede retirar, así que lo que no
     * cuadre aquí se rechaza localmente (EnvioEcfService lo deja RECHAZADO con el motivo, sin
     * gastar un envío). Normalmente VentaService ya lo impide; esto protege de datos corruptos,
     * cambios manuales en BD o bugs futuros de cálculo.
     *
     * @throws EcfInvalidoException
     */
    private function validar(Venta $venta): void
    {
        $tipo = $venta->tipo_comprobante;

        if ($tipo === null || ! $tipo->esElectronico()) {
            throw new EcfInvalidoException("La venta #{$venta->id} no tiene un comprobante electrónico: no se envía a la DGII.");
        }

        if (! $tipo->soportadoPorEcfBuilder()) {
            throw new EcfInvalidoException("El tipo de comprobante {$tipo->value} ({$tipo->etiqueta()}) aún no está soportado por el builder de e-CF.");
        }

        if (! preg_match('/^E'.preg_quote($tipo->value, '/').'\d{10}$/', (string) $venta->ncf)) {
            throw new EcfInvalidoException("El e-NCF «{$venta->ncf}» de la venta #{$venta->id} no tiene el formato de un e-CF tipo {$tipo->value} (E{$tipo->value} + 10 dígitos).");
        }

        if (in_array($tipo, [TipoComprobante::NOTA_CREDITO, TipoComprobante::NOTA_DEBITO], true) && blank($venta->ncf_modifica)) {
            throw new EcfInvalidoException("La nota #{$venta->id} ({$venta->ncf}) no indica el e-NCF que modifica.");
        }

        if ($venta->detalles->isEmpty()) {
            throw new EcfInvalidoException("La venta #{$venta->id} no tiene líneas.");
        }

        $montos = [$venta->total, $venta->total_itbis, $venta->monto_gravado_18, $venta->monto_gravado_16, $venta->monto_gravado_0, $venta->monto_exento];

        foreach ($venta->detalles as $detalle) {
            array_push($montos, $detalle->subtotal, $detalle->itbis_monto, $detalle->precio_unitario, $detalle->descuento);
        }

        foreach ($montos as $monto) {
            if (bccomp((string) $monto, '0', 2) < 0) {
                throw new EcfInvalidoException("La venta #{$venta->id} tiene montos negativos: un e-CF no los admite (las Notas de Crédito van en positivo).");
            }
        }

        // La DGII valida que MontoTotal = gravados + exento + ITBIS, y que las líneas sumen los
        // gravados. Si no cuadra, lo rechazaría: mejor detenerlo aquí con el motivo exacto.
        $base = bcadd(bcadd(bcadd((string) $venta->monto_gravado_18, (string) $venta->monto_gravado_16, 2), (string) $venta->monto_gravado_0, 2), (string) $venta->monto_exento, 2);
        $totalEsperado = bcadd($base, (string) $venta->total_itbis, 2);

        if (bccomp($totalEsperado, (string) $venta->total, 2) !== 0) {
            throw new EcfInvalidoException("Los totales de la venta #{$venta->id} no cuadran: gravado + exento + ITBIS = {$totalEsperado}, pero el total es {$venta->total}.");
        }

        $sumaLineas = $venta->detalles->reduce(fn (string $suma, DetalleVenta $detalle) => bcadd($suma, (string) $detalle->subtotal, 2), '0.00');

        if (bccomp($sumaLineas, $base, 2) !== 0) {
            throw new EcfInvalidoException("Las líneas de la venta #{$venta->id} suman {$sumaLineas}, pero la base gravada + exenta es {$base}.");
        }
    }

    /** @return array<string, mixed> */
    private function idDoc(Venta $venta): array
    {
        $idDoc = [
            'TipoeCF' => $venta->tipo_comprobante->value,
            'eNCF' => $venta->ncf,
        ];

        // Nota de Crédito (34): IndicadorNotaCredito = 1 si se emite más de 30 días después del
        // e-CF que modifica (la DGII no permite entonces rebajar el ITBIS). El e-NCF modificado va
        // en InformacionReferencia, no aquí.
        if ($venta->tipo_comprobante === TipoComprobante::NOTA_CREDITO) {
            $original = $this->ventaModificada($venta);
            $idDoc['IndicadorNotaCredito'] = $original !== null && $original->fecha->diffInDays($venta->fecha) > 30 ? '1' : '0';
        }

        // Obligatorio si hay algo gravado: 1 = las líneas van con su ITBIS dentro; 0 = sin él. Todo exento: no va.
        if ($this->esPositivo((string) $venta->monto_gravado_18) || $this->esPositivo((string) $venta->monto_gravado_16) || $this->esPositivo((string) $venta->monto_gravado_0)) {
            $idDoc['IndicadorMontoGravado'] = $venta->empresa->config()->precio_incluye_itbis ? '1' : '0';
        }

        if (! in_array($venta->tipo_comprobante, [TipoComprobante::FACTURA_CONSUMO, TipoComprobante::NOTA_CREDITO], true)) {
            $idDoc['FechaVencimientoSecuencia'] = $this->fechaVencimientoSecuencia($venta);
        }

        $idDoc['TipoIngresos'] = '01';
        $idDoc['TipoPago'] = (string) $venta->tipo_pago->value;

        if ($venta->tipo_pago === TipoPago::CREDITO) {
            if ($venta->fecha_limite_pago !== null) {
                $idDoc['FechaLimitePago'] = $venta->fecha_limite_pago->format('d-m-Y');
            }
        } elseif ($venta->tipo_comprobante !== TipoComprobante::NOTA_CREDITO) {
            // La Nota de Crédito (34) no lleva formas de pago en el formato de la DGII.
            $idDoc['TablaFormasPago'] = ['FormaDePago' => $this->formasDetalle($venta)];
        }

        return $idDoc;
    }

    /**
     * Reglas del PAC: Crédito Fiscal (31) siempre exige Comprador; Consumo (32) solo lo exige
     * desde Venta::UMBRAL_CONSUMO — por debajo, se omite el bloque aunque el cliente tenga RNC
     * (el PAC convierte el documento a RFCE). Los demás tipos (fuera del alcance de esta regla)
     * mantienen el comportamiento previo: se incluye si el cliente tiene documento.
     *
     * @return array<string, mixed>
     */
    private function comprador(Venta $venta): array
    {
        // Null = venta al portador (solo posible donde el comprobante no exige comprador).
        $cliente = $venta->cliente;
        $tieneRnc = ! blank($cliente?->documento);

        if ($venta->requiereComprador() && ! $tieneRnc) {
            throw new EcfInvalidoException($this->mensajeRncFaltante($venta));
        }

        if ($venta->tipo_comprobante === TipoComprobante::FACTURA_CONSUMO && ! $venta->requiereComprador()) {
            return [];
        }

        if (! $tieneRnc) {
            return [];
        }

        return [
            'RNCComprador' => preg_replace('/\D/', '', (string) $cliente->documento),
            'RazonSocialComprador' => $cliente->nombre,
        ];
    }

    private function mensajeRncFaltante(Venta $venta): string
    {
        return match ($venta->tipo_comprobante) {
            TipoComprobante::FACTURA_CREDITO_FISCAL => "La venta #{$venta->id} es una Factura de Crédito Fiscal (e-CF 31) y el comprador no tiene RNC.",
            TipoComprobante::FACTURA_CONSUMO => "La venta #{$venta->id} es una Factura de Consumo (e-CF 32) de RD$".number_format((float) $venta->total, 2)
                .' y el comprador no tiene RNC (obligatorio desde RD$250,000.00).',
            default => "La venta #{$venta->id} requiere el RNC del comprador.",
        };
    }

    /** @return array<string, mixed> */
    private function totales(Venta $venta): array
    {
        $totales = [];
        $gravado = bcadd(bcadd((string) $venta->monto_gravado_18, (string) $venta->monto_gravado_16, 2), (string) $venta->monto_gravado_0, 2);

        if ($this->esPositivo($gravado)) {
            $totales['MontoGravadoTotal'] = $this->monto($gravado);
        }

        if ($this->esPositivo($venta->monto_gravado_18)) {
            $totales['MontoGravadoI1'] = $this->monto($venta->monto_gravado_18);
            $totales['ITBIS1'] = '18';
            $totales['TotalITBIS1'] = $this->monto($venta->itbis_18);
        }

        if ($this->esPositivo($venta->monto_gravado_16)) {
            $totales['MontoGravadoI2'] = $this->monto($venta->monto_gravado_16);
            $totales['ITBIS2'] = '16';
            $totales['TotalITBIS2'] = $this->monto($venta->itbis_16);
        }

        if ($this->esPositivo($venta->monto_gravado_0)) {
            $totales['MontoGravadoI3'] = $this->monto($venta->monto_gravado_0);
            $totales['ITBIS3'] = '0';
            $totales['TotalITBIS3'] = '0.00';
        }

        if ($this->esPositivo((string) $venta->monto_exento)) {
            $totales['MontoExento'] = $this->monto($venta->monto_exento);
        }

        $totales['TotalITBIS'] = $this->monto($venta->total_itbis);
        $totales['MontoTotal'] = $this->monto($venta->total);

        return $totales;
    }

    /** @return array<string, mixed> */
    private function item(DetalleVenta $detalle, int $indice): array
    {
        [$cantidad, $precio] = $this->cantidadYPrecio($detalle);

        $item = [
            'NumeroLinea' => (string) ($indice + 1),
            'IndicadorFacturacion' => match ($detalle->tasa_itbis) {
                TasaItbis::DIECIOCHO => '1',
                TasaItbis::DIECISEIS => '2',
                TasaItbis::CERO => '3',
                TasaItbis::EXENTO => '4',
            },
            // El formato e-CF limita NombreItem a 80 caracteres.
            'NombreItem' => mb_substr((string) $detalle->descripcion, 0, 80),
            'IndicadorBienoServicio' => $detalle->producto->tipo === TipoProducto::SERVICIO ? '2' : '1',
            'CantidadItem' => $cantidad,
            'UnidadMedida' => $this->unidadMedida($detalle),
            'PrecioUnitarioItem' => $precio,
            'MontoItem' => $this->monto($this->montoItem($detalle)),
        ];

        if ($this->esPositivo($detalle->descuento)) {
            $item['DescuentoMonto'] = $this->monto($detalle->descuento);
            $item['TablaSubDescuento'] = [
                'SubDescuento' => [
                    ['TipoSubDescuento' => '$', 'MontoSubDescuento' => $this->monto($detalle->descuento)],
                ],
            ];
        }

        return $item;
    }

    /**
     * CantidadItem admite solo 2 decimales en el formato e-CF; PrecioUnitarioItem, 4. Una venta
     * por peso de 1.237 lb se declara como 1.24 lb y el precio unitario se ajusta (4 decimales)
     * para que cantidad × precio siga dando el mismo monto de la línea.
     *
     * @return array{0: string, 1: string}
     */
    private function cantidadYPrecio(DetalleVenta $detalle): array
    {
        $cantidad = (string) $detalle->cantidad;
        $precio = $this->monto($detalle->precio_unitario);
        $dosDecimales = bcadd($cantidad, '0', 2);

        if (bccomp($cantidad, $dosDecimales, 6) === 0) {
            return [$this->sinCerosDeMas($dosDecimales), $precio];
        }

        $redondeada = number_format(max(0.01, round((float) $cantidad, 2)), 2, '.', '');
        $bruto = bcadd($this->montoItem($detalle), (string) $detalle->descuento, 2);
        $ajustado = number_format(round((float) $bruto / (float) $redondeada, 4), 4, '.', '');

        return [$this->sinCerosDeMas($redondeada), $ajustado];
    }

    /**
     * MontoItem = precio × cantidad − descuento, en las mismas unidades que el precio. Con
     * IndicadorMontoGravado = 1 (precios con ITBIS incluido) la línea va CON su ITBIS: la DGII
     * divide la suma de MontoItem entre (1 + tasa) para obtener MontoGravadoI1. Antes se mandaba
     * la base sin ITBIS y el e-CF no cuadraba (cantidad × precio − descuento ≠ MontoItem).
     */
    private function montoItem(DetalleVenta $detalle): string
    {
        $base = (string) $detalle->subtotal;

        return $detalle->venta->empresa->config()->precio_incluye_itbis
            ? bcadd($base, (string) ($detalle->itbis_monto ?? '0'), 2)
            : bcadd($base, '0', 2);
    }

    /** Tabla IV de la DGII: 43 = unidad (también servicios: la tabla no los tiene y el 1 es «barril»); por peso, 23 = libra y 21 = kilogramo. */
    private function unidadMedida(DetalleVenta $detalle): string
    {
        if ($detalle->producto->tipo_venta !== TipoVenta::PESADO) {
            return '43';
        }

        return match ($detalle->producto->unidad_base) {
            'libra', 'lb' => '23',
            'kilogramo', 'kg' => '21',
            default => '43',
        };
    }

    /** "3.00" → "3", "1.50" → "1.5": el formato acepta ambos, sin ceros sobra el XML es más limpio. */
    private function sinCerosDeMas(string $numero): string
    {
        return str_contains($numero, '.') ? rtrim(rtrim($numero, '0'), '.') : $numero;
    }

    /** @return list<array{FormaPago: string, MontoPago: string}> */
    private function formasDetalle(Venta $venta): array
    {
        if ($venta->forma_pago === null) {
            return [['FormaPago' => '1', 'MontoPago' => $this->monto($venta->total)]];
        }

        $detalles = [];

        // bcmath rechaza '' (ValueError): los montos nulos (pago con tarjeta no trae efectivo ni
        // vuelto) se normalizan a 0 antes de operar.
        $n = fn ($valor): string => $valor === null || $valor === '' ? '0' : (string) $valor;

        $efectivoNeto = bcsub($n($venta->monto_efectivo), $n($venta->vuelto), 2);

        // Lo declarado como pagado no puede superar el total: si se guardó lo recibido sin su
        // vuelto (o con un vuelto mal calculado), el efectivo se topa en lo que faltaba por cubrir.
        $otros = bcadd($n($venta->monto_tarjeta), $n($venta->monto_transferencia), 2);
        $maximoEfectivo = bcsub((string) $venta->total, $otros, 2);

        if (bccomp($efectivoNeto, $maximoEfectivo, 2) > 0) {
            $efectivoNeto = $maximoEfectivo;
        }

        if (bccomp($efectivoNeto, '0', 2) > 0) {
            $detalles[] = ['FormaPago' => '1', 'MontoPago' => $this->monto($efectivoNeto)];
        }

        if ($this->esPositivo((string) $venta->monto_tarjeta)) {
            $detalles[] = ['FormaPago' => '3', 'MontoPago' => $this->monto($venta->monto_tarjeta)];
        }

        if ($this->esPositivo((string) $venta->monto_transferencia)) {
            $detalles[] = ['FormaPago' => '2', 'MontoPago' => $this->monto($venta->monto_transferencia)];
        }

        if ($detalles === []) {
            $detalles[] = ['FormaPago' => $venta->forma_pago->codigoDgii(), 'MontoPago' => $this->monto($venta->total)];
        }

        return $detalles;
    }

    private function fechaVencimientoSecuencia(Venta $venta): string
    {
        $vencimiento = $this->vencimientoSecuencia($venta);

        if ($vencimiento === null) {
            throw new EcfInvalidoException(
                "No se encontró la fecha de vencimiento de la secuencia del e-NCF «{$venta->ncf}» (venta #{$venta->id}). "
                .'Verifique que el rango en Secuencias NCF tenga una fecha de vencimiento.'
            );
        }

        return $vencimiento->format('d-m-Y');
    }

    /** Vencimiento del rango de secuencias al que pertenece el e-NCF de la venta (también lo imprime la RI). */
    public function vencimientoSecuencia(Venta $venta): ?Carbon
    {
        $ncf = (string) $venta->ncf;
        $tipo = $venta->tipo_comprobante;
        $prefijo = 'E'.$tipo->value;
        $numero = (int) substr($ncf, strlen($prefijo));

        return SecuenciaNcf::query()
            ->where('empresa_id', $venta->empresa_id)
            ->where('tipo_comprobante', $tipo)
            ->where('prefijo', $prefijo)
            ->where('secuencia_desde', '<=', $numero)
            ->where('secuencia_hasta', '>=', $numero)
            ->first()
            ?->vencimiento;
    }

    private function monto(string $valor): string
    {
        return bcadd($valor, '0', 2);
    }

    private function esPositivo(string $valor): bool
    {
        return $valor !== '' && bccomp($valor, '0', 2) > 0;
    }
}
