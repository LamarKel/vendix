<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * Unidades de los ingredientes. El inventario va en la unidad del ingrediente (productos.unidad_base)
 * y la receta puede pedir otra de la misma familia: la carne se compra por libra y el plato lleva 6 oz.
 */
enum UnidadIngrediente: string
{
    case UNIDAD = 'unidad';
    case LIBRA = 'libra';
    case KILOGRAMO = 'kilogramo';
    case ONZA = 'onza';
    case GRAMO = 'gramo';
    case GALON = 'galon';
    case LITRO = 'litro';
    case ONZA_LIQUIDA = 'onza_liquida';
    case MILILITRO = 'mililitro';

    public function etiqueta(): string
    {
        return match ($this) {
            self::UNIDAD => 'Unidad',
            self::LIBRA => 'Libra',
            self::KILOGRAMO => 'Kilogramo',
            self::ONZA => 'Onza',
            self::GRAMO => 'Gramo',
            self::GALON => 'Galón',
            self::LITRO => 'Litro',
            self::ONZA_LIQUIDA => 'Onza líquida',
            self::MILILITRO => 'Mililitro',
        };
    }

    public function corta(): string
    {
        return match ($this) {
            self::UNIDAD => 'und.',
            self::LIBRA => 'lb',
            self::KILOGRAMO => 'kg',
            self::ONZA => 'oz',
            self::GRAMO => 'g',
            self::GALON => 'gal',
            self::LITRO => 'L',
            self::ONZA_LIQUIDA => 'oz líq.',
            self::MILILITRO => 'ml',
        };
    }

    private function familia(): string
    {
        return match ($this) {
            self::UNIDAD => 'unidad',
            self::LIBRA, self::KILOGRAMO, self::ONZA, self::GRAMO => 'peso',
            self::GALON, self::LITRO, self::ONZA_LIQUIDA, self::MILILITRO => 'volumen',
        };
    }

    /** Cuántos gramos (peso) o mililitros (volumen) tiene. */
    private function base(): string
    {
        return match ($this) {
            self::UNIDAD, self::GRAMO, self::MILILITRO => '1',
            self::LIBRA => '453.59237',
            self::KILOGRAMO, self::LITRO => '1000',
            self::ONZA => '28.349523125',
            self::GALON => '3785.411784',
            self::ONZA_LIQUIDA => '29.5735295625',
        };
    }

    public function convertible(self $otra): bool
    {
        return $this->familia() === $otra->familia();
    }

    /** Pasa $cantidad de esta unidad a $destino, con 6 decimales. */
    public function convertir(string $cantidad, self $destino): string
    {
        if (! $this->convertible($destino)) {
            throw new \InvalidArgumentException("No se puede pasar de {$this->etiqueta()} a {$destino->etiqueta()}.");
        }

        return bcadd(bcdiv(bcmul($cantidad, $this->base(), 14), $destino->base(), 10), '0.0000005', 6);
    }

    /** Unidades en que se lleva el inventario de un ingrediente. @return array<string, string> */
    public static function deInventario(): array
    {
        return self::opciones([self::UNIDAD, self::LIBRA, self::KILOGRAMO, self::GALON, self::LITRO]);
    }

    /** Unidades en que se puede pedir en una receta un producto llevado en $unidadBase. @return array<string, string> */
    public static function deReceta(?string $unidadBase): array
    {
        $base = self::tryFrom((string) $unidadBase) ?? self::UNIDAD;

        return self::opciones(array_filter(self::cases(), fn (self $u) => $u->convertible($base)));
    }

    /** La más cómoda para escribir una receta: onzas para lo que se pesa, onzas líquidas para líquidos. */
    public static function sugerida(?string $unidadBase): string
    {
        return match ((self::tryFrom((string) $unidadBase) ?? self::UNIDAD)->familia()) {
            'peso' => self::ONZA->value,
            'volumen' => self::ONZA_LIQUIDA->value,
            default => self::UNIDAD->value,
        };
    }

    /** @param array<int, self> $unidades @return array<string, string> */
    private static function opciones(array $unidades): array
    {
        return collect($unidades)->mapWithKeys(fn (self $u) => [$u->value => $u->etiqueta()])->all();
    }
}
