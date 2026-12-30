<?php

use App\Http\Middleware\EstablecerEmpresaPermisos;
use App\Http\Middleware\PuenteAlVps;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Auth\Middleware\AuthenticatesRequests;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            Route::middleware('api')->group(base_path('routes/respaldo.php'));
            Route::middleware('api')->group(base_path('routes/impresion.php'));
        },
    )
    ->withMiddleware(function (Middleware $middleware) {
        // PC de respaldo: con internet pasa todo al VPS; sin internet atiende ella (no hace nada
        // fuera de VENDIX_MODO=respaldo).
        $middleware->prepend(PuenteAlVps::class);
        // Túnel de Cloudflare o proxy en la misma máquina o red: recibe https y entrega http. Sin creerle
        // el X-Forwarded-Proto, las URL firmadas no cuadran y no se puede subir ninguna foto (401).
        // Solo redes privadas: desde internet cualquiera podría inventarse esas cabeceras.
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_PROTO,
        );

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);

        // La DGII llama estas dos URLs directamente (sin sesión de nuestro panel, no hay forma de
        // que traigan un token CSRF): la seguridad la da RecepcionEcfService (RNC/tamaño/registro),
        // no la sesión.
        // La app no tiene una ruta llamada "login" (el login es el del panel de Filament). Sin
        // esto, abrir un PDF o cualquier ruta con `auth` con la sesión vencida daba error 500
        // ("Route [login] not defined") en vez de llevar al login.
        $middleware->redirectGuestsTo(fn () => route('filament.admin.auth.login'));

        $middleware->validateCsrfTokens(except: [
            'fe/recepcion/api/ecf',
            'fe/aprobacioncomercial/api/ecf',
        ]);

        // CRÍTICO: la posición en el array ->middleware() del panel (ver AdminPanelProvider) NO
        // garantiza el orden real de ejecución. Laravel reordena todo middleware "conocido" (con
        // prioridad asignada, como Authenticate/SubstituteBindings) según esta lista de
        // prioridad, sin importar en qué array se registró — confirmado con
        // `artisan route:list --json`, que mostró a Authenticate ejecutándose ANTES de
        // EstablecerEmpresaPermisos pese a estar declarado después en el array. Sin esto,
        // canAccessPanel() (dentro de Authenticate) corre sin contexto de empresa fijado.
        //
        // El "before" tiene que ser la INTERFAZ AuthenticatesRequests, no
        // Illuminate\Auth\Middleware\Authenticate ni menos Filament\Http\Middleware\Authenticate
        // (su subclase): la lista de prioridad por defecto del framework solo trae la interfaz
        // (confirmado inspeccionando Kernel::$middlewarePriority en tinker), y el método que
        // registra el prepend (Kernel::addToMiddlewarePriorityRelative) busca coincidencia EXACTA
        // de string, no por herencia. El SortedMiddleware que sí ordena cada request resuelve
        // subclases/interfaces contra la lista (recorre class_implements()+class_parents()), así
        // que anclar a la interfaz es lo único que funciona para las dos clases concretas.
        $middleware->prependToPriorityList(
            before: AuthenticatesRequests::class,
            prepend: EstablecerEmpresaPermisos::class,
        );
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $exceptions->renderable(function (UniqueConstraintViolationException $e) {
            if (request()->expectsJson() || request()->header('X-Livewire')) {
                Notification::make()
                    ->title('Registro duplicado')
                    ->body('Ya existe un registro con estos datos. Verifica los campos únicos e intenta de nuevo.')
                    ->danger()
                    ->send();

                return back();
            }
        });
    })->create();
