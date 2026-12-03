<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\Empresa;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use RuntimeException;

/**
 * Manda correos EN NOMBRE DE LA EMPRESA con su propia cuenta (Gmail con contraseña de
 * aplicación, u otro SMTP), configurada en Datos de la empresa → Correo. Así el proveedor ve
 * el Gmail del negocio y le responde a él. Sin cuenta propia, se usa el correo del servidor
 * (MAIL_*) con "responder a" el correo de la empresa; si tampoco hay, se avisa.
 */
final class CorreoEmpresa
{
    public static function configurado(Empresa $empresa): bool
    {
        $c = $empresa->config();

        return filled($c->correo_usuario) && filled($c->correo_clave);
    }

    /** @param  list<string>  $para  @param  list<string>  $copia */
    public static function enviar(Empresa $empresa, Mailable $correo, array $para, array $copia = []): void
    {
        $para = array_values(array_filter(array_map('trim', $para)));
        if ($para === []) {
            throw new RuntimeException('Falta el correo del destinatario.');
        }

        $nombre = $empresa->nombre_comercial ?: $empresa->razon_social;
        $c = $empresa->config();

        if (self::configurado($empresa)) {
            $mailer = Mail::build([
                'transport' => 'smtp',
                'host' => $c->correo_host ?: 'smtp.gmail.com',
                'port' => (int) ($c->correo_puerto ?: 587),
                'encryption' => (int) ($c->correo_puerto ?: 587) === 465 ? 'ssl' : 'tls',
                'username' => $c->correo_usuario,
                'password' => $c->correo_clave,
                'timeout' => 20,
            ]);
            $correo->from($c->correo_usuario, $nombre);
        } else {
            if (in_array(config('mail.default'), ['log', 'array'], true) && ! app()->runningUnitTests()) {
                throw new RuntimeException('Configura el correo de la empresa (Gmail) en Configuración → Datos de la empresa → Correo para poder enviar.');
            }
            $mailer = Mail::mailer();
            if (filled($empresa->email)) {
                $correo->replyTo($empresa->email, $nombre);
            }
        }

        try {
            $envio = $mailer->to($para);
            if ($copia !== []) {
                $envio->cc(array_values(array_filter(array_map('trim', $copia))));
            }
            $envio->send($correo);
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $e) {
            report($e);
            throw new RuntimeException(str_contains(strtolower($e->getMessage()), 'auth')
                ? 'Gmail rechazó el usuario o la contraseña de aplicación. Revísalos en Datos de la empresa → Correo.'
                : 'No se pudo enviar el correo (sin conexión o servidor de correo no disponible). Intenta de nuevo.');
        }
    }
}
