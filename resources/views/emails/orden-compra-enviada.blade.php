@php($empresa = $orden->empresa)
<div style="font-family: Arial, sans-serif; font-size: 14px; color: #1F2937; line-height: 1.5">
  <p>Saludos, {{ $orden->proveedor?->nombre }}:</p>
  @if (filled($mensaje))
    <p style="white-space: pre-line">{{ $mensaje }}</p>
  @else
    <p>Adjuntamos nuestra <strong>orden de compra {{ $orden->numero }}</strong>
      @if ($orden->fecha_esperada) con entrega esperada para el <strong>{{ $orden->fecha_esperada->format('d/m/Y') }}</strong>@endif.
      Favor confirmar disponibilidad y precios.</p>
  @endif
  <p>Total: <strong>RD$ {{ number_format((float) $orden->total, 2) }}</strong></p>
  <p>Gracias,<br>
    {{ $empresa->nombre_comercial ?: $empresa->razon_social }}<br>
    @if ($empresa->telefono)Tel. {{ $empresa->telefono }}<br>@endif
    @if ($empresa->email){{ $empresa->email }}@endif
  </p>
</div>
