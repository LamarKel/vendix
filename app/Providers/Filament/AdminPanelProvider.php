<?php

namespace App\Providers\Filament;

use App\Filament\AvatarProviders\InicialesAvatarProvider;
use App\Filament\Pages\Auth\EditProfile;
use App\Http\Middleware\EstablecerEmpresaPermisos;
use App\Http\Middleware\VerificarLicencia;
use App\Models\Empresa;
use App\Support\Respaldo\EstadoVps;
use Filament\Actions\Action;
use Filament\Enums\UserMenuPosition;
use Filament\FontProviders\LocalFontProvider;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\HtmlString;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->login()
            ->profile(EditProfile::class)
            ->userMenuItems([])
            // Multi-tenant nativo de Filament: cada empresa es un tenant, identificado en la URL
            // por su slug (/admin/{empresa-slug}/...). ownershipRelationship es explícito aunque
            // coincide con el default (camelCase del modelo) para que quede documentado aquí.
            ->tenant(Empresa::class, slugAttribute: 'slug', ownershipRelationship: 'empresa')
            // No hay auto-registro: las empresas las da de alta el super-admin (EmpresaResource).
            ->tenantRegistration(null)
            // Solo tiene efecto visual real para el super-admin (varias empresas); un usuario
            // normal con una sola empresa entra directo (getDefaultTenant) y no lo necesita, pero
            // no le estorba dejarlo visible.
            ->tenantMenu()
            // Navegación en barra LATERAL (colapsable en escritorio) + barra superior compacta con
            // búsqueda, empresa y usuario. Antes era ->topNavigation(), que se desbordaba en
            // pantallas medianas.
            // Orden = orden en la barra (ver NavigationManager::get()); dentro de cada grupo
            // manda el $navigationSort de cada Resource/Page. Los grupos NO llevan ->icon(): el
            // sidebar de mobile lanza una excepción si un grupo tiene ícono y sus ítems también
            // (vendor/filament/filament/resources/views/components/sidebar/group.blade.php), y
            // se prefirió conservar los íconos de los ítems, que se ven en cada dropdown.
            ->navigationGroups([
                NavigationGroup::make('Restaurante'),
                NavigationGroup::make('Ventas'),
                NavigationGroup::make('Compras')->collapsed(),
                NavigationGroup::make('Inventario')->collapsed(),
                NavigationGroup::make('Fiscal')->collapsed(),
                NavigationGroup::make('Configuración')->collapsed(),
            ])
            ->colors([
                'primary' => [ // --primary: verde Vendix (escala explícita = variables.css; 600 es el de los botones)
                    50 => '#ECFDF6', 100 => '#D1FAE8', 200 => '#A6F2D3', 300 => '#6DE3B8',
                    400 => '#2FC796', 500 => '#12A97C', 600 => '#0C8A63', 700 => '#0B6E51',
                    800 => '#0C5742', 900 => '#0B4737', 950 => '#04281F',
                ],
                'info' => Color::hex('#0EA5E9'), // --secondary (rol "informativo" de Filament)
                'success' => Color::hex('#16A34A'), // --tertiary / --success
                'warning' => Color::hex('#F59E0B'), // --warning
                'danger' => Color::hex('#EF4444'), // --danger
                'gray' => Color::hex('#64748B'), // --neutral: gris de marca Stitch, no el gris
                // genérico de Filament — de aquí salen fondos, bordes y superficies del panel.
                // Slot extra (no es uno de los 6 nativos de Filament) para la variante "Inverted"
                // (oscuro sólido) de Stitch: se usa con ->color('dark') en una Action. Filament
                // pinta el fondo sólido de un botón con el shade 600 de su color, así que ese
                // shade tiene que ser YA el oscuro que queremos, no un tono medio autogenerado a
                // partir de un solo hex — de ahí la escala explícita en vez de Color::hex().
                // Los shades 700-950 son los mismos pasos de --neutral-900/--neutral-950 en
                // variables.css; si esos tokens cambian, actualizar también aquí (docs/estilos.md).
                'dark' => [
                    50 => '#F7F7F8',
                    100 => '#ECEDEE',
                    200 => '#D9DADD',
                    300 => '#BEC0C5',
                    400 => '#9DA0AA',
                    500 => '#6B6F7B',
                    600 => '#303136',
                    700 => '#1D1E20',
                    800 => '#141517',
                    900 => '#0D0E0F',
                    950 => '#08090A',
                ],
            ])
            // El fondo/superficies del panel salen del slot 'gray' + el modo de color, no de
            // 'primary'. El design-system del proyecto (resources/design-system/) es enteramente
            // claro: ningún archivo define variantes .dark. Estrategia documentada en
            // docs/estilos.md (sección 6): mantener el panel y el POS solo en claro hasta que
            // exista una necesidad real de modo oscuro (que implicaría escribir esas variantes).
            ->darkMode(false)
            // databaseNotifications desactivado: no se envían notificaciones de BD en el sistema y
            // el polling cada 30s genera tráfico innecesario al servidor.
            ->maxContentWidth(Width::Full)
            ->sidebarCollapsibleOnDesktop()
            ->sidebarWidth('16rem')
            ->collapsedSidebarWidth('4.5rem')
            ->favicon(asset('favicon.ico'))
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => new HtmlString('<script>try{let k="_x_collapsedGroups",v=localStorage.getItem(k);if(v&&v!=="[]"){localStorage.removeItem(k)}}catch(e){}</script>'),
            )
            // Avisos legibles (en español) cuando una acción de Livewire falla, en lugar de la
            // ventana con la página de error cruda. Ver la vista para el detalle.
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.hooks.errores-livewire'),
            )
            // Mensualidad por vencer / vencida (SuscripcionService): franja de aviso arriba.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn () => view('filament.hooks.aviso-suscripcion'),
            )
            // PC de respaldo atendiendo sin internet: franja de aviso arriba.
            ->renderHook(
                PanelsRenderHook::BODY_START,
                fn () => EstadoVps::esRespaldo() ? view('filament.hooks.modo-respaldo') : '',
            )
            // Puente al agente de impresión local (impresoras tipo AGENTE: sin diálogo).
            ->renderHook(
                PanelsRenderHook::BODY_END,
                fn () => view('filament.hooks.agente-impresion'),
            )
            ->renderHook(PanelsRenderHook::BODY_END, fn () => view('filament.hooks.tablet-impresion'))
            // Cuerpo de texto (--font-body). Filament no permite una segunda familia solo para
            // titulares vía este método: Manrope (--font-headline) se aplica en theme.css sobre
            // las hook classes de heading de Filament (fi-header-heading y similares).
            // Fuentes locales (public/fonts/erp), sin CDN: una instalación sin internet se ve igual.
            // El mismo CSS declara también Manrope.
            ->font('Inter', url: asset('fonts/erp/fuentes.css'), provider: LocalFontProvider::class)
            ->brandName('Vendix')
            // Iniciales en SVG embebido en vez de ui-avatars.com: funciona sin internet y no envía
            // nombres de usuarios ni empresas a un tercero.
            ->defaultAvatarProvider(InicialesAvatarProvider::class)
            // Menú de usuario en la barra superior: con ->topNavigation() el sidebar solo existe
            // en mobile, así que en posición Sidebar el menú desaparecería en escritorio. La
            // variante de sidebar (avatar + nombre + rol) del override
            // resources/views/vendor/filament-panels/components/user-menu.blade.php queda sin uso.
            ->userMenu(position: UserMenuPosition::Topbar)
            ->discoverResources(in: app_path('Filament/Resources'), for: 'App\Filament\Resources')
            ->discoverClusters(in: app_path('Filament/Clusters'), for: 'App\Filament\Clusters')
            ->discoverPages(in: app_path('Filament/Pages'), for: 'App\Filament\Pages')
            ->discoverWidgets(in: app_path('Filament/Widgets'), for: 'App\Filament\Widgets')
            // FilamentInfoWidget (el bloque de Documentación/GitHub que Filament muestra por
            // defecto en el dashboard) se deja fuera a propósito: es material promocional del
            // framework, no algo que un usuario del ERP necesite ver.
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // ANTES de SubstituteBindings a propósito (ver bootstrap/app.php, que lo ancla antes
            // de AuthenticatesRequests con prioridad): spatie/laravel-permission con
            // 'teams' => true necesita un contexto de empresa activo para CUALQUIER consulta de
            // roles/permisos (incluida canAccessPanel(), que corre más adelante en
            // ->authMiddleware()). Si quedara después, esas consultas se resolverían sin contexto
            // (ven todo vacío) y el binding de rutas fallaría en 404 en vez del 403 que
            // corresponde a un problema de autorización.
            //
            // isPersistent: true es OBLIGATORIO además de la prioridad: sin esto, el middleware
            // solo corre en la carga de página completa. Filament navega DENTRO del panel (tablas,
            // paginación, wire:navigate, cualquier interacción de un componente Livewire ya
            // montado) vía peticiones a /livewire/update, que Livewire enruta por SU PROPIO
            // mecanismo (Livewire\Mechanisms\PersistentMiddleware) — este solo reaplica el
            // middleware de la ruta original que esté en la lista persistente (la de Filament
            // mismo: Authenticate, IdentifyTenant, SetUpPanel... registrada en
            // FilamentServiceProvider::boot()), no la pipeline completa de la request inicial. Sin
            // marcarlo persistente, setPermissionsTeamId() nunca se ejecuta en esas peticiones: el
            // usuario entra bien (la carga inicial sí pasa por la pipeline completa), pero cualquier
            // interacción posterior ve permisos vacíos, como si no tuviera ningún rol.
            ->middleware([
                EstablecerEmpresaPermisos::class,
                VerificarLicencia::class,
            ], isPersistent: true)
            ->authMiddleware([
                Authenticate::class,
            ]);
    }
}
