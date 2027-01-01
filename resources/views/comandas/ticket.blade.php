<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ reset($documentos)->titulo }}</title>
    @include('impresoras._estilos-ticket', ['anchoPapel' => $anchoPapel])
    <style>
        .titulo { font-size: 20px; font-weight: bold; }
        .plato { font-size: 15px; font-weight: bold; }
        .gancho { height: 25mm; }
        .aparte { margin-top: 4mm; }
        .total { font-size: 15px; font-weight: bold; }
    </style>
</head>
<body onload="window.print()">
<script>window.onafterprint = function() { window.close(); };</script>
    @foreach ($documentos as $documento)
    <div class="hoja" @if (! $loop->last) style="break-after: page" @endif>
        @if ($documento->tipo !== \App\Support\DocumentoComanda::CUENTA)<div class="gancho"></div>@endif
        <p class="centro negrita">{{ $documento->encabezado }}</p>
        <p class="centro titulo">{{ $documento->titulo }}</p>
        @foreach ($documento->datos as $dato)
            <p>{{ $dato }}</p>
        @endforeach
        <div class="separador"></div>
        @foreach ($documento->lineas as $linea)
            @if ($linea['importe'] !== null)
                <table><tr><td>{{ $linea['cantidad'] }} x {{ $linea['descripcion'] }}</td><td class="derecha">{{ $linea['importe'] }}</td></tr></table>
                @foreach ($linea['detalle'] as $detalle)<p>&nbsp;&nbsp;{{ $detalle }}</p>@endforeach
            @else
                <p class="plato {{ $loop->first ? '' : 'aparte' }}">{{ $linea['cantidad'] }} x {{ $linea['descripcion'] }}</p>
                @foreach ($linea['detalle'] as $detalle)<p class="negrita">&nbsp;&nbsp;{{ $detalle }}</p>@endforeach
                @if ($linea['nota'])<p class="negrita">&nbsp;&nbsp;&gt;&gt; {{ mb_strtoupper($linea['nota']) }}</p>@endif
            @endif
        @endforeach
        <div class="separador"></div>
        @if ($documento->resumen)
            <table>@foreach ($documento->resumen as $etiqueta => $valor)<tr><td>{{ $etiqueta }}</td><td class="derecha">{{ $valor }}</td></tr>@endforeach</table>
        @endif
        @if ($documento->total !== null)
            <table class="total"><tr><td>TOTAL</td><td class="derecha">RD$ {{ $documento->total }}</td></tr></table>
        @endif
        @if ($documento->pie)<p class="centro">{{ $documento->pie }}</p>@endif
    </div>
    @endforeach
</body>
</html>
