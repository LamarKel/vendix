@php
    extract(\App\Support\EstiloPdf::para($empresa));
    $q = fn ($n) => rtrim(rtrim(number_format((float) $n, 3, '.', ''), '0'), '.');
    $venta = $despacho->venta;
    $quedan = $pendientes->filter(fn ($l) => bccomp($l['pendiente'], '0', 3) > 0);
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>Conduce {{ $despacho->numero() }}</title>
    @include('pdf._estilos')
    <style>
        .tabla th { font-size: 8.5px; text-transform: uppercase; text-align: left; padding: 5px 6px; border-bottom: 1px solid #D1D5DB; }
        .tabla td { font-size: 10px; padding: 6px; border-bottom: 1px solid #F1F3F5; }
        .num { text-align: right; }
        .grande { font-size: 12px; font-weight: bold; }
        .firma { margin-top: 50px; width: 100%; }
        .firma td { text-align: center; font-size: 8.5px; color: #4B5563; padding: 0 18px; }
        .firma .linea { border-top: 1px solid #9CA3AF; padding-top: 4px; }
        .aviso { margin-top: 10px; padding: 8px 10px; font-size: 9px; background: #FFFBEB; border: 1px solid #FCD34D; color: #92400E; }
    </style>
</head>
<body>
    <div class="pie">
        <table><tr>
            <td>{{ $nombreEmpresaPdf }} · Conduce {{ $despacho->numero() }}</td>
            <td style="text-align: right;">Impreso {{ now()->format('d/m/Y h:i A') }} · Vendix</td>
        </tr></table>
    </div>

    @include('pdf._encabezado', [
        'titulo' => 'CONDUCE DE SALIDA',
        'numero' => $despacho->numero(),
        'datos' => [
            'Fecha' => $despacho->created_at->format('d/m/Y h:i A'),
            'Factura' => trim(($venta->ncf ?? '').' (#'.$venta->id.')'),
            'Cliente' => $venta->nombreCliente(),
            'Entrega' => $despacho->esEnvio() ? 'Envío' : 'Retira el cliente',
        ],
    ])

    @if ($despacho->esEnvio())
        <p style="font-size:9.5px;margin:6px 0">
            <b>Dirección:</b> {{ $despacho->direccion }}
            @if ($despacho->chofer) · <b>Chofer:</b> {{ $despacho->chofer }}@endif
            @if ($despacho->vehiculo) · <b>Vehículo:</b> {{ $despacho->vehiculo }}@endif
        </p>
    @endif

    <table class="tabla" style="width:100%;margin-top:8px">
        <thead><tr><th>Artículo</th><th class="num">Cantidad que sale</th></tr></thead>
        <tbody>
            @foreach ($despacho->detalles as $d)
                <tr>
                    <td>{{ $d->detalleVenta?->descripcion }}</td>
                    <td class="num grande">{{ $q($d->cantidad) }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if ($quedan->isNotEmpty())
        <div class="aviso">
            <b>Queda pendiente por entregar de esta factura:</b>
            {{ $quedan->map(fn ($l) => $q($l['pendiente']).' '.$l['descripcion'])->implode(' · ') }}
        </div>
    @else
        <div class="aviso" style="background:{{ $cpSuave }};border-color:{{ $cpBorde }};color:{{ $cs }}">Con este conduce la factura queda entregada completa.</div>
    @endif

    @if ($despacho->notas)<p style="font-size:9px;margin-top:8px"><b>Notas:</b> {{ $despacho->notas }}</p>@endif

    <table class="firma"><tr>
        <td><div class="linea">Despachado por: {{ $despacho->user?->name }}</div></td>
        @if ($despacho->esEnvio())<td><div class="linea">Chofer</div></td>@endif
        <td><div class="linea">Recibido conforme: {{ $despacho->recibe }}<br>Nombre, cédula y firma</div></td>
    </tr></table>
</body>
</html>
