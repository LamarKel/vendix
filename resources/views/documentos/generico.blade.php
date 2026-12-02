@php
    extract(\App\Support\EstiloPdf::para($empresa));
@endphp
<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="utf-8">
    <title>{{ $doc['titulo'] }} {{ $doc['numero'] }}</title>
    @include('pdf._estilos')
    <style>
        .tabla { width: 100%; border-collapse: collapse; margin-top: 10px; }
        .tabla th { font-size: 8.5px; text-transform: uppercase; text-align: left; padding: 5px 6px; border-bottom: 1px solid #D1D5DB; color: #4B5563; }
        .tabla td { font-size: 9.5px; padding: 5px 6px; border-bottom: 1px solid #F1F3F5; }
        .r { text-align: right; }
        .totales { width: 45%; margin-left: 55%; margin-top: 10px; border-collapse: collapse; }
        .totales td { font-size: 10px; padding: 3px 6px; }
        .totales tr:last-child td { font-weight: bold; font-size: 11px; border-top: 1px solid #D1D5DB; }
        .aviso { margin-top: 10px; padding: 7px 10px; font-size: 9px; background: #FFFBEB; border: 1px solid #FCD34D; color: #92400E; }
        .firmas { margin-top: 46px; width: 100%; }
        .firmas td { text-align: center; font-size: 8.5px; color: #4B5563; padding: 0 16px; }
        .firmas .linea { border-top: 1px solid #9CA3AF; padding-top: 4px; }
    </style>
</head>
<body>
    <div class="pie">
        <table><tr>
            <td>{{ $nombreEmpresaPdf }} · {{ $doc['titulo'] }} {{ $doc['numero'] }}</td>
            <td style="text-align: right;">Impreso {{ now()->format('d/m/Y h:i A') }} · Vendix</td>
        </tr></table>
    </div>

    @include('pdf._encabezado', ['titulo' => $doc['titulo'], 'numero' => $doc['numero'], 'datos' => $doc['datos']])

    <table class="tabla">
        <thead><tr>@foreach ($doc['columnas'] as [$c, $a])<th class="{{ $a === 'r' ? 'r' : '' }}">{{ $c }}</th>@endforeach</tr></thead>
        <tbody>
            @forelse ($doc['filas'] as $fila)
                <tr>@foreach ($fila as $i => $v)<td class="{{ ($doc['columnas'][$i][1] ?? 'l') === 'r' ? 'r' : '' }}">{{ $v }}</td>@endforeach</tr>
            @empty
                <tr><td colspan="{{ count($doc['columnas']) }}" style="color:#6B7280">Sin líneas.</td></tr>
            @endforelse
        </tbody>
    </table>

    @if (! empty($doc['totales']))
        <table class="totales">
            @foreach ($doc['totales'] as $k => $v)<tr><td>{{ $k }}</td><td class="r">{{ $v }}</td></tr>@endforeach
        </table>
    @endif

    @if (! empty($doc['notas']))<p style="font-size:9px;margin-top:8px"><b>Notas:</b> {{ $doc['notas'] }}</p>@endif
    @if (! empty($doc['aviso']))<div class="aviso">{{ $doc['aviso'] }}</div>@endif

    @if (! empty($doc['firmas']))
        <table class="firmas"><tr>
            @foreach ($doc['firmas'] as $f)<td><div class="linea">{{ $f }}<br>Nombre y firma</div></td>@endforeach
        </tr></table>
    @endif
</body>
</html>
