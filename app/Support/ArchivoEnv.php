<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/** Lee y cambia valores del .env sin tocar lo demás. */
final class ArchivoEnv
{
    /** @param array<string, string> $valores */
    public static function escribir(string $ruta, array $valores): void
    {
        $texto = @file_get_contents($ruta);

        if ($texto === false || ! is_writable($ruta)) {
            throw new RuntimeException("No se puede escribir en {$ruta}.");
        }

        foreach ($valores as $nombre => $valor) {
            if (preg_match('/["\\\\$\r\n]/', $valor) === 1) {
                throw new RuntimeException("El valor de {$nombre} tiene un carácter que no se puede guardar.");
            }

            $linea = $nombre.'="'.$valor.'"';
            $patron = '/^'.preg_quote($nombre, '/').'=.*$/m';
            $texto = preg_match($patron, $texto) === 1
                ? (string) preg_replace_callback($patron, fn () => $linea, $texto)
                : rtrim($texto, "\n")."\n".$linea."\n";
        }

        if (file_put_contents($ruta, $texto, LOCK_EX) !== strlen($texto)) {
            throw new RuntimeException("No se pudo guardar {$ruta} completo.");
        }
    }

    public static function leer(string $texto, string $nombre): ?string
    {
        return preg_match('/^'.preg_quote($nombre, '/').'=(.*)$/m', $texto, $m) === 1 ? (trim($m[1], " \"'\r") ?: null) : null;
    }
}
