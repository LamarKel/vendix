# Imprimir sin diálogo desde la tablet

Vendix en la nube → cola de papeles → app de Vendix en la tablet → impresora por la red del local.

## Qué hace falta

- Tablet con Android 8 o más nuevo, con «Android System WebView» y Chrome actualizados.
- Impresora térmica ESC/POS de 80 mm **con cable de red (LAN) o WiFi**, puerto 9100. Solo USB o Bluetooth no sirve.
- La tablet y la impresora en el mismo router (no en la red de invitados).

## Impresora

1. Conéctala al router con el cable de red.
2. Imprime su página de prueba: apagada, mantén FEED y enciéndela. Ahí sale su IP.
3. Déjale la IP fija: en el router, reserva esa IP para la impresora (DHCP estático).

## Gaveta de dinero (opcional)

1. Gaveta de 24 V con cable RJ11/RJ12, conectada al puerto de gaveta de la impresora (parece de teléfono; no es el de red).
2. En Vendix, edita la impresora y enciende «Tiene la gaveta de dinero conectada».
3. Cobra algo en efectivo: debe abrir. Con tarjeta o una comanda no abre. Guarda la llave: hace falta si no hay luz o papel.

## Tablet

1. En Chrome abre `https://TU-VENDIX/app`, baja `vendix.apk` y ábrelo. Android pide permitir instalar desde Chrome: acéptalo.
2. Abre Vendix, escribe la dirección y entra como **administrador**.
3. Configuración → Impresoras → Crear: tipo «App en la tablet», la IP, puerto 9100, módulo Facturación, Predeterminada.
4. En esa misma pantalla, «Imprimir con esta tablet» → Vincular.
5. «Probar impresión». Debe salir el papel.
6. Ajustes de Android → Aplicaciones → Vendix → Batería → **Sin restricciones**, para que no la duerma.
7. Cierra la sesión del administrador y entra con la cajera. La tablet sigue vinculada.

## Si algo falla

| Qué se ve | Qué hacer |
|---|---|
| Franja roja «no responde» | Impresora apagada, sin cable o cambió de IP |
| Franja roja «sin papel» | Pon papel: lo pendiente sale solo |
| «La tablet no está conectada» | Abre la app de Vendix en la tablet |
| No salió y pasaron 15 minutos | Impresoras → App de la tablet → Papeles en cola → Reimprimir |

## Actualizar la app

Sube `versionCode` y `versionName` en `AndroidManifest.xml` (y `Config.VERSION`), corre `app-tablet/compilar.sh` con la misma firma y vuelve a
bajarla en la tablet desde `/app`. No pierde la vinculación.
