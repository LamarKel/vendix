<?php

declare(strict_types=1);

namespace App\Filament\Resources;

use App\Filament\Resources\RoleResource\Pages;
use App\Models\Role;
use App\Support\Permisos;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\Rules\Unique;
use Spatie\Permission\PermissionRegistrar;

class RoleResource extends Resource
{
    protected static ?string $model = Role::class;

    // Los roles ahora son por empresa (spatie/laravel-permission con 'teams' => true, ver
    // App\Models\Role): cada empresa tiene los suyos, así que sí se scopean por tenant como
    // cualquier otro dato de negocio.
    protected static string|\BackedEnum|null $navigationIcon = Heroicon::OutlinedShieldCheck;

    protected static ?string $navigationLabel = 'Roles';

    protected static ?string $modelLabel = 'Rol';

    protected static ?string $pluralModelLabel = 'Roles';

    protected static bool $hasTitleCaseModelLabel = false;

    protected static ?string $slug = 'roles';

    protected static string|\UnitEnum|null $navigationGroup = 'Configuración';

    protected static ?int $navigationSort = 2;

    /**
     * Nombre del rol que ningún usuario puede dejar sin el permiso 'roles.gestionar' ni
     * eliminar: es la única garantía de que siempre quede alguien con acceso a esta pantalla.
     */
    public const ROL_PROTEGIDO = 'Administrador';

    public const PERMISO_GESTIONAR_ROLES = 'roles.gestionar';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')
                ->label('Nombre del rol')
                ->required()
                ->unique(
                    ignoreRecord: true,
                    // El nombre es único POR EMPRESA (el índice real es [empresa_id, name,
                    // guard_name]), no global: sin esto, dos empresas no podrían tener cada una
                    // su propio "Vendedor".
                    modifyRuleUsing: fn (Unique $rule) => $rule->where('empresa_id', Filament::getTenant()?->id),
                )
                ->maxLength(255),

            // No usar disableOptionWhen() aquí: en Filament v4, getInValidationRuleValues()
            // devuelve solo getEnabledOptions(), así que un valor deshabilitado pero presente en
            // el estado del checkbox dispara "seleccionado no es válido". La protección de que
            // Administrador conserve roles.gestionar ya vive en EditRole::mutateFormDataBeforeSave.
            ...collect(Permisos::catalogo())
                ->map(fn (array $permisos, string $modulo) => Section::make($modulo)
                    ->collapsible()
                    ->collapsed()
                    ->schema([
                        CheckboxList::make("permisos.{$modulo}")
                            ->hiddenLabel()
                            ->options($permisos)
                            ->bulkToggleable()
                            ->columns(2),
                    ]))
                ->values()
                ->all(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->label('Rol')
                    ->searchable()
                    ->sortable(),

                TextColumn::make('permissions_count')
                    ->label('Permisos')
                    ->counts('permissions'),

                TextColumn::make('users_count')
                    ->label('Usuarios')
                    ->counts('users'),
            ])
            ->recordActions([
                EditAction::make(),

                Action::make('eliminar')
                    ->label('Eliminar')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (Role $record) => static::eliminarConProtecciones($record)),
            ])
            ->defaultSort('name');
    }

    /**
     * Protecciones antes de borrar (además del gate roles.gestionar en RolePolicy): el rol
     * Administrador nunca se borra —se quedaría el sistema sin nadie con acceso total—, y un
     * rol con usuarios asignados tampoco —se quedarían sin rol de un momento a otro—.
     */
    protected static function eliminarConProtecciones(Role $record): void
    {
        if ($record->name === self::ROL_PROTEGIDO) {
            Notification::make()
                ->title('El rol "'.self::ROL_PROTEGIDO.'" no se puede eliminar.')
                ->danger()
                ->send();

            return;
        }

        $cantidadUsuarios = $record->users()->count();

        if ($cantidadUsuarios > 0) {
            Notification::make()
                ->title('Este rol tiene usuarios asignados y no se puede eliminar')
                ->body("Reasigna a los {$cantidadUsuarios} usuario(s) a otro rol antes de eliminarlo.")
                ->danger()
                ->send();

            return;
        }

        $record->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Notification::make()->title('Rol eliminado')->success()->send();
    }

    /**
     * Aplana la matriz "permisos.{módulo}" del formulario (agrupada por sección) a la lista
     * plana de nombres de permiso que espera Role::syncPermissions().
     *
     * @param  array<string, array<int, string>>  $permisosPorModulo
     * @return array<int, string>
     */
    public static function aplanarPermisos(array $permisosPorModulo): array
    {
        return collect($permisosPorModulo)->flatten()->unique()->values()->all();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRoles::route('/'),
            'create' => Pages\CreateRole::route('/create'),
            'edit' => Pages\EditRole::route('/{record}/edit'),
        ];
    }
}
