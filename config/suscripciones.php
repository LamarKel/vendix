<?php

/*
 * Control de pago de cada empresa en el VPS (suscripción mensual). Independiente de la licencia
 * por clave (config/license.php): esta la maneja el super-admin desde Empresas.
 *
 * Una empresa sin fecha de vencimiento no tiene control (instalaciones de pago único).
 */
return [
    // Días antes del vencimiento en que se empieza a avisar al administrador de la empresa.
    'dias_aviso' => (int) env('SUSCRIPCION_DIAS_AVISO', 5),

    // Días después del vencimiento en que todo sigue funcionando, con aviso en rojo.
    // Pasados estos días la empresa queda en solo lectura hasta que se registre el pago.
    'dias_gracia' => (int) env('SUSCRIPCION_DIAS_GRACIA', 3),

    // A quién se le paga: aparece en los avisos y en la pantalla de servicio suspendido.
    'contacto_nombre' => env('SUSCRIPCION_CONTACTO_NOMBRE', 'Softplez'),
    'contacto_whatsapp' => env('SUSCRIPCION_CONTACTO_WHATSAPP'),
];
