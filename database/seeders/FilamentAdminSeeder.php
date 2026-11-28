<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * Super-admins del sistema: sin empresa propia, ven y administran todas las empresas (tenants).
 * Salen del .env: SUPER_ADMIN_EMAIL (obligatorio en producción) y, opcional, SUPER_ADMIN_EMAIL_2
 * como respaldo por si el primero pierde acceso. Fuera de producción, sin correo se usa
 * admin@vendix.test.
 *
 * La contraseña inicial sale de SUPER_ADMIN_PASSWORD (config/instalacion.php). En producción es
 * obligatoria: sin ella el seeder aborta antes de crear nada. La contraseña demo solo existe
 * para desarrollo y tests.
 */
class FilamentAdminSeeder extends Seeder
{
    /** Contraseña de desarrollo/tests. Nunca se usa en producción. */
    public const PASSWORD_DEMO = 'password123';

    public const LONGITUD_MINIMA_PRODUCCION = 12;

    /** Correo del super-admin de desarrollo/tests (sin SUPER_ADMIN_EMAIL). */
    public const EMAIL_DEMO = 'admin@vendix.test';

    public function run(): void
    {
        $admins = $this->admins();
        $password = $this->passwordInicial();

        foreach ($admins as $datos) {
            $user = User::firstOrCreate(
                ['email' => $datos['email']],
                [
                    'name' => $datos['name'],
                    'password' => Hash::make($password),
                    'email_verified_at' => now(),
                    'es_super_admin' => true,
                ]
            );

            $this->command?->info(
                ($user->wasRecentlyCreated ? 'Creado' : 'Ya existía').": {$datos['email']}"
            );

            // Instalaciones sembradas antes de este cambio: el usuario ya existe y firstOrCreate
            // no le toca la contraseña, así que hay que avisar para que la cambien a mano.
            if (app()->isProduction() && Hash::check(self::PASSWORD_DEMO, $user->password)) {
                $this->command?->error(
                    "ATENCIÓN: {$datos['email']} sigue con la contraseña por defecto. Cámbiela ahora desde el panel."
                );
            }
        }
    }

    /** @return array<int, array{email: string, name: string}> */
    private function admins(): array
    {
        $email = trim((string) config('instalacion.super_admin_email'));

        if ($email === '') {
            if (app()->isProduction()) {
                throw new RuntimeException('Defina SUPER_ADMIN_EMAIL en el .env antes de sembrar el super-admin en producción.');
            }

            $email = self::EMAIL_DEMO;
        }

        $admins = [['email' => mb_strtolower($email), 'name' => (string) (config('instalacion.super_admin_name') ?: 'Administrador Vendix')]];

        $segundo = trim((string) config('instalacion.super_admin_email_2'));
        if ($segundo !== '' && mb_strtolower($segundo) !== $admins[0]['email']) {
            $admins[] = ['email' => mb_strtolower($segundo), 'name' => 'Administrador Vendix 2'];
        }

        foreach ($admins as $a) {
            if (! filter_var($a['email'], FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException("SUPER_ADMIN_EMAIL no es un correo válido: {$a['email']}");
            }
        }

        return $admins;
    }

    private function passwordInicial(): string
    {
        $configurada = (string) config('instalacion.super_admin_password');

        if (! app()->isProduction()) {
            return $configurada !== '' ? $configurada : self::PASSWORD_DEMO;
        }

        if (mb_strlen($configurada) < self::LONGITUD_MINIMA_PRODUCCION || $configurada === self::PASSWORD_DEMO) {
            throw new RuntimeException(
                'Defina SUPER_ADMIN_PASSWORD en el .env (mínimo '.self::LONGITUD_MINIMA_PRODUCCION
                .' caracteres) antes de sembrar los super-admins en producción.'
            );
        }

        return $configurada;
    }
}
