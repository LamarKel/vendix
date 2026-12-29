<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Factura {{ $venta->referencia() }}</title>
    @include('impresoras._estilos-ticket', ['anchoPapel' => $anchoPapel])
    <style>
        .nombre-empresa { font-size: 16px; font-weight: bold; }
        .titulo-comprobante { font-size: 14px; font-weight: bold; }
        img.logo { display: block; margin: 0 auto 4px; max-width: 70%; max-height: 24mm; filter: grayscale(1); }
    </style>
</head>
<body onload="window.print()">
<script>window.onafterprint = function() { window.close(); };</script>
    <div class="hoja">
        @if ($venta->estaAnulada())
            <p class="centro negrita">*** COMPROBANTE ANULADO ***</p>
            <div class="separador"></div>
        @endif

        @if ($logo)<img src="{{ $logo }}" class="logo" alt="">@endif
        <p class="centro nombre-empresa">{{ $empresa->nombre_comercial ?: $empresa->razon_social }}</p>
        @foreach (\App\Support\FacturaImpresa::negocio($empresa) as $linea)
            <p class="centro">{{ $linea }}</p>
        @endforeach

        <div class="separador"></div>

        <p class="centro titulo-comprobante">{{ \App\Support\FacturaImpresa::titulo($venta) }}</p>
        @foreach (\App\Support\FacturaImpresa::datos($venta) as $etiqueta => $valor)
            <p>{{ $etiqueta }}: <span class="negrita">{{ $valor }}</span></p>
        @endforeach

        <div class="separador"></div>

        @foreach (\App\Support\FacturaImpresa::cliente($venta) as $etiqueta => $valor)
            <p>{{ $etiqueta }}: {{ $valor }}</p>
        @endforeach

        <div class="separador"></div>

        @foreach ($venta->detalles as $detalle)
            <p>{{ \App\Support\FacturaImpresa::articulo($venta, $detalle) }}</p>
            <table>
                <tr>
                    <td>{{ rtrim(rtrim(number_format((float) $detalle->cantidad, 3, '.', ''), '0'), '.') }} x {{ number_format((float) $detalle->precio_unitario, 2) }}</td>
                    <td class="derecha">{{ number_format((float) $detalle->subtotal, 2) }}</td>
                </tr>
                @if ((float) $detalle->descuento > 0)
                    <tr class="itbis-linea">
                        <td>Desc.</td>
                        <td class="derecha">-{{ number_format((float) $detalle->descuento, 2) }}</td>
                    </tr>
                @endif
                @if ((float) $detalle->itbis_monto > 0)
                    <tr class="itbis-linea">
                        <td>ITBIS {{ $detalle->tasa_itbis->value }}%</td>
                        <td class="derecha">{{ number_format((float) $detalle->itbis_monto, 2) }}</td>
                    </tr>
                @endif
            </table>
        @endforeach

        <div class="separador"></div>

        <table>
            @foreach (\App\Support\FacturaImpresa::totales($venta) as $etiqueta => $valor)
                <tr>
                    <td>{{ $etiqueta }}</td>
                    <td class="derecha">{{ $valor }}</td>
                </tr>
            @endforeach
        </table>

        <div class="separador"></div>

        <table>
            <tr class="titulo-comprobante">
                <td>TOTAL</td>
                <td class="derecha">{{ \App\Support\FacturaImpresa::simbolo($venta) }} {{ number_format((float) $venta->total, 2) }}</td>
            </tr>
        </table>

        @if ($pago = \App\Support\FacturaImpresa::pago($venta))
            <div class="separador"></div>
            <table>
                @foreach ($pago as $etiqueta => $valor)
                    <tr><td>{{ $etiqueta }}</td><td class="derecha">{{ $valor }}</td></tr>
                @endforeach
            </table>
        @endif

        @if ($leyendaFiscal ?? null)
            <div class="separador"></div>
            <p class="centro negrita">{{ $leyendaFiscal }}</p>
        @endif

        @if ($qrTimbre)
            <div class="separador"></div>
            <img src="{{ $qrTimbre }}" class="qr" alt="QR del timbre fiscal">
            @if ($venta->ecf_fecha_firma)
                <p class="centro">Fecha de firma digital: {{ $venta->ecf_fecha_firma->format('d-m-Y H:i:s') }}</p>
            @endif
            <p class="centro">Código de seguridad:</p>
            <p class="centro negrita">{{ $venta->codigo_seguridad }}</p>
        @endif

        @php($pie = $empresa->config()->textoDocumento(\App\Enums\DocumentoImpreso::VENTA_TICKET))
        @if ($pie)
            <div class="separador"></div>
            <p class="centro">{!! nl2br(e($pie)) !!}</p>
        @endif
    </div>
</body>
</html>
