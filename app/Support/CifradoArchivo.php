<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Cifra archivos grandes por pedazos con libsodium (XChaCha20-Poly1305, secretstream): si alguien cambia,
 * corta o desordena un byte, no se abre. Formato: MARCA + cabecera + pedazos; el último va marcado como final.
 */
final class CifradoArchivo
{
    private const MARCA = "VENDIX-R1\n";

    private const PEDAZO = 1048576;

    private const EXTRA = SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_ABYTES;

    public static function claveNueva(): string
    {
        return base64_encode(sodium_crypto_secretstream_xchacha20poly1305_keygen());
    }

    public static function claveValida(#[\SensitiveParameter] ?string $clave): bool
    {
        $binaria = base64_decode(trim((string) $clave), true);

        return $binaria !== false && strlen($binaria) === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES;
    }

    public static function cifrar(string $origen, string $destino, #[\SensitiveParameter] string $clave): void
    {
        self::procesar($origen, $destino, function ($entra, $sale) use ($clave): void {
            [$estado, $cabecera] = sodium_crypto_secretstream_xchacha20poly1305_init_push(self::binaria($clave));
            self::escribir($sale, self::MARCA.$cabecera);

            $pedazo = (string) stream_get_contents($entra, self::PEDAZO);
            do {
                $proximo = (string) stream_get_contents($entra, self::PEDAZO);
                $etiqueta = $proximo === '' ? SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL : SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_MESSAGE;
                self::escribir($sale, sodium_crypto_secretstream_xchacha20poly1305_push($estado, $pedazo, '', $etiqueta));
                $pedazo = $proximo;
            } while ($pedazo !== '');
        });
    }

    public static function descifrar(string $origen, string $destino, #[\SensitiveParameter] string $clave): void
    {
        self::procesar($origen, $destino, function ($entra, $sale) use ($clave): void {
            if (stream_get_contents($entra, strlen(self::MARCA)) !== self::MARCA) {
                throw new RuntimeException('Ese archivo no es un respaldo de Vendix.');
            }

            $cabecera = (string) stream_get_contents($entra, SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES);
            if (strlen($cabecera) !== SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_HEADERBYTES) {
                throw new RuntimeException('El respaldo está incompleto.');
            }

            $estado = sodium_crypto_secretstream_xchacha20poly1305_init_pull($cabecera, self::binaria($clave));
            $primero = true;
            $final = false;

            while (! $final) {
                $pedazo = (string) stream_get_contents($entra, self::PEDAZO + self::EXTRA);
                $abierto = strlen($pedazo) < self::EXTRA ? false : sodium_crypto_secretstream_xchacha20poly1305_pull($estado, $pedazo);

                if ($abierto === false) {
                    throw new RuntimeException($primero ? 'La clave del respaldo no es la correcta, o el archivo está dañado.' : 'El respaldo está dañado o incompleto.');
                }

                self::escribir($sale, $abierto[0]);
                $final = $abierto[1] === SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_TAG_FINAL;
                $primero = false;
            }

            if (stream_get_contents($entra, 1) !== '') {
                throw new RuntimeException('El respaldo está dañado: le sobran datos.');
            }
        });
    }

    private static function procesar(string $origen, string $destino, callable $trabajo): void
    {
        $entra = @fopen($origen, 'rb') ?: throw new RuntimeException('No se pudo leer '.basename($origen).'.');
        $sale = @fopen($destino, 'wb') ?: throw new RuntimeException('No se pudo escribir '.basename($destino).'.');
        @chmod($destino, 0600);

        try {
            $trabajo($entra, $sale);
        } catch (\Throwable $e) {
            @unlink($destino);

            throw $e;
        } finally {
            fclose($entra);
            fclose($sale);
        }
    }

    /** @param resource $sale */
    private static function escribir($sale, string $datos): void
    {
        // Disco lleno: fwrite escribe menos y no avisa.
        if (fwrite($sale, $datos) !== strlen($datos)) {
            throw new RuntimeException('No se pudo escribir el archivo completo. ¿Disco lleno?');
        }
    }

    private static function binaria(#[\SensitiveParameter] string $clave): string
    {
        return self::claveValida($clave) ? (string) base64_decode(trim($clave), true)
            : throw new RuntimeException('La clave del respaldo no tiene el formato correcto (44 caracteres, termina en «=»).');
    }
}
