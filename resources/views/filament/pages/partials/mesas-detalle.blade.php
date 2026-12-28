@if ($d->incluye)<div class="ms-gris" style="font-size:.82rem">{{ implode(', ', $d->incluye) }}</div>@endif
@if ($d->extras)<div class="ms-gris" style="font-size:.82rem">Con {{ $d->extrasTexto() }}</div>@endif
