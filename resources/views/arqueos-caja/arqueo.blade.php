@php
    extract(\App\Support\EstiloPdf::para($empresa));
    $abierto = $arqueo->estaAbierto();
    $dif = (float) ($arqueo->diferencia ?? 0);
    $m = fn ($v) => number_format((float) $v, 2);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Cierre de caja #{{ $arqueo->id }}</title>
    @include('pdf._estilos')
    <style>
        .cuadro td { padding: 4px 8px; font-size: 9.5px; border-bottom: 1px solid #F1F3F5; }
        .cuadro .sub td { font-weight: bold; border-top: 1px solid #D1D5DB; }
        .resultado { margin-top: 10px; padding: 10px 12px; font-size: 12px; font-weight: bold; text-align: center; }
        .ok { background: {{ $cpSuave }}; border: 1px solid {{ $cpBorde }}; color: {{ $cs }}; }
        .falta { background: #FEF2F2; border: 1px solid #FCA5A5; color: #991B1B; }
        .sobra { background: #FFFBEB; border: 1px solid #FCD34D; color: #92400E; }
        .firma { margin-top: 40px; }
        .firma td { text-align: center; font-size: 8.5px; color: #4B5563; padding: 0 20px; }
        .firma .linea { border-top: 1px solid #9CA3AF; padding-top: 4px; }
    </style>
</head>
<body>
    <div class="pie">
        <table><tr>
            <td>{{ $nombreEmpresaPdf }} · Cierre de caja #{{ $arqueo->id }}</td>
            <td style="text-align: right;">Impreso {{ now()->format('d/m/Y h:i A') }} · Vendix</td>
        </tr></table>
    </div>

    @include('pdf._encabezado', [
        'titulo' => $abierto ? 'CORTE DE CAJA (X)' : 'CIERRE DE CAJA (Z)',
        'numero' => 'Turno #'.$arqueo->id,
        'datos' => [
            'Caja' => $arqueo->caja?->nombre,
            'Cajero(a)' => $arqueo->user?->name,
            'Abierto' => $arqueo->abierto_en?->format('d/m/Y h:i A'),
            'Cerrado' => $arqueo->cerrado_en?->format('d/m/Y h:i A') ?? 'Sigue abierto',
        ],
    ])

    <table class="bloque">
        <tr>
            <td style="width: 50%; padding-right: 8px;">
                <p class="etiqueta">Ventas del turno</p>
                <table class="cuadro caja">
                    <tr><td>Ventas de contado ({{ $r['cantidad_ventas'] }})</td><td class="num">{{ $m($r['total_contado']) }}</td></tr>
                    <tr><td>&nbsp;&nbsp;Efectivo</td><td class="num">{{ $m($r['ventas_efectivo']) }}</td></tr>
                    <tr><td>&nbsp;&nbsp;Tarjeta</td><td class="num">{{ $m($r['ventas_tarjeta']) }}</td></tr>
                    <tr><td>&nbsp;&nbsp;Transferencia</td><td class="num">{{ $m($r['ventas_transferencia']) }}</td></tr>
                    <tr><td>Ventas a crédito ({{ $r['cantidad_credito'] }})</td><td class="num">{{ $m($r['ventas_credito']) }}</td></tr>
                    <tr><td>Ventas anuladas</td><td class="num">{{ $r['cantidad_anuladas'] }}</td></tr>
                    <tr class="sub"><td>Total vendido</td><td class="num">{{ $m(bcadd((string) $r['total_contado'], (string) $r['ventas_credito'], 2)) }}</td></tr>
                </table>
            </td>
            <td style="width: 50%; padding-left: 8px;">
                <p class="etiqueta">Efectivo en la gaveta</p>
                <table class="cuadro caja">
                    <tr><td>Fondo inicial</td><td class="num">{{ $m($arqueo->fondo_inicial) }}</td></tr>
                    <tr><td>+ Cobrado en efectivo</td><td class="num">{{ $m($r['ventas_efectivo']) }}</td></tr>
                    <tr><td>- Vuelto entregado</td><td class="num">{{ $m($r['vuelto']) }}</td></tr>
                    @if ((float) $r['devoluciones_efectivo'] > 0)
                        <tr><td>- Devoluciones en efectivo</td><td class="num">{{ $m($r['devoluciones_efectivo']) }}</td></tr>
                    @endif
                    <tr><td>+ Entradas</td><td class="num">{{ $m($r['entradas']) }}</td></tr>
                    <tr><td>- Salidas</td><td class="num">{{ $m($r['salidas']) }}</td></tr>
                    <tr class="sub"><td>Debe haber</td><td class="num">{{ $m($r['efectivo_esperado']) }}</td></tr>
                    @unless ($abierto)
                        <tr class="sub"><td>Contado</td><td class="num">{{ $m($arqueo->efectivo_contado) }}</td></tr>
                    @endunless
                </table>
            </td>
        </tr>
    </table>

    @unless ($abierto)
        <div class="resultado {{ $dif == 0.0 ? 'ok' : ($dif < 0 ? 'falta' : 'sobra') }}">
            @if ($dif == 0.0)
                CUADRÓ EXACTO
            @elseif ($dif < 0)
                FALTAN RD$ {{ $m(abs($dif)) }}
            @else
                SOBRAN RD$ {{ $m($dif) }}
            @endif
        </div>
    @endunless

    @if ($arqueo->movimientos->isNotEmpty())
        <p class="etiqueta" style="margin-top: 14px;">Entradas y salidas de efectivo</p>
        <table class="lineas" style="margin-top: 0;">
            <thead><tr><th>Hora</th><th>Tipo</th><th>Motivo / concepto</th><th>Autorizó</th><th class="num">Monto</th></tr></thead>
            <tbody>
                @foreach ($arqueo->movimientos as $mov)
                    <tr class="{{ $loop->even ? 'alt' : '' }}">
                        <td>{{ $mov->created_at->format('h:i A') }}</td>
                        <td>{{ $mov->esSalida() ? 'Salida' : 'Entrada' }}</td>
                        <td>{{ $mov->motivo->etiqueta() }} — {{ $mov->concepto }}</td>
                        <td>{{ $mov->autorizador?->name ?? '—' }}</td>
                        <td class="num">{{ $mov->esSalida() ? '-' : '' }}{{ $m($mov->monto) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($tarjetas->isNotEmpty())
        <p class="etiqueta" style="margin-top: 14px;">Cobros con tarjeta (comparar con el cierre del verifone)</p>
        <table class="lineas" style="margin-top: 0;">
            <thead><tr><th>Hora</th><th>Factura</th><th>Aprobación</th><th class="num">Monto</th></tr></thead>
            <tbody>
                @foreach ($tarjetas as $v)
                    <tr class="{{ $loop->even ? 'alt' : '' }}">
                        <td>{{ $v->fecha->format('h:i A') }}</td>
                        <td>{{ $v->referencia() }}</td>
                        <td>{{ $v->aprobacion_tarjeta ?? 'Sin anotar' }}</td>
                        <td class="num">{{ $m($v->monto_tarjeta ?? $v->total) }}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if (! $abierto && $arqueo->conteo_billetes)
        <p class="etiqueta" style="margin-top: 14px;">Conteo de billetes y monedas</p>
        <table class="lineas" style="margin-top: 0; width: 60%;">
            <thead><tr><th>Denominación</th><th class="num">Cantidad</th><th class="num">Subtotal</th></tr></thead>
            <tbody>
                @foreach ($arqueo->conteo_billetes as $denominacion => $cantidad)
                    <tr><td>RD$ {{ number_format((int) $denominacion) }}</td><td class="num">{{ $cantidad }}</td><td class="num">{{ $m((int) $denominacion * (int) $cantidad) }}</td></tr>
                @endforeach
            </tbody>
        </table>
    @endif

    @if ($arqueo->notas)
        <p class="nota"><b>Notas:</b> {{ $arqueo->notas }}</p>
    @endif

    <table class="firma">
        <tr>
            <td><div class="linea">{{ $arqueo->user?->name }}<br>Cajero(a)</div></td>
            <td><div class="linea">&nbsp;<br>Supervisor</div></td>
        </tr>
    </table>
</body>
</html>
