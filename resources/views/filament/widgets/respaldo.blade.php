<x-filament::section heading="Respaldo del servidor">
    <ul class="alertas-list">
        <li class="alertas-item">
            <span class="alertas-dot alertas-dot-danger" aria-hidden="true"></span>
            <div class="alertas-item-texto">
                <span class="alertas-item-titulo">El respaldo fuera del servidor no está al día</span>
                <span class="alertas-item-detalle">{{ $this->getAlerta() }}</span>
            </div>
        </li>
    </ul>
</x-filament::section>
