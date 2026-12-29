{{-- Lo que debe haber en la gaveta contra lo contado ($r = ArqueoCajaService::revisarCierre()). --}}
@php $m = fn ($v) => ((float) $v < 0 ? '-' : '').'RD$ '.number_format(abs((float) $v), 2); $dif = (float) $r['diferencia']; $fila = 'display:flex;justify-content:space-between;gap:1rem;padding:.3rem 0'; $num = 'font-variant-numeric:tabular-nums;white-space:nowrap'; @endphp
<div style="font-size:.92rem">
  @foreach ($r['lineas'] as $l)<div style="{{ $fila }}"><span>{{ $l['texto'] }}</span><span style="{{ $num }}">{{ $m($l['monto']) }}</span></div>@endforeach
  <div style="{{ $fila }};border-top:1px solid #C6CCD3;font-weight:700"><span>Debe haber en la caja</span><span style="{{ $num }}">{{ $m($r['esperado']) }}</span></div>
  <div style="{{ $fila }};font-weight:700"><span>Contaste</span><span style="{{ $num }}">{{ $m($r['contado']) }}</span></div>
  <p role="status" style="margin:.5rem 0;padding:.55rem .75rem;border-radius:6px;font-weight:600;{{ $dif == 0.0 ? 'background:#EAF5F0;color:#0B6E51' : 'background:#FDF0EE;color:#B42318' }}">
    {{ $dif == 0.0 ? 'Cuadra exacto.' : ($dif > 0 ? 'Sobran ' : 'Faltan ').$m(abs($dif)).'. Vuelve a contar antes de cerrar.' }}
  </p>
  @foreach ($r['aparte'] as $l)<div style="{{ $fila }};color:#66707D;font-size:.86rem"><span>{{ $l['texto'] }} (no va en la gaveta)</span><span style="{{ $num }}">{{ $m($l['monto']) }}</span></div>@endforeach
</div>
