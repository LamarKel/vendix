# Vendix

POS y facturación con NCF/e-CF para comercios minoristas de República Dominicana (ferreterías,
minimarkets, colmados, tiendas). Laravel 12 + PostgreSQL + Filament v4,
corriendo sobre Laravel Sail (WSL). Todo comando de artisan/npm/composer se ejecuta vía
`./vendor/bin/sail ...`.

## Seguridad

- Autorización: spatie/laravel-permission (roles y permisos) + Policies de Laravel por modelo
  (`app/Policies`), autodescubiertas por convención de nombres (Laravel 12, sin registro manual).
  Filament oculta del menú los Resources cuyo `viewAny()` sea `false`.
- La mayoría de las Policies devuelven `false` fijo en `delete()`: es deliberado (nada se borra
  físicamente, los maestros/transacciones se desactivan o anulan en su lugar), no un permiso
  pendiente — no crear un permiso `*.eliminar` para "arreglarlo". La única excepción real es
  `UserPolicy::delete()`, gateada por `usuarios.gestionar`.

### Permisos

El sistema usa un catálogo granular por pantalla/acción, definido en `App\Support\Permisos`
(única fuente de verdad). Cada permiso sigue el formato `modulo.accion` (ej. `productos.crear`,
`ventas.anular`, `secuencias.administrar`). Reemplazó a un esquema anterior de permisos gruesos
(`gestionar_maestros`, `registrar_ventas`, etc.) que `RolePermissionSeeder` borra activamente de
la base de datos si los encuentra, para que no queden huérfanos.

- Los ROLES son **por empresa** (spatie/laravel-permission con `'teams' => true`, `empresa_id`
  como `team_foreign_key`): no existe un "Vendedor" global, cada empresa tiene el suyo. Se siembran
  vía `App\Services\RolesEmpresaService::sembrarRolesBase()` (llamado al crear una empresa nueva
  desde `EmpresaResource`, y desde `RolePermissionSeeder` para instalaciones/tests con empresas
  preexistentes) — roles base: Administrador (todos los permisos), Vendedor, Almacenista.
- Cualquier consulta/asignación de roles o permisos fuera del ciclo normal de una request de panel
  (seeders, tests, comandos) necesita `setPermissionsTeamId($empresa->id)` primero, o
  `Role::firstOrCreate()`/`hasRole()`/`can()` no encuentran nada.
- `gestionar_arqueo_caja` ya está incluido en `Permisos::catalogo()` (sección Ventas). Al editar
  un rol, `EditRole::handleRecordUpdate()` preserva permisos que existan en la BD pero no estén
  en el catálogo, para evitar pérdida accidental de datos al hacer `syncPermissions()`.
- `User::canAccessPanel()` exige tener al menos un rol.
- La caché de permisos es una para todas las empresas: `App\Support\RegistroDePermisos` la arma sin el scope de empresa del panel.
  Sin eso quedaba solo con los roles de la empresa abierta y los usuarios de las demás entraban sin ningún módulo.
- El login de Filament trae rate limiting nativo (5 intentos antes de bloqueo temporal).

### Qué pantallas ve cada empresa

Empresas → Módulos (super-admin). Escritorio, Reportes, Facturación (`VENTAS_POS`), Caja, POS táctil y Cajas registradoras
se apagan por separado. Un módulo nuevo que divide uno viejo declara `Modulo::heredaDe()`: sin fila propia vale lo que tenga
el viejo. «Dejar solo lo de este tipo de negocio» pone los de `PerfilEmpresa::modulosPorDefecto()` (hay que guardar).
`App\Support\PantallaInicial` decide a dónde entra cada uno: quien usa Mesas sin `mesas.administrar` (roles Cajera y Mesero) va
directo a Mesas y no ve escritorio; con el Escritorio apagado se entra a la primera pantalla del menú. Todo reporte usa
`ExigeModuloReportes`.

### Hardening para producción

- `APP_DEBUG=false` y `APP_ENV=production` en el `.env` de producción — nunca exponer trazas de
  excepciones ni información de configuración a usuarios finales.
- No commitear `.env` (ya está en `.gitignore`); mantener secretos fuera del repo.
- Túnel o proxy (Cloudflare): `trustProxies` en `bootstrap/app.php` confía solo en redes privadas. Sin eso las URL
  firmadas fallan por https y Livewire no sube archivos (401, "No se pudo subir el archivo").
- `SUPER_ADMIN_EMAIL` y `SUPER_ADMIN_PASSWORD` (mínimo 12 caracteres) son obligatorios en producción
  (opcional `SUPER_ADMIN_EMAIL_2`; en desarrollo `admin@vendix.test`): sin ellos
  `FilamentAdminSeeder` aborta sin crear nada. La contraseña demo solo vale en desarrollo/tests.
  El seeder nunca pisa una contraseña existente; si en producción encuentra un super-admin que
  sigue con la demo, lo avisa en consola para cambiarla a mano.

### Licencias (modo solo lectura)

Con `LICENSE_ENABLED=true`, una empresa sin licencia vigente queda en solo lectura. Dos capas:

- `VerificarLicencia` (middleware del panel) corta con 403 las acciones de Livewire que claramente
  escriben (`create`, `save`, `delete`, `callMountedAction`...).
- Todo lo demás pasa con el candado `App\Support\LicenciaSoloLectura` activado: cualquier
  INSERT/UPDATE/DELETE sobre una tabla de negocio lanza `LicenciaSoloLecturaException` antes de
  ejecutarse. Esta es la garantía real — no depende del nombre del método (`cobrar`, `facturar`...).
  Una tabla nueva de infraestructura que deba escribirse siempre (no de negocio) se agrega a
  `LicenciaSoloLectura::TABLAS_PERMITIDAS`.
- "Datos de la empresa" (`ManageEmpresa`) siempre puede guardar: ahí se registra la clave, y al
  cambiarla se valida en el momento.
- La firma RS256 del token se verifica con `App\Support\JwtRs256` (solo `ext-openssl`); no hay que
  instalar `firebase/php-jwt`.
- Sin internet, una licencia ya validada sigue vigente hasta `license_expires_at`.

### Mensualidad por empresa (cobro en el VPS)

`App\Services\SuscripcionService` + `config/suscripciones.php`, independiente de la licencia por
clave. `empresas.suscripcion_vence_en` null = sin control (pago único, demos). Estados
(`App\Enums\EstadoSuscripcion`): al día → por vencer (`dias_aviso`, franja naranja solo a quien
administra) → en gracia (`dias_gracia`, franja roja, todo funciona) → vencida (solo lectura con el
mismo candado de la licencia) | suspendida (a mano: pantalla `errors/suspendida`, nadie entra, el
nodo de respaldo tampoco). Lo aplica `VerificarLicencia` antes de la licencia; el super-admin nunca
queda bloqueado. Empresas → "Registrar pago" (`registrarPago`: suma meses desde el vencimiento
anterior, o desde hoy si llevaba más de un mes vencida; reactiva; guarda `pagos_suscripcion`),
"Suspender", "Reactivar" y filtro "Por cobrar". Widget del super-admin `CobrosSuscripcionWidget`
con WhatsApp de cada empresa. El botón "Pagar por WhatsApp" usa `SUSCRIPCION_CONTACTO_WHATSAPP`.

### Instalación, uso sin internet y respaldos

Guía completa: `docs/instalacion-local.md` (PC del negocio) y `docs/instalacion-servidor.md` (nube:
`scripts/instalar-servidor.sh` y `scripts/actualizar-servidor.sh`). En actualizaciones usar
`erp:sincronizar-permisos` (no `RolePermissionSeeder`, que reescribe los roles base de cada empresa).

- Nada de CDN: fuentes, estilos y scripts se sirven desde la propia instalación. Inter y Manrope
  viven en `public/fonts/erp` (`fuentes.css`, enlazado con `LocalFontProvider`).
  `FuentesLocalesTest` falla si una vista o un CSS carga un recurso externo.
- PostgreSQL 18 o superior (`config/instalacion.php`): la búsqueda sin acentos no funciona antes.
- `ext-bcmath`, `ext-openssl` y `ext-pdo_pgsql` están en `composer.json`; `imagick` (QR de e-CF) y
  `zip` (respaldo de archivos) son recomendadas.
- `php artisan erp:verificar-instalacion` (solo lectura) revisa requisitos, seguridad y respaldos;
  correrlo al instalar y después de cada actualización.
- `php artisan erp:respaldo` (programado a diario) = `pg_dump` + zip de `storage/app` y `.env`, con
  retención y copia opcional a `RESPALDO_COPIA_DIRECTORIO`. Es global a la instalación, no por
  empresa.
- Fuera del servidor: `RespaldoNubeService` sube cada respaldo CIFRADO (`CifradoArchivo`, libsodium, `RESPALDO_CLAVE`) a Cloudflare R2 u
  otro S3 (`AlmacenS3`, cliente propio con firma V4, sin el SDK de Amazon). Estado en `respaldos/nube.json`; si falla no detiene nada:
  queda pendiente, se reintenta cada hora y avisa (`RespaldoWidget` al super-admin, correo si hay MAIL_*). Scripts:
  `configurar-respaldo.sh`, `probar-respaldo.sh` (restaura en una base aparte) y `restaurar-respaldo.sh` (reemplaza todo, en una
  transacción, y recupera la `APP_KEY`). No confundir con el «respaldo local» (PC de la tienda sin internet).

### Errores que ve el usuario

- Sin emojis en ninguna pantalla, impreso ni mensaje (usar texto o íconos SVG/heroicons).
- Al usuario solo le llegan mensajes escritos para él. Todo `catch` que muestre el mensaje de una
  excepción en una notificación usa `App\Support\MensajeError::para($e)`: las de negocio
  (`App\Exceptions\*`, o `RuntimeException`/`InvalidArgumentException` lanzadas tal cual por un
  service) muestran su mensaje; cualquier otra se registra en el log con una referencia corta y se
  muestra un texto genérico con esa referencia. Nunca `->title($e->getMessage())` directo:
  `catch (RuntimeException)` también atrapa `QueryException` y mostraría SQL.
- Cobrar (POS general y táctil) atrapa `Throwable`: un fallo inesperado sale como aviso
  y el carrito se conserva para reintentar.
- Fallos de una acción de Livewire (500, 403, sin red, sesión expirada): aviso en español dibujado
  en el navegador por `resources/views/filament/hooks/errores-livewire.blade.php`, sin depender del
  servidor. Páginas completas de error en `resources/views/errors` (plantilla `erp.blade.php`).

### El carrito del POS viene del navegador

Las propiedades públicas de Livewire (`$carrito`, `$descuentoId`...) se pueden reescribir desde el
navegador. De ellas solo se cree QUÉ se pidió y la cantidad; precio, factor y descripción se
vuelven a leer de la base antes de calcular y de cobrar (`PuntoDeVenta::sanearCarrito()`). Un POS
nuevo debe seguir la misma regla y cubrirla con un test de "carrito manipulado".

Descuentos: NO hay descuentos libres por línea (sanearCarrito pone 0). Solo el descuento global de
la tabla maestra `descuentos` (los marcados `en_pos`), y solo con el PIN de un supervisor (`ventas.autorizar_descuento`,
`AutorizacionSupervisorService`, 5 intentos/minuto). La autorización vive en propiedades
`#[Locked]` del POS, se borra al cambiar el descuento y se guarda en
`ventas.descuento_autorizado_por`.

Precio que vale en el POS, en este orden: lista de precio del cliente seleccionado (solo unidad
base, lista activa y de la misma empresa) → precio de la presentación → precio del producto.
`productos.precio` y el de la presentación base son el MISMO precio: se escribe solo en el producto (pestaña Precios) y
`ProductoObserver` lo pasa a la base; en Presentaciones el de la base sale bloqueado.

### Rendimiento, logs y límites de uso

- N+1: toda relación que una columna, acción o `visible()` de una tabla lea por fila va en el
  `with()` de `getEloquentQuery()`. Lo que es igual para todas las filas (p. ej. la impresora del
  usuario) se resuelve una vez por petición con `once()`. `VentaResourceTest` comprueba que el
  listado hace las mismas consultas con 2 ventas que con 7.
- Consultas agregadas que se hidratan como un modelo (reportes con `fromSub`): usar
  `Modelo::withoutGlobalScopes()` en la consulta externa (el scope de empresa del panel agregaría
  `tabla.empresa_id` sobre un resultado que no tiene esa columna) y no nombrar una columna
  calculada igual que un atributo con cast del modelo (`tipo`, `tipo_venta` en Producto).
  Probar estos reportes CON datos y dentro del panel: vacíos no fallan.
- Índices: PostgreSQL no indexa las claves foráneas. Una tabla hija nueva (detalles, pagos) lleva
  índice por su padre desde su migración.
- Servicios de terceros (RNC, cédula): siempre por `App\Support\ConsultaExterna` (caché de un
  día + máximo de consultas nuevas por minuto por usuario).
- Lentitud: `App\Support\RegistroDeLentitud` anota en `storage/logs/lento-*.log` toda consulta de
  más de 500 ms y toda petición de más de 2 s (sin valores, solo el SQL). Resumen:
  `php artisan erp:lentitud`. Umbrales y límites en `config/instalacion.php`.
- Límites por minuto (por usuario, o IP sin sesión): `throttle:livewire` (900) en toda acción de
  Livewire, `throttle:pdf` (30) en comprobantes y tickets, `throttle:reportes-pdf` (10) en
  reportes, login de Filament (5 intentos). Una ruta nueva fuera del panel lleva su `throttle`.
- Sin sesión, las rutas con `auth` redirigen al login del panel (`redirectGuestsTo` en
  `bootstrap/app.php`); la app no tiene ruta `login`.

### Densidad de pantallas (estilo ERP)

Formularios y vistas compactos como SAP: `AppServiceProvider::densidadTipoErp()` pone `inlineLabel()`
a todo campo (menos casillas, archivos, repeaters, etc.) y a los TextEntry; el bloque "Densidad tipo
ERP" de `resources/css/filament/admin/theme.css` baja campos a 30px y letra a 13px, envuelve la
etiqueta arriba si el campo es angosto, pasa grids de 3-6 columnas a 2 entre 1024 y 1699px y
achica los textos de ayuda. Los POS (`.pos-screen`, `.post`) quedan fuera. Un formulario nuevo
no necesita nada especial; si una etiqueta debe ir arriba, `->inlineLabel(false)`. Formularios grandes van en
`Tabs` (no varias `Section`), como Producto (General, Precios, Presentaciones, Inventario); detalles
en `Repeater->table()`.
Selectores de productos: `Producto::buscarTexto()` (nombre, código, código de barras del producto o de
una presentación) y `Producto::opcionesSelector()` / `etiquetaSelector()` ("Nombre · código de barras").
Menú: grupos Ventas (abierto), Compras, Inventario, Fiscal y Configuración (plegados), sin nombres
repetidos; los reportes (incluido Control antirrobo) van dentro del clúster Reportes con pestañas
arriba. Etiquetas en minúscula después de la primera palabra (`$hasTitleCaseModelLabel = false`).
Fechas de formularios siempre `d/m/Y` (selector no nativo, `AppServiceProvider`). `{record}` solo
acepta ids numéricos (`Route::pattern`).
Pantallas de documento tipo SAP (Crear compra es el modelo): cabecera en `Section` compacta de 12
columnas con etiquetas arriba (`erp-cabecera`), una fila para agregar líneas, totales en
`afterHeader`, botones Guardar arriba (`getFormActions()` vacío + `getCreateFormAction()->formId('form')`,
sin migas) y solo la tabla del detalle se desplaza (`Repeater->extraAttributes(['class' => 'erp-tabla-scroll'])`,
encabezado fijo). Campos y entradas sin etiqueta no dejan hueco a la izquierda.

### Impresión sin diálogo

Impresoras (`TipoConexionImpresora`): TABLET (ver abajo), NAVEGADOR (abre el ticket, diálogo), RED (el servidor manda
ESC/POS al IP:9100; solo si el servidor ve la impresora) y AGENTE (USB/compartida en la PC de la
caja). AGENTE: `ImpresionService::imprimirTicket()` devuelve `modo=agente` con los bytes
(`bytesTicket()`, base64) y el POS despacha `imprimir-agente`; el hook
`filament/hooks/agente-impresion.blade.php` los manda a `http://127.0.0.1:17777/imprimir` y, si el
agente no responde, abre el ticket. El agente es `agente-impresion/` (Go, `VendixImpresora.exe`,
`instalar.bat`): solo escucha en 127.0.0.1, acepta solo los orígenes de su `agente.json` y
escribe RAW por winspool. `impresoras.nombre_sistema` = nombre en Windows (vacío = predeterminada).

TABLET (la del restaurante, con Vendix en la nube): el servidor no ve la impresora del local, así que deja el papel en una cola
(`ColaImpresionService`, `trabajos_impresion`) y la app de Android (`app-tablet/`, Java sin dependencias) la recoge cada 3 s por
`/api/impresion/v1` (texto plano, token de `tablets_impresion`) y se la manda por TCP a la IP de la impresora. La página dispara
`imprimir-tablet` para que la app la busque ya. Falla → reintenta cada 5 s y vence a los 15 min (una comanda vieja no sale de golpe); la
app recuerda lo impreso para no repetirlo y enseña el problema en una franja roja. Se vincula desde la propia app (Impresoras →
«Imprimir con esta tablet», solo si el user agent trae `VendixApp/`). Compilar: `app-tablet/compilar.sh` → `public/descargas/vendix.apk` (se
baja en `/app`); subir `versionCode` cada vez. La firma `vendix.keystore` NO está en el repo. Probar sin tablet:
`app-tablet/pruebas/ProbarImpresor.java`. Pendiente: Bluetooth/USB y elegir qué tablet imprime en qué impresora (hoy, cualquiera
de la empresa: con dos sucursales en redes distintas no sirve). Guía: `docs/impresion-tablet.md`.

Gaveta de dinero (`impresoras.abre_gaveta`, `GavetaService`): va conectada a la impresora de facturación y la abre un comando aparte
(ESC p), nunca el papel. Abre al cobrar efectivo (no si cobra el motorista), al abrir turno y con entradas/salidas; una comanda, cuenta
o reimpresión no. En la cola de la tablet vence a los 20 s. «Abrir gaveta» en la Caja de Mesas (y tocar «Cerrar caja») suma en
`arqueos_caja.gaveta_sin_venta`, que el dueño ve en el arqueo. Un POS nuevo que cobre llama `pulsarGaveta()`. Con la impresora sin
papel la app no la abre: se usa la llave.

### Documentos imprimibles

Los documentos sin PDF propio usan `App\Support\DocumentoImprimible` (requisición/MI, compra,
devolución a proveedor, conteo, pedido, CxC, CxP, cuadre de delivery, merma) →
`route('documentos.pdf', [tipo, id])` → vista `documentos/generico` (encabezado de marca, tabla,
totales, firmas). El controlador verifica empresa y permiso del tipo. `DocumentoImprimible::accion($tipo)`
da el botón de impresora para tablas y vistas. Se abre solo al despachar una requisición, al hacer
un movimiento interno y al cuadrar un delivery. Conteo abierto = hoja a ciegas (sin existencia).
Una vista nueva con documento debe agregar su tipo aquí.

### Órdenes de compra: aprobación y correo

BORRADOR → (POR_APROBAR) → ENVIADA. Sin `ordenes_compra.aprobar` solo se puede "Enviar a aprobación"
(`OrdenCompraService::solicitarAprobacion`); `aprobar()` revalida el permiso. "Aprobar y enviar"
puede mandarla por correo con el PDF (`App\Mail\OrdenCompraEnviada`, anota `enviada_a/enviada_en`).
Todo correo de la empresa va por `App\Support\CorreoEmpresa::enviar()`: usa el Gmail de la
empresa (Datos de la empresa → Correo: `empresa_configuracion.correo_usuario` + `correo_clave`
cifrada, contraseña de aplicación; host/puerto opcionales, por defecto smtp.gmail.com:587) y, si
no hay, el MAIL_* del servidor con reply-to al correo de la empresa.

### Caja: entradas/salidas y cierre

`ArqueoCajaService::resumen()` es el único cálculo de totales del turno (cierre, PDF Z/X y tope de
salidas). Efectivo esperado = fondo + cobrado en efectivo − vuelto − devoluciones en efectivo +
entradas − salidas. `registrarMovimiento()` (tabla `movimientos_caja`, motivos en
`App\Enums\MotivoMovimientoCaja`): solo quien tiene la caja (o `arqueo.cerrar_ajeno`), caja abierta
(bloquea el arqueo), una salida no deja la gaveta en negativo y sin `caja.autorizar_salida` exige el
PIN de un supervisor (queda en `autorizado_por`). Acción `movimientoCaja` en los tres POS
(`caja.movimientos`). Al cerrar se puede contar billete por billete (`DENOMINACIONES`, se guarda en
`conteo_billetes`). Se cierra en dos pasos: cuenta y luego ve apertura, vendido y lo que debe haber
(`revisarCierre()` / `desgloseCierre()`, vista `filament/arqueo/revision`), y puede contar otra vez; la diferencia del primer
conteo queda en `primera_diferencia` y la ve el dueño en el arqueo. El PDF del arqueo es el Z (cerrado) o el corte X (abierto).

Tarjeta: el sistema no pasa la tarjeta (eso es del verifone); solo anota `ventas.aprobacion_tarjeta` (opcional, un código por tarjeta
separados por coma). `VentaService::normalizarAprobacion()` rechaza más de 12 caracteres para que nadie guarde el número de la tarjeta.
Sale en la factura y en el cierre (`ArqueoCajaService::cobrosConTarjeta()`); se corrige con `anotarAprobacion()`.

### Delivery (colmado/minimarket)

`App\Services\DeliveryService` + página Ventas → Delivery (`Modulo::VENTAS_DELIVERY`). El motorista
(`users.es_motorista`) tiene un turno (`turnos_delivery`, uno abierto por motorista): al abrirlo el
fondo de cambio SALE de la caja de quien abre (movimiento `FONDO_DELIVERY`). En el POS se marca
"Delivery" (`delivery.asignar`; Facturación y Caja con el partial `delivery-pos`, POS táctil con `entrega-pos`: botones "Se lo lleva ahora | Delivery | Se despacha después" → `elegirEntrega()`, que quita el cargo de envío al dejar el delivery; el modal de cobro táctil es de dos columnas con el total y el botón siempre a la vista): motorista, dirección, si cobra él; el cargo es el producto de
servicio `ENVIO` de la empresa (su precio = cargo) y la entrega (`entregas_delivery`) se liga en la
misma transacción que la venta. El efectivo de lo que cobra el motorista NO cuenta en la caja
(`ArqueoCajaService::resumen`, `efectivo_en_delivery`). Estados pendiente → en camino → entregado |
devuelto (devuelto anula la venta). Cerrar (`delivery.gestionar`) exige no tener entregas abiertas;
esperado = fondo + efectivo neto cobrado; lo contado ENTRA a la caja de quien cierra
(`LIQUIDACION_DELIVERY`) y queda la diferencia. Configurable (Ajustes de facturación → Delivery,
`empresa_configuracion.delivery_rendir_cada_entrega`): encendido, el motorista rinde el efectivo de
cada entrega al volver (`DeliveryService::rendirEntrega()`, botón "Recibir dinero": entra como
`LIQUIDACION_DELIVERY` a la caja de quien recibe y se anota en `entregas_delivery.rendido_*`) y
`asignar()` no le da otro delivery mientras deba (`efectivoSinRendir()`); lo rendido ya no se pide al
cuadrar. "Recibir dinero" también funciona con la opción apagada. Ferretería no usa esto: usa Despachos.

### Restaurante (mesas y comandas)

`App\Services\ComandaService` + página Restaurante → Mesas (`App\Filament\Pages\Mesas`,
`Modulo::RESTAURANTE`, perfil `PerfilEmpresa::RESTAURANTE`). Es un módulo de Vendix, no copia del de
facturacion-ecf. `comandas` = cuenta abierta (`TipoComanda`: mesa, llevar, delivery); la mesa no guarda
estado: está ocupada si tiene comanda viva (índice único parcial `comandas_mesa_abierta_unica`).
Todo cambio bloquea la comanda; el precio se fija al pedir y lo lee el servidor. Varias presentaciones
activas de un producto = un botón por tamaño en el menú. La existencia se revisa al PEDIR (contando
otras cuentas abiertas), porque al cobrar ya se sirvió.

- Pantalla completa (layout base, como el POS táctil): solo el plano; la cuenta es un cajón que sale al
  tocar una mesa y «Agregar artículos» abre el menú con `productos.imagen`. El plano se dibuja ahí mismo
  («Editar plano», `mesas.administrar`): piezas en unidades de 1200 x 700 (`Mesa::PLANO_*`), mesas en
  `mesas` (x, y, ancho, alto, giro, forma) y paredes, barra, caja... en `areas_restaurante.elementos`.
  `PlanoService::guardar()` valida todo lo que manda el navegador; una mesa quitada se borra, o se
  desactiva si tiene historial, y no se puede quitar con la cuenta abierta. El reparto de sillas está
  en `Mesa::sillas()` y repetido en el editor (JavaScript de `mesas.blade.php`): cambiar los dos.
- Unir mesas: `mesas.unida_comanda_id` = la cuenta de otra mesa que también ocupa esta. Para saber si está libre usar
  siempre `Mesa::cuenta()` / `Mesa::libres()`, no `comandaViva`. `ComandaService::unir()` ocupa las libres y absorbe las
  cuentas abiertas (la otra queda CANCELADA, "Unida a C-..."); `separar()` suelta la mesa, no lo pedido. Al cerrar la
  cuenta no se limpia el campo: solo cuenta si esa comanda sigue viva.
- Dividir cuenta (`ComandaService::dividir()`, `partials/mesas-dividir`). «Cada quien lo suyo»: `comandas.cuentas` + `comanda_detalles.cuenta`;
  lo compartido se parte en cantidades (1/3 = 0.333, 0.333, 0.334) y todo queda repartido. `cobrar()` con `cuenta` saca esa parte a una comanda
  que nace COBRADA (`dividida_de`) con su factura; la mesa sigue con la original hasta la última. «Partes iguales»: UNA factura con
  `forma_pago = varios` y `pagos` (`desgloseVarios()`), que se guarda como mixto con efectivo, tarjeta y transferencia. La cocina ve siempre
  el pedido entero (`DocumentoComanda::pedido()`).
- Cocina: cada `enviar()` numera un envío (`comanda_detalles.envio`) y se imprime solo lo nuevo. Lo
  enviado no se borra: `anularLinea()` exige `comandas.anular` y motivo, guarda quién y sale un aviso.
  Envío 0 = línea que no va a cocina (cargo `ENVIO` del delivery).
- Tablet: el cobro es una pantalla propia (`partials/mesas-cobro.blade.php`, `cobroMesa()` en `mesas.blade.php`) con números en
  pantalla, porque el teclado de Android tapa media tablet acostada. Un monto nuevo ahí va con esas teclas, no con un `input`.
- Caja del turno en Mesas (botón «Caja», `partials/mesas-caja`): abrir, entradas/salidas y cerrar la propia, sin salir de ahí.
  El turno SIEMPRE se abre en una caja registradora (`ArqueoCajaService::cajaParaAbrir()`): una sola se toma sola, con varias se
  elige, una ocupada no se puede abrir y si no hay ninguna se crea «Caja 1». Facturación todavía abre turnos sin registradora.
  Rol Cajera (`RolesEmpresaService::PERMISOS_CAJERA`): `erp:sincronizar-permisos` lo crea si falta, sin pisarlo.
- `cobrar()` exige caja abierta, envía lo pendiente, registra la venta (`OrigenVenta::RESTAURANTE`) y
  liga el delivery al motorista en la misma transacción. Efectivo, tarjeta y vuelto los valida el service.
- Áreas de comanda (`areas_comanda`, Restaurante → Dónde sale la comanda): cada una con su impresora (vacía = la de cocina). Se elige
  en la categoría y el producto la puede cambiar o decir «No sale en comanda» (`TieneAreaDeComanda`, `Producto::destinoComanda()`).
  `DocumentoComanda::cocinaPorArea()` / `anulacionPorArea()` dan un papel por área y dividen los combos; `imprimirPorArea()` manda cada
  uno a su impresora (los de navegador, juntos en una ventana). No confundir con `areas_restaurante` (Salón, Terraza).
- Papeles: `App\Support\DocumentoComanda` (cocina, anulación, cuenta) es la única fuente para térmica
  (`ImpresionComandaService`) y navegador (`route('comandas.imprimir')`). Sin impresora con módulo
  Cocina, la comanda sale por la de Facturación. Cocina y anulación llevan arriba un blanco para el gancho
  (`LINEAS_PARA_EL_GANCHO`) y una línea entre artículos; la cuenta del cliente no.
- Permisos: `comandas.tomar`, `comandas.cobrar`, `comandas.dividir` (también el pago entre varios), `comandas.anular`, `mesas.administrar`. Roles Mesero y Cajera solo
  en empresas con perfil restaurante. Demo: `RestauranteDemoSeeder` (`demo-restaurante`).
- Extras (`GrupoExtra` → `OpcionExtra`, Restaurante → Extras; `minimo`/`maximo` por grupo): `ExtrasService::resolver()`
  valida lo tocado y devuelve la copia que se guarda en `comanda_detalles.extras`; el precio va sumado en
  `precio_unitario`. A la venta llegan en `lineas[].extras` (solo desde un service): entran en la descripción.
- Combos y recetas: una tabla, `producto_componentes` (tipo `combo` | `receta`), pestaña Restaurante del producto.
  El producto queda con `controla_stock = false`. Un combo no lleva otro combo ni ingredientes sueltos. La receta puede
  ir por tamaño (`presentacion_id`) y en otra unidad de la misma familia (`UnidadIngrediente`: compra en lb, receta en oz).
- Ingrediente = `productos.es_insumo`: se compra, cuenta y merma como cualquiera, pero no se vende (`Producto::vendibles()`
  en toda pantalla de venta; `VentaService` lo rechaza). Pantalla propia: Restaurante → Ingredientes.
- `Modulo::RESTAURANTE_INGREDIENTES` lo enciende solo el super-admin (Empresas → Módulos) y nace apagado, también en
  empresas sin fila (`habilitadoSinFila()`). Preguntar siempre `Empresa::controlaIngredientes()`. Apagado: las recetas se
  conservan pero no rebajan; extras y combos siguen.
- `ConsumoService` es el único que calcula qué más sale del inventario y su costo. `VentaService::registrar()` lo guarda en
  `detalle_venta_consumos` (vale para cualquier POS); anular y devolver reponen ESO, no la receta de hoy. Un ingrediente
  agotado no impide cobrar (queda en negativo y sale en alertas); un artículo de un combo sí, y se revisa al pedir.
- Anular o cancelar algo ya preparado puede sacar lo gastado como merma (casilla "La cocina ya lo preparó").
- Devoluciones: `detalle_ventas.detalle_original_id` dice qué línea se devolvió (el mismo plato puede ir dos veces).
- Ofertas (`PromocionService`, módulo Promociones): valen por `comanda_detalles.pedido_en` (cuándo se pidió), no por la hora del cobro;
  `lineas[].pedido_en` solo lo pone un service. `Promocion::aplicaEn()` mira fechas, `dias` y horas (pueden cruzar la medianoche). Se
  calcula por producto sobre todas sus líneas: el 2x1 junta rondas y regala la más barata; con cuenta dividida, dentro de cada parte.
  Gana la que más descuenta, no se suman. `previsualizar()['ofertas']` (nombre => monto) es lo que explican la cuenta y la pantalla.
- Pendiente: 10 % de propina legal (no se
  calcula: afecta total, ticket, 607 y e-CF) y vender sin internet (no pasa al respaldo local).

### Despachos (ferretería)

Se cobra primero; la mercancía sale después y por partes. `ventas.estado_despacho` (null = se
entregó en mostrador; pendiente | parcial | completo). En el POS "Se despacha después" lo marca en
la misma transacción; una factura ya hecha se manda desde la página (si no tiene conduces). Página
Ventas → Despachos (`Modulo::VENTAS_DESPACHOS`, `despachos.ver` / `despachos.despachar`):
`DespachoService::despachar()` crea un conduce (`despachos`, numerado `CD-000001` por empresa,
bloqueando la fila de la empresa) con `detalle_despachos` por línea; nunca más de lo pendiente; los
servicios no se despachan. El inventario ya bajó al facturar: lo pendiente es mercancía vendida en el
patio. PDF `route('despachos.pdf')` con firmas. Con conduces, `VentaService::anular()` se niega (se
hace devolución).

### Cotizaciones

Solo cotizan: VIGENTE → (FACTURADA | ANULADA); vencida = pasó el final de su día de vencimiento
(`Cotizacion::vencida()`, `estadoMostrado()`). Sin descuento por línea: un descuento GENERAL de la
tabla `descuentos` marcado `en_cotizaciones` (sin PIN), guardado con su `descuento_porcentaje`; el
ITBIS se calcula sobre la base descontada (`CotizacionService::guardarLineas()`). Los descuentos
marcados `en_pos` son los que la caja ofrece (con PIN). Si el cliente vuelve, la caja la HALA
(`PuntoDeVenta::cargarCotizacion()`, búsqueda por número o cliente, F6): carga productos, precios,
cliente y descuento (autorizado por quien cotizó). Vencida no se carga: "Volver a cotizar"
(`duplicar()`) copia productos con el precio de hoy. `cotizacionId` es `#[Locked]`; al cobrar se
bloquea la cotización y queda FACTURADA con su `venta_id` en la misma transacción. Estados
viejos (borrador/enviada/aprobada) siguen abiertos por compatibilidad.

### Hora

La aplicación y la conexión de PostgreSQL corren en `America/Santo_Domingo` (`config/app.php`,
`config/database.php`); antes era UTC y lo vendido después de las 8:00 p. m. caía en el día siguiente. Las
columnas no guardan zona: una fecha externa con zona (PAC, licencia, respaldo) pasa por
`->setTimezone(config('app.timezone'))` antes de guardarse, y `createFromTimestamp()` lleva la zona como
segundo parámetro. La migración `fechas_a_hora_dominicana` convirtió lo guardado (no se revierte: hacer
respaldo antes). Con PC de respaldo, actualizar primero el VPS y enseguida la PC.

### Factura impresa

`App\Support\FacturaImpresa` es la única fuente de lo que dice una factura (negocio, datos, totales, pago) para el
PDF, el ticket del navegador y la térmica: un dato nuevo se agrega ahí. Monto bruto = `ventas.subtotal` (sin ITBIS, antes
del descuento); el ITBIS sale siempre, aunque sea 0. `ventas.numero` = número de factura corrido por empresa
(`Venta::creating`, con candado de asesoría); al usuario se le muestra `Venta::referencia()`, no el id. Una PC de respaldo
no numera: lo hace el VPS al recibir la venta. El logo se imprime en la térmica como imagen (`logoTermico()`); si falla, el
ticket sale sin él.

### Origen de cada venta

- `ventas.origen` (`App\Enums\OrigenVenta`): pantalla o flujo que cobró (POS, POS táctil,
  cotización). Lo pasa quien llama a `VentaService::registrar()`
  en `$datos['origen']`, nunca el navegador; sin él queda `pos`. Las notas de crédito/débito
  heredan el de la venta que modifican. Un flujo nuevo que cobre debe agregar su caso.

### Respaldo local sin internet (en construcción por fases)

El VPS es SIEMPRE la fuente principal. Cada tienda puede tener una PC de respaldo
(`VENDIX_MODO=respaldo`, `config/respaldo.php`) que copia del VPS lo necesario para vender y, si se
va el internet, factura con NCF apartados; al volver, sube lo pendiente.

- Fase 1 (hecha): copia VPS → respaldo. VPS: `nodos_respaldo` (token solo en hash,
  `respaldo:crear-nodo {empresa} {nombre}` lo muestra una vez), API `routes/respaldo.php`
  (`/api/respaldo/v1/{estado,datos,bloques-ncf}`, middleware `AutenticarNodoRespaldo`,
  `throttle:respaldo`). `TablasRespaldo` define qué tablas viajan (orden padre → hijo, solo de la
  empresa del nodo, nunca claves del PAC/certificado/correo). `ExportadorRespaldo` pagina por cursor
  "updated_at|id"; `ImportadorRespaldo` guarda con los MISMOS ids del VPS (`respaldo:sincronizar`,
  cada minuto solo en modo respaldo). `ReservaNcfRespaldo` aparta bloques
  (`bloques_ncf_respaldo`) avanzando la secuencia del VPS con la fila bloqueada: nunca se repite un
  NCF. En modo respaldo no corre `ecf:procesar-pendientes` (no tiene claves del PAC).
- Fase 2 (hecha): la caja abre siempre la dirección del respaldo. `PuenteAlVps` (middleware global,
  solo en modo respaldo) pasa cada request tal cual al VPS si `EstadoVps::enLinea()` (pregunta a
  `/up`, recuerda 10 s); cambia las URLs del VPS por la del respaldo en la respuesta y quita
  `Secure` de las cookies si el respaldo va por http. Si no contesta (o se cae en medio), atiende
  el respaldo con su copia y la franja `filament/hooks/modo-respaldo` (consulta
  `/respaldo-local/estado`, que nunca se pasa al VPS, y ofrece volver cuando hay internet). La
  sesión del respaldo usa otra cookie (`<cookie>_respaldo`): sin internet se entra con el mismo
  usuario y clave.
- Fase 3 (hecha): sin internet no se copian filas, se anotan OPERACIONES pequeñas
  (`respaldo_operaciones`, `OperacionesRespaldo::anotar()` dentro de la misma transacción):
  `abrir_caja` (en `ArqueoCajaService::abrir`) y `venta` (en `VentaService::registrar`, con sus
  `$datos`, el NCF y la hora). El NCF sale del bloque apartado (`SecuenciaNcfService::siguiente`
  en modo respaldo), el inventario puede quedar negativo, y cerrar caja, entradas/salidas, delivery
  y despacho se niegan sin internet. `PuenteAlVps` sin internet solo deja POS/Caja/tickets (lo
  demás redirige a Facturación con `?solo_venta=1`). Las cajas abiertas aquí usan ids desde
  `OperacionesRespaldo::ID_LOCAL_DESDE` (9e12) y `arqueos_caja` abiertos se copian del VPS para
  seguir en la misma caja. `respaldo:sincronizar` primero sube (tandas de 25, en orden, se detiene
  al primer fallo y reintenta al minuto) y después baja. VPS: `ReproductorRespaldo` (POST
  `/operaciones`) ejecuta cada operación con los servicios de siempre una sola vez por uuid
  (`respaldo_operaciones_recibidas`), mapea cajas locales en `respaldo_ids` y registra la venta con
  `VentaService::registrarDesdeRespaldo()` (NCF y fecha del respaldo; el e-CF sale por el flujo
  normal y se envía dentro de las 72 h).
- Pendiente: fase 4 (pruebas de cortes), fase 5 (instalador).

## Regla de tenancy para features nuevas

Toda tabla de negocio nueva (cabecera) DEBE llevar, desde el primer commit que la crea:

- `empresa_id` (FK a `empresas`, con índice; `restrictOnDelete()`, no cascade — no se borra el
  historial de una empresa por accidente al desactivarla).
- Relación `empresa(): BelongsTo` en el modelo, y `empresa_id` en su `$fillable`.
- Scoping manual de cualquier `Select`/`Repeater`/`CheckboxList`/`SelectFilter` que cargue
  registros relacionados (proveedores, productos, usuarios, etc.): el global scope automático de
  Filament (`BelongsToTenant::registerTenancyModelGlobalScope`) **no protege** una consulta directa
  al modelo (`Model::query()`, `Model::find()`, `->options(fn () => Modelo::query()...)`), ni
  siquiera dentro de un `->relationship()` — verificado empíricamente (T5): solo protege lo que el
  propio Resource arma en su `getEloquentQuery()`. Con `->relationship()` usa el parámetro
  `modifyQueryUsing`; con consultas manuales, agrega `->where('empresa_id', Filament::getTenant()->id)`
  a mano.
- Pantallas del súper administrador (Empresas) que escriben en OTRA empresa: siempre dentro de `App\Support\EnEmpresa::hacer($empresa, ...)`.
  Con una empresa abierta, Filament filtra por ella y se la asigna a todo registro nuevo aunque se le pase otro `empresa_id`: el
  usuario de un cliente quedaba en la empresa abierta. En los tests hay que abrir antes la pantalla con `$this->get()`; si no, no falla.
- Su caso correspondiente en el enum `App\Enums\Modulo` si el feature tiene su propio
  Resource/Page en el menú (ver `App\Filament\Concerns\RestringidoPorModulo`).
- En Services/Jobs: derivar `empresa_id` EXPLÍCITAMENTE de un parámetro `Empresa $empresa` (o de
  una entidad relacionada ya validada), nunca de `Filament::getTenant()` ambiente — falla fuera
  del ciclo de vida de una request de panel (colas, comandos, tests). Si el service recibe ids de
  entidades relacionadas (proveedor, producto...) que vienen de un formulario, son
  client-controllable: revalida ahí mismo que pertenezcan a `$empresa` antes de usarlas.
- `firstOrCreate()`/`updateOrCreate()`: `empresa_id` va en la CLAVE DE BÚSQUEDA (primer array), no
  solo en los valores — de lo contrario se puede reutilizar el registro de otra empresa (bug real
  detectado en T1 con PuntoDeVenta, y de nuevo en T5 con roles de prueba sin `empresa_id`).
- Rutas fuera del panel de Filament (PDF, export, endpoints públicos): el scoping del panel no
  corre ahí. Verificar a mano con `$request->user()->perteneceAEmpresa($registro->empresa_id)`
  (`abort_unless(..., 403)`) antes de servir cualquier dato.

Antes de dar por buena la tenancy de un feature nuevo, escribir (o extender)
`tests/Feature/AislamientoEntreEmpresasTest.php` con al menos: cada empresa solo ve sus propios
registros en el índice, no puede descargar/ver los de otra por URL, y crearlos los asocia
automáticamente a la empresa activa.

## e-CF (Comprobante Fiscal Electrónico)

Flujo: `VentaService` → `VentaObserver` → `EnviarEcfJob` (cola `ecf`) →
`EnvioEcfService` → `EcfBuilder` (JSON) → `DgiiGatewayInterface` (PAC).

- `EcfBuilder` solo **mapea** montos ya calculados por `VentaService`/`ImpuestoStrategy` al formato
  JSON del e-CF DGII; nunca recalcula. Solo soporta tipos 31, 32, 33, 34
  (`TipoComprobante::soportadoPorEcfBuilder()`); los demás electrónicos (44, 45, 46) se rechazan
  con `EcfInvalidoException`.
- `DgiiGatewayFactory::make($empresa)` resuelve el gateway por empresa: `FakeGateway` en tests
  (`DGII_FAKE_GATEWAY=true` en `phpunit.xml`), `EcfPlatformGateway` en producción.
  `DGII_FORZAR_GATEWAY_REAL=true` permite usar el gateway real en local, pero SOLO para
  `TesteCF` (nunca producción).
- `EnvioEcfService` valida que `dgii_base_url` y `dgii_api_key` estén configuradas antes de
  enviar; si falta alguna, rechaza con motivo claro sin intentar la conexión. En el formulario de
  empresa son "las dos o ninguna" (`requiredWith`), no obligatorias siempre.
- `SecuenciaNcfService::tiposDisponibles()` no ofrece al POS electrónicos de venta sin soporte en
  el builder (44, 45, 46), aunque tengan secuencia cargada.
- `TasaItbis::EXENTO` (`IndicadorFacturacion` = 4) es distinto de `TasaItbis::CERO`
  (`IndicadorFacturacion` = 3): exento no graba ITBIS y va a `MontoExento`, no a `MontoGravadoI3`.
- `IndicadorMontoGravado` va siempre que haya algo gravado: 1 si `precio_incluye_itbis`, 0 si no.
- `MontoItem` = precio × cantidad − descuento en las unidades del precio (`EcfBuilder::montoItem()`): con ITBIS incluido
  va CON su ITBIS; los totales siempre sin él. `CantidadItem` admite 2 decimales: 1.237 lb sale 1.24 con el precio
  ajustado para que `MontoItem` no cambie. `UnidadMedida`: 43 unidad y servicios, 23 libra, 21 kilogramo.
- La Nota de Crédito (34) no lleva `TablaFormasPago`.
- Rechazados: un e-NCF rechazado por la DGII (`Venta::rechazadaPorLaDgii()`: RECHAZADO con `pac_id`) no se reusa.
  «Emitir con nuevo e-NCF» (`VentaService::reemitirRechazada()`, `ecf.gestionar`) toma el siguiente número, guarda el viejo en
  `ventas.ncf_rechazados` y deja corregir el cliente. Un rechazo propio antes de enviar (sin `pac_id`) sí se reenvía igual.
- `AlertasWidget::alertasEcfSinEnviar()`: e-CF que nunca salió, amarillo a la hora y rojo al día (la DGII da 72 h).
- Pago: `VentaService::resolverPago()` no acepta montos negativos, ni tarjeta + transferencia por más del total, ni recibido
  de menos; recalcula el vuelto. No aplica a crédito ni a lo vendido sin internet.
- Redondeo half-up (nunca truncar) en nota de débito, compras y devoluciones de compra; la cotización usa la misma
  `ImpuestoStrategy` que la venta. Todo en `AuditoriaCalculosTest`.
- Proveedor: IMECF (`https://ecf.imendozasoftware.com/docs`), API V1 con cuerpo en formato DGII. Base URL
  `https://ecf.imendozasoftware.com/api/v1`, `X-API-Key` por empresa. Sus estados en cola (`EN_COLA`...) = EN_PROCESO: se consultan,
  nunca se reenvían. Si un envío falla se busca por e-NCF (`/ecf/by-encf`) antes de darlo por no enviado. Consultar RNC es de su plan Pro.
- El proveedor asigna el e-NCF de SU secuencia: `EnvioEcfService::tomarNumeroDelProveedor()` deja en la venta el que se firmó. Un 400/422
  es dato inválido (RECHAZADO sin `pac_id`, se corrige y reenvía), no error de red.
- Campos según sus ejemplos V1: `TablaFormasPago.FormaDePago`, `MontoGravadoTotal`, `TotalITBIS3`. Propina legal (pendiente): 10 % de la
  base sin ITBIS, `ImpuestosAdicionales` código 001 en totales y `TablaImpuestoAdicional` por ítem; se suma a `MontoTotal`.
- `CodigoModificacion` en NC: 1 = anulación total, 3 = corrección de montos (parcial o manual).
- `ecf_fecha_firma` (datetime, nullable) se extrae de la respuesta del PAC; si no viene y el
  e-CF quedó aceptado, se lee `FechaHoraFirma` del XML firmado. Se muestra en PDF y ticket.
- Impresos (`App\Support\RepresentacionImpresa`, misma regla en PDF, ticket y térmica): el QR
  sale en cuanto el e-CF está FIRMADO (tiene código de seguridad), aceptado o no — el código
  sale de la firma, no de la DGII. Mientras no esté aceptado lleva la leyenda oficial de
  contingencia (72 horas); sin firma, «pendiente de firma». Rechazado: sin QR y con aviso. Si el PAC no trae `dgii_url`, la URL se
  arma con el formato ConsultaTimbre/ConsultaTimbreFC. Un e-CF lleva además el título exacto por tipo (`TITULOS`), fechas
  dd-mm-aaaa, motivo de la nota en palabras, municipio y provincia (Datos de la empresa), «E» en lo exento, Subtotal
  gravado/exento y Total ITBIS. `esperarFirma()` aguarda hasta `DGII_ESPERA_IMPRESION` (4 s) a que la cola firme.
  `qrSrc()` da PNG con imagick y SVG sin él.
- `EcfBuilder` recorta `NombreItem` a 80 caracteres y nunca declara en efectivo más que el total.
- Comando de diagnóstico: `php artisan ecf:diagnostico {venta_id}` (solo lectura, no envía nada).

## Datos demo (seeders)

`DatabaseSeeder` = `FilamentAdminSeeder` + `RolePermissionSeeder` + `VeterinariaDemoSeeder` +
`VerduleriaDemoSeeder` + `FerreteriaDemoSeeder` + `TiendaRopaDemoSeeder` (`demo-tienda`, "Boutique Estilo RD": ropa y calzado sin comprobante, cada talla con su código; admin@tienda.test PIN 1234) + la demo de ventas ( una sola empresa tipo B
`demo-ferreteria` con 14 días de historial, caja abierta con movimientos, cotización vigente y pedido
en espera; admin PIN 1234). Cada vertical crea TRES empresas (slugs
`demo-{vertical}-informal|tipo-b|ecf`) con la base común `Database\Seeders\Concerns\SiembraEmpresaDemo`:
informal (sin ITBIS, solo sin comprobante), tipo B (ITBIS incluido, B01/B02/B04) y e-CF (ITBIS
aparte, E31–E34, sin "sin comprobante"). Son idempotentes y abortan en producción.
`tests/Feature/SeedersDemoTest.php` los corre dos veces y valida totales y aislamiento. Prefijo
de secuencia = serie + tipo (`E31`, `B02`): el servicio agrega el secuencial.

## Inventario (Kardex)

`App\Services\InventarioService::registrarMovimiento()` es el único punto que mueve stock. Bloquea
la fila del producto y la de su localidad con `lockForUpdate`, y lanza
`App\Exceptions\StockInsuficienteException` si la LOCALIDAD quedaría negativa. Debe invocarse
dentro de una transacción abierta por el llamador. Cada movimiento guarda `costo_unitario` y la
localidad con su existencia antes/después.

### Sucursales y localidades

- `sucursales` → `localidades` (tipo `venta`, `recepcion` o `almacenaje`) → `stock_localidades`.
  Una localidad de venta y una de recepción activas por sucursal (índice parcial). Toda empresa
  nace con la sucursal Principal y Tienda/Recibo/Almacén (`LocalidadService::asegurarEstructura`).
- `stock_localidades` es el número real; `productos.stock` es el total de la empresa y lo mantiene
  InventarioService. Un cambio directo de `productos.stock` (alta con stock inicial, importación)
  se refleja en la Tienda de la principal vía `ProductoObserver` → `sincronizarDiferencia()`.
- Venta: descuenta de la localidad de venta de la sucursal de la caja, si no del usuario, si no
  la principal. Solo esa localidad puede quedar en negativo (y solo con `permite_stock_negativo`).
- Compra: entra a la localidad elegida o, por defecto, a Recepción si `compras_a_recepcion`
  (empresas nuevas) o a Venta si no. Anular/devolver saca de donde entró.
- Requisiciones (`RequisicionService`): crear (destino de mi sucursal) → [aprobar, si es entre
  sucursales y la config lo pide] → despachar (sale del origen; solo la sucursal origen) →
  recibir (entra al destino; solo la sucursal destino; lo no recibido queda como faltante).
  Movimiento interno = mismo documento en un paso, dentro de una sucursal (`MI-`).
- Visibilidad (`App\Support\ExistenciaVisible`): de su sucursal, por localidad; de otras, solo
  el total. `sucursales.administrar` ve y opera todo.
- Recepción: solo SUMA existencia por compra/recepción de OC (o el reverso de una devolución a
  proveedor). Requisiciones, movimientos internos, ajustes y conteos no pueden sumarle.
- Conteos físicos (`ConteoService`): a ciegas (la UI no muestra el sistema mientras se cuenta);
  la existencia se fija por línea al contarla y el ajuste se aplica sobre la actual (se cuenta con
  la tienda abierta). Aprobar por encima de `conteo_umbral_aprobacion_admin` exige
  `sucursales.administrar`. Un conteo abierto por localidad.
- Alertas diarias (`inventario:alertas`, 7:30): mercancía en recepción sin moverse N días y
  resumen antirrobo de ayer (`AlertaAntirroboService`, umbrales por empresa).

Importar productos (`App\Services\ImportarProductosService`, Productos → Importar desde Excel;
plantilla en `route('productos.plantilla')`): .xlsx/.csv, busca por código (sin mayúsculas) dentro de
la empresa, crea o actualiza; todo o nada (si una fila falla no se importa ninguna y se listan los
errores por fila). La existencia solo se usa al crear (llega a la Tienda vía `ProductoObserver`);
a un producto existente no se le toca: eso es un conteo. Categorías nuevas se crean.
Columna «Controla inventario (si/no)»: vacía = sí; en una empresa con perfil restaurante, solo si la fila trae existencia (un plato con
inventario en 0 no se deja pedir en Mesas).

Mermas (`App\Services\MermaService`, Inventario → Mermas): no tienen tablas propias. Cada merma es
un movimiento SALIDA con origen `merma`, su `motivo` (`App\Enums\MotivoMerma`) y su costo. Anular
registra una ENTRADA con `revierte_movimiento_id` apuntando a la original (índice único: no se
revierte dos veces); nada se borra. Las mermas de devoluciones de clientes llevan
`referencia_id` y no motivo, y no se anulan desde ahí. Permisos `inventario.mermas` (registrar y
ver) e `inventario.mermas_anular`. El reporte Margen por producto resta la merma vigente del rango
(`ganancia_real`).
