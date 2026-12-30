<?php

namespace App\Enums;

enum TipoConexionImpresora: string
{
    // USB/local: el navegador abre el diálogo de impresión y el usuario elige la impresora
    // física — la app no puede seleccionarla (restricción del navegador).
    case NAVEGADOR = 'navegador';

    // IP directa por ESC/POS: el servidor manda los bytes al socket, sin diálogo.
    case RED = 'red';
    // USB o compartida en la PC de la caja, impresa por el agente local de Vendix
    // (agente-impresion/): el navegador le pasa los bytes ESC/POS, sin diálogo.
    case AGENTE = 'agente';

    // Impresora de red del local (IP): la app de Vendix en la tablet (app-tablet/) recoge el papel de la
    // cola del servidor y se lo manda, sin diálogo. Es la opción con Vendix en la nube.
    case TABLET = 'tablet';

    public function etiqueta(): string
    {
        return match ($this) {
            self::NAVEGADOR => 'Navegador (USB/local)',
            self::RED => 'Red (IP)',
            self::AGENTE => 'Agente local (USB en la PC, sin diálogo)',
            self::TABLET => 'App en la tablet (impresora de red, sin diálogo)',
        };
    }
}
