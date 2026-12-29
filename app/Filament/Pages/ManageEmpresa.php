<?php

namespace App\Filament\Pages;

use App\Enums\AmbienteEcf;
use App\Models\Empresa;
use App\Models\EmpresaLicenseState;
use App\Services\LicenseService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use UnitEnum;

class ManageEmpresa extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static string|UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 1;

    protected static ?string $navigationLabel = 'Datos de la empresa';

    protected static ?string $title = 'Datos de la Empresa';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        return auth()->user()?->can('empresa.administrar') ?? false;
    }

    public function mount(): void
    {
        $empresa = $this->empresa();

        try {
            $config = $empresa->config();
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('Error al cargar la configuración')
                ->body('No se pudo leer la configuración de la empresa. Puede haber migraciones pendientes (php artisan migrate) o un problema con la clave de cifrado (APP_KEY). Detalle: '.$this->mensajeAmigable($e))
                ->danger()
                ->persistent()
                ->send();

            // Llenar con datos mínimos para que la página no explote.
            $this->form->fill([
                'razon_social' => $empresa->razon_social,
                'nombre_comercial' => $empresa->nombre_comercial,
                'rnc' => $empresa->rnc,
                'telefono' => $empresa->telefono,
                'whatsapp' => $empresa->whatsapp,
                'direccion' => $empresa->direccion,
                'municipio' => $empresa->municipio,
                'provincia' => $empresa->provincia,
                'email' => $empresa->email,
                'logo' => $empresa->logo,
            ]);

            return;
        }

        $licenseState = EmpresaLicenseState::where('empresa_id', $empresa->id)->first();

        $this->form->fill([
            'razon_social' => $empresa->razon_social,
            'nombre_comercial' => $empresa->nombre_comercial,
            'rnc' => $empresa->rnc,
            'telefono' => $empresa->telefono,
            'whatsapp' => $empresa->whatsapp,
            'direccion' => $empresa->direccion,
            'municipio' => $empresa->municipio,
            'provincia' => $empresa->provincia,
            'email' => $empresa->email,
            'logo' => $empresa->logo,
            'dgii_api_key' => $config->dgii_api_key,
            'correo_usuario' => $config->correo_usuario,
            'correo_host' => $config->correo_host,
            'correo_puerto' => $config->correo_puerto,
            'dgii_ambiente' => $config->dgii_ambiente->value,
            'dgii_base_url' => $config->dgii_base_url,
            // El certificado y su contraseña nunca vuelven al navegador: el campo de subida
            // arranca vacío siempre; solo se toca la fila si se sube un archivo nuevo (ver save()).
            'certificado_upload' => null,
            'certificado_password' => null,
            'license_key' => $licenseState?->license_key,
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->columns(2)
            ->components([
                Tabs::make('empresa')->columnSpanFull()->persistTabInQueryString()->tabs([
                    Tab::make('General')->icon('heroicon-o-building-storefront')->columns(2)->components([
                        TextInput::make('razon_social')
                            ->label('Razón social')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('nombre_comercial')
                            ->label('Nombre comercial')
                            ->required()
                            ->maxLength(255),

                        TextInput::make('rnc')
                            ->label('RNC')
                            // Texto, no número: un campo numérico quita los ceros a la izquierda y una cédula
                            // 001-1234567-8 se guardaba como 112345678. Los dígitos los exige el regex.
                            ->inputMode('numeric')
                            ->regex('/^\d{9}(\d{2})?$/')
                            ->validationMessages(['regex' => 'El RNC debe tener 9 u 11 dígitos.'])
                            ->minLength(9)
                            ->maxLength(11)
                            ->helperText('Opcional. 9 dígitos para RNC, 11 para Cédula.'),

                        TextInput::make('telefono')
                            ->label('Teléfono')
                            ->tel()
                            ->regex('/^[\d\s\+\-\(\)]+$/')
                            ->validationMessages(['regex' => 'Solo dígitos, espacios, +, - y paréntesis.'])
                            ->maxLength(20),

                        TextInput::make('whatsapp')
                            ->label('WhatsApp')
                            ->tel()
                            ->regex('/^[\d\s\+\-\(\)]+$/')
                            ->validationMessages(['regex' => 'Solo dígitos, espacios, +, - y paréntesis.'])
                            ->helperText('Sale en las facturas, tickets y demás documentos.')
                            ->maxLength(20),

                        TextInput::make('direccion')
                            ->label('Dirección')
                            ->maxLength(255)
                            ->columnSpanFull(),

                        TextInput::make('municipio')
                            ->label('Municipio')
                            ->helperText('La DGII lo pide en la factura electrónica impresa.')
                            ->maxLength(100),

                        TextInput::make('provincia')
                            ->label('Provincia')
                            ->maxLength(100),

                        TextInput::make('email')
                            ->label('Correo electrónico')
                            ->email()
                            ->maxLength(255),

                        FileUpload::make('logo')
                            ->label('Logo')
                            ->helperText('Sale en facturas y tickets. En la impresora térmica se imprime en blanco y negro: mejor uno sencillo, con fondo blanco o transparente.')
                            ->image()
                            ->disk('public')
                            ->directory('logos')
                            ->columnSpanFull(),
                    ]),

                    Tab::make('e-CF (PAC)')->icon('heroicon-o-document-check')
                        ->columnSpanFull()
                        ->columns(2)
                        ->components([
                            Text::make('Credenciales del proveedor autorizado de servicios (PAC) para emitir e-CF ante la DGII.')->color('gray')->columnSpanFull(),
                            TextInput::make('dgii_api_key')
                                ->label('API Key del PAC')
                                ->password()
                                ->revealable()
                                // Credenciales del PAC: las dos o ninguna. No se exigen siempre porque una
                                // empresa debe poder guardar sus datos antes de contratar el PAC;
                                // EnvioEcfService bloquea el envío con un motivo claro si faltan.
                                ->requiredWith('dgii_base_url')
                                ->maxLength(255)
                                ->helperText('Se guarda cifrada; nunca se muestra en reportes ni registros del sistema.')
                                ->columnSpanFull(),

                            Select::make('dgii_ambiente')
                                ->label('Ambiente')
                                ->options(collect(AmbienteEcf::cases())->mapWithKeys(
                                    fn (AmbienteEcf $ambiente) => [$ambiente->value => $ambiente->etiqueta()]
                                ))
                                ->required(),

                            TextInput::make('dgii_base_url')
                                ->label('Base URL del PAC')
                                ->placeholder('https://ecf.imendozasoftware.com/api/v1')
                                ->helperText('La dirección de la API del proveedor, terminada en /api/v1.')
                                ->url()
                                ->requiredWith('dgii_api_key')
                                ->maxLength(255),
                        ]),

                    Tab::make('Correo')->icon('heroicon-o-envelope')
                        ->columnSpanFull()
                        ->columns(2)
                        ->components([
                            Text::make('Las órdenes de compra salen desde este correo y el proveedor te responde aquí. En Gmail: activa la verificación en dos pasos y crea una "contraseña de aplicación" (myaccount.google.com/apppasswords); pega esa clave de 16 letras, no tu contraseña normal.')->color('gray')->columnSpanFull(),
                            TextInput::make('correo_usuario')
                                ->label('Correo Gmail')
                                ->email()
                                ->placeholder('tunegocio@gmail.com')
                                ->requiredWith('correo_clave')
                                ->maxLength(190),
                            TextInput::make('correo_clave')
                                ->label('Contraseña de aplicación')
                                ->password()
                                ->revealable()
                                ->helperText('Se guarda cifrada. Déjala vacía para no cambiarla.')
                                ->maxLength(100),
                            TextInput::make('correo_host')
                                ->label('Servidor SMTP (avanzado)')
                                ->placeholder('smtp.gmail.com')
                                ->maxLength(190),
                            TextInput::make('correo_puerto')
                                ->label('Puerto (avanzado)')
                                ->numeric()
                                ->placeholder('587'),
                        ]),

                    Tab::make('Certificado')->icon('heroicon-o-key')
                        ->columnSpanFull()
                        ->columns(2)
                        ->components([
                            Text::make('Firma las solicitudes ante el PAC. Se guarda en almacenamiento privado y no puede descargarse ni previsualizarse desde aquí; solo puede reemplazarse.')->color('gray')->columnSpanFull(),
                            TextEntry::make('certificado_estado')
                                ->label('Estado actual')
                                ->state(fn () => $this->estadoCertificado())
                                ->columnSpanFull(),

                            FileUpload::make('certificado_upload')
                                ->label('Reemplazar certificado')
                                ->disk('local')
                                ->directory('certificados/'.$this->empresa()->id)
                                ->visibility('private')
                                // El MIME real de un .p12 varía mucho entre sistemas (a menudo llega
                                // como application/octet-stream): filtrar por extensión aquí es solo
                                // una ayuda visual del selector de archivos, no la validación real,
                                // que ocurre en save() abriendo el archivo con openssl_pkcs12_read().
                                ->extraInputAttributes(['accept' => '.p12,.pfx'])
                                ->maxSize(5120)
                                ->downloadable(false)
                                ->openable(false)
                                ->previewable(false)
                                ->helperText('Se valida junto con la contraseña antes de guardarse; si no coincide, se rechaza el archivo.'),

                            TextInput::make('certificado_password')
                                ->label('Contraseña del certificado')
                                ->password()
                                ->revealable()
                                ->maxLength(255)
                                ->requiredWith('certificado_upload')
                                ->helperText('Requerida para validar el archivo subido. Se guarda cifrada.'),
                        ]),

                    Tab::make('Licencia')->icon('heroicon-o-shield-check')
                        ->columnSpanFull()
                        ->visible(fn () => app(LicenseService::class)->isEnabled())
                        ->components([
                            Text::make('Clave de licencia asignada a esta empresa. Cuando la validación de licencias está activada (LICENSE_ENABLED=true), el sistema verifica periódicamente que la licencia sea válida.')->color('gray')->columnSpanFull(),
                            TextEntry::make('license_estado')
                                ->label('Estado de la licencia')
                                ->state(fn () => $this->estadoLicencia())
                                ->columnSpanFull(),

                            TextInput::make('license_key')
                                ->label('Clave de licencia')
                                ->maxLength(255)
                                ->helperText('La clave proporcionada por el proveedor para esta empresa.'),
                        ]),
                ]),
            ]);
    }

    public function save(): void
    {
        $data = $this->form->getState();

        $certificado = null;

        if (filled($data['certificado_upload'] ?? null)) {
            $certificado = $this->validarCertificado($data['certificado_upload'], $data['certificado_password'] ?? '');

            if ($certificado === null) {
                return;
            }
        }

        $empresa = $this->empresa();

        try {
            $empresa->update([
                'razon_social' => $data['razon_social'],
                'nombre_comercial' => $data['nombre_comercial'],
                'rnc' => $data['rnc'],
                'telefono' => $data['telefono'],
                'whatsapp' => $data['whatsapp'] ?? null,
                'direccion' => $data['direccion'],
                'municipio' => $data['municipio'] ?? null,
                'provincia' => $data['provincia'] ?? null,
                'email' => $data['email'],
                'logo' => $data['logo'],
            ]);
        } catch (QueryException $e) {
            $sqlState = $e->errorInfo[0] ?? '';

            if ($sqlState === '23505' && str_contains($e->errorInfo[2] ?? '', 'rnc')) {
                Notification::make()->title('Ya existe otra empresa con ese RNC.')->danger()->send();
            } else {
                report($e);
                Notification::make()->title('Error al guardar los datos de la empresa.')->body($this->mensajeAmigable($e))->danger()->send();
            }

            return;
        }

        try {
            $config = $empresa->config();

            $configData = [
                'dgii_api_key' => $data['dgii_api_key'],
                'dgii_ambiente' => $data['dgii_ambiente'],
                'dgii_base_url' => $data['dgii_base_url'],
                'correo_usuario' => $data['correo_usuario'] ?? null,
                'correo_host' => $data['correo_host'] ?? null,
                'correo_puerto' => filled($data['correo_puerto'] ?? null) ? (int) $data['correo_puerto'] : null,
            ];
            // La clave solo se cambia si escribieron una nueva (los espacios de Google se quitan).
            if (filled($data['correo_clave'] ?? null)) {
                $configData['correo_clave'] = str_replace(' ', '', (string) $data['correo_clave']);
            }
            if (blank($data['correo_usuario'] ?? null)) {
                $configData['correo_clave'] = null;
            }

            if ($certificado !== null) {
                $anterior = $config->certificado_path;

                $configData['certificado_path'] = $certificado['path'];
                $configData['certificado_password'] = $data['certificado_password'];
                $configData['certificado_vence'] = $certificado['vence'];

                if (filled($anterior) && $anterior !== $certificado['path']) {
                    Storage::disk('local')->delete($anterior);
                }
            }

            $config->update($configData);
        } catch (\Throwable $e) {
            report($e);
            Notification::make()
                ->title('Los datos básicos se guardaron, pero falló la configuración avanzada')
                ->body($this->mensajeAmigable($e))
                ->warning()
                ->persistent()
                ->send();

            return;
        }

        // Guardar license_key si la validación de licencias está activada.
        if (app(LicenseService::class)->isEnabled()) {
            $licenseKey = $data['license_key'] ?? null;

            $claveAnterior = EmpresaLicenseState::where('empresa_id', $empresa->id)->value('license_key');

            EmpresaLicenseState::updateOrCreate(
                ['empresa_id' => $empresa->id],
                ['license_key' => $licenseKey]
            );

            // Clave nueva o cambiada: validarla ya, sin esperar al `license:refresh` programado.
            if (filled($licenseKey) && $licenseKey !== $claveAnterior) {
                $resultado = app(LicenseService::class)->refreshForEmpresa($empresa);

                if (! $resultado['valid']) {
                    Notification::make()
                        ->title('La licencia no se pudo validar')
                        ->body('Verifique la clave y la conexión a internet. El sistema seguirá en modo solo lectura hasta validarla.')
                        ->warning()
                        ->send();
                }
            }
        }

        Notification::make()->title('Datos guardados')->success()->send();

        $this->form->fill([...$data, 'certificado_upload' => null, 'certificado_password' => null]);
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([
            Form::make([EmbeddedSchema::make('form')])
                ->id('form')
                ->livewireSubmitHandler('save')
                ->footer([
                    Actions::make([
                        Action::make('save')
                            ->label('Guardar')
                            ->submit('save')
                            ->keyBindings(['mod+s']),
                    ]),
                ]),
        ]);
    }

    private function empresa(): Empresa
    {
        /** @var Empresa */
        return Filament::getTenant();
    }

    private function estadoCertificado(): string
    {
        $config = $this->empresa()->config();

        if (! $config->tieneCertificado()) {
            return 'Sin certificado cargado.';
        }

        $vence = $config->certificado_vence?->format('d/m/Y') ?? 'fecha no disponible';

        return $config->certificadoPorVencer()
            ? "Certificado cargado. Vence el {$vence} (vence pronto o ya venció)."
            : "Certificado cargado. Vence el {$vence}.";
    }

    private function estadoLicencia(): string
    {
        $state = EmpresaLicenseState::where('empresa_id', $this->empresa()->id)->first();

        if ($state === null || blank($state->license_key)) {
            return 'Sin clave de licencia configurada.';
        }

        $statusLabels = [
            'valid' => 'Válida',
            'expired' => 'Vencida',
            'invalid' => 'No válida',
            'unknown' => 'Sin verificar',
        ];

        $label = $statusLabels[$state->status] ?? $state->status;

        if ($state->isValid()) {
            $days = $state->daysLeft();
            $vence = $state->license_expires_at->format('d/m/Y');

            return "Licencia {$label}. Vence el {$vence} ({$days} día(s) restantes).";
        }

        if ($state->license_expires_at !== null) {
            $vence = $state->license_expires_at->format('d/m/Y');

            return "Licencia {$label}. Venció el {$vence}.";
        }

        $reason = $state->last_reason ? " Motivo: {$state->last_reason}." : '';

        return "Licencia {$label}.{$reason}";
    }

    /**
     * Convierte excepciones técnicas en mensajes legibles para el usuario.
     */
    private function mensajeAmigable(\Throwable $e): string
    {
        $mensaje = $e->getMessage();

        // Error de cifrado (APP_KEY inválida o ausente)
        if (str_contains($mensaje, 'decrypt') || str_contains($mensaje, 'cipher') || str_contains($mensaje, 'MAC')) {
            return 'Error de cifrado. Verifica que APP_KEY esté configurada correctamente en el archivo .env.';
        }

        // Error de tabla no encontrada (migraciones pendientes)
        if ($e instanceof QueryException) {
            $sqlState = $e->errorInfo[0] ?? '';

            if ($sqlState === '42P01') {
                return 'La tabla no existe. Ejecuta las migraciones pendientes: php artisan migrate.';
            }

            if ($sqlState === '42703') {
                return 'Columna no encontrada. Ejecuta las migraciones pendientes: php artisan migrate.';
            }
        }

        // Mensaje genérico (no exponer SQL crudo)
        return 'Contacta al administrador del sistema. Código: '.class_basename($e);
    }

    /**
     * Valida de verdad el .p12 recién subido contra la contraseña dada (no basta con la
     * extensión del archivo): si no abre, se rechaza y se borra el archivo huérfano del disco.
     * De paso extrae la fecha de vencimiento del certificado desde el propio X.509.
     *
     * @return array{path: string, vence: ?string}|null null si es inválido (ya se notificó).
     */
    private function validarCertificado(string $path, string $password): ?array
    {
        // El estado de un FileUpload es client-controllable (Livewire): antes de confiar en la
        // ruta hay que confirmar que cae dentro del directorio propio de ESTA empresa, o un
        // usuario de otra empresa podría apuntar al certificado ya subido por un tercero. Nunca
        // se borra aquí: el archivo no es nuestro (sea de otra empresa o basura), así que no es
        // seguro asumir que "limpiarlo" es correcto.
        if (! str_starts_with($path, "certificados/{$this->empresa()->id}/")) {
            Notification::make()->title('Ruta de certificado inválida.')->danger()->send();

            return null;
        }

        $contenido = Storage::disk('local')->get($path);

        if ($contenido === null || ! openssl_pkcs12_read($contenido, $certificados, $password)) {
            Storage::disk('local')->delete($path);

            Notification::make()
                ->title('El certificado .p12 no es válido o la contraseña no coincide.')
                ->danger()
                ->send();

            return null;
        }

        $info = openssl_x509_parse($certificados['cert']);
        $vence = isset($info['validTo_time_t'])
            ? Carbon::createFromTimestamp($info['validTo_time_t'], config('app.timezone'))->toDateString()
            : null;

        return ['path' => $path, 'vence' => $vence];
    }
}
