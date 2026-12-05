<?php

/*
 * Respaldo local para cuando se va el internet. El VPS es siempre la fuente principal.
 *
 *   VENDIX_MODO=nube       instalación principal (VPS)
 *   VENDIX_MODO=respaldo   PC de respaldo en la tienda: copia del VPS y factura sin internet
 */
return [
    'modo' => env('VENDIX_MODO', 'nube'),

    // Solo en el nodo de respaldo.
    'nube_url' => rtrim((string) env('VENDIX_NUBE_URL', ''), '/'),
    'token' => env('VENDIX_NODO_TOKEN'),
    'timeout' => (int) env('VENDIX_RESPALDO_TIMEOUT', 15),

    // Filas por tabla en cada página de la copia.
    'pagina' => 1000,

    // NCF reservados por tipo para facturar sin internet; se pide otro bloque al bajar de este mínimo.
    'bloque_ncf' => (int) env('VENDIX_BLOQUE_NCF', 200),
    'bloque_ncf_minimo' => (int) env('VENDIX_BLOQUE_NCF_MINIMO', 50),
];
