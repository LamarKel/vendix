<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\PerfilEmpresa;
use App\Enums\TasaItbis;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Models\Categoria;
use App\Models\Empresa;
use App\Models\Producto;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\CSV\Reader as LectorCsv;
use OpenSpout\Reader\XLSX\Reader as LectorXlsx;
use OpenSpout\Writer\XLSX\Writer as EscritorXlsx;
use RuntimeException;

/**
 * Importa productos desde Excel (.xlsx) o CSV con la plantilla de Vendix.
 *
 * - Se busca cada fila por CÓDIGO dentro de la empresa: si existe se actualiza, si no se crea.
 * - Todo o nada: primero se valida el archivo completo; si alguna fila tiene error no se importa
 *   ninguna y se devuelve la lista de errores con su número de fila para corregirlos en el Excel.
 * - La existencia solo se usa al CREAR (existencia inicial, que el ProductoObserver lleva a la
 *   Tienda de la sucursal principal). A un producto que ya existe no se le toca: eso se corrige
 *   con un conteo físico, que deja rastro.
 * - Las categorías que no existan se crean.
 */
class ImportarProductosService
{
    public const MAX_FILAS = 5000;

    /** Columnas de la plantilla, en orden. Las marcadas * son obligatorias. */
    public const COLUMNAS = [
        'codigo' => 'Código *',
        'nombre' => 'Nombre *',
        'precio' => 'Precio *',
        'costo' => 'Costo',
        'itbis' => 'ITBIS (18, 16, 0 o E)',
        'categoria' => 'Categoría',
        'codigo_barra' => 'Código de barras',
        'tipo' => 'Tipo (producto o servicio)',
        'por_peso' => 'Se vende por peso (si/no)',
        'unidad_peso' => 'Unidad de peso (libra o kilogramo)',
        'existencia' => 'Existencia inicial',
        'stock_minimo' => 'Stock mínimo',
        'descripcion' => 'Descripción',
        'controla_stock' => 'Controla inventario (si/no)',
    ];

    /**
     * @return array{creados: int, actualizados: int, errores: array<int, string>}
     */
    public function importar(string $ruta, Empresa $empresa): array
    {
        $filas = $this->leer($ruta);

        if ($filas === []) {
            throw new RuntimeException('El archivo no tiene productos debajo de los encabezados.');
        }

        if (count($filas) > self::MAX_FILAS) {
            throw new RuntimeException('Máximo '.number_format(self::MAX_FILAS).' productos por archivo; divídalo en varios.');
        }

        [$datos, $errores] = $this->validar($filas, $empresa);

        if ($errores !== []) {
            return ['creados' => 0, 'actualizados' => 0, 'errores' => $errores];
        }

        $creados = 0;
        $actualizados = 0;

        DB::transaction(function () use ($datos, $empresa, &$creados, &$actualizados) {
            $categorias = [];

            foreach ($datos as $fila) {
                $categoriaId = null;
                if ($fila['categoria'] !== null) {
                    $clave = mb_strtolower($fila['categoria']);
                    $categoriaId = $categorias[$clave] ??= Categoria::firstOrCreate(
                        ['empresa_id' => $empresa->id, 'nombre' => $fila['categoria']],
                        ['activo' => true],
                    )->id;
                }

                $valores = array_filter([
                    'nombre' => $fila['nombre'],
                    'precio' => $fila['precio'],
                    'costo' => $fila['costo'],
                    'tasa_itbis' => $fila['itbis'],
                    'categoria_id' => $categoriaId,
                    'codigo_barra' => $fila['codigo_barra'],
                    'tipo' => $fila['tipo'],
                    'tipo_venta' => $fila['tipo_venta'],
                    'unidad_base' => $fila['unidad_base'],
                    'precio_por_peso' => $fila['tipo_venta'] === TipoVenta::PESADO ? $fila['precio'] : null,
                    'controla_stock' => $fila['controla_stock'],
                    'stock_minimo' => $fila['stock_minimo'],
                    'descripcion' => $fila['descripcion'],
                ], fn ($v) => $v !== null);

                // Mismo código sin importar mayúsculas: "cem-001" actualiza a "CEM-001".
                $producto = Producto::where('empresa_id', $empresa->id)
                    ->whereRaw('lower(codigo) = ?', [mb_strtolower($fila['codigo'])])
                    ->first();

                if ($producto !== null) {
                    $producto->update($valores);
                    $actualizados++;

                    continue;
                }

                // Sin decirlo, controla inventario; en un restaurante solo si trae existencia: un plato
                // con inventario en 0 no se deja pedir en Mesas.
                $controla = $fila['tipo'] !== TipoProducto::SERVICIO
                    && ($fila['controla_stock'] ?? ($empresa->perfil !== PerfilEmpresa::RESTAURANTE || $fila['existencia'] !== null));

                Producto::create($valores + [
                    'empresa_id' => $empresa->id,
                    'codigo' => $fila['codigo'],
                    'costo' => 0,
                    'tasa_itbis' => TasaItbis::DIECIOCHO,
                    'tipo' => TipoProducto::PRODUCTO,
                    'tipo_venta' => TipoVenta::CONTABLE,
                    'unidad_base' => 'unidad',
                    'controla_stock' => $controla,
                    'stock' => $controla ? ($fila['existencia'] ?? 0) : 0,
                    'stock_minimo' => 0,
                    'activo' => true,
                ]);
                $creados++;
            }
        });

        return ['creados' => $creados, 'actualizados' => $actualizados, 'errores' => []];
    }

    /** Escribe la plantilla con encabezados, dos filas de ejemplo y la devuelve como ruta temporal. */
    public function plantilla(): string
    {
        $ruta = tempnam(sys_get_temp_dir(), 'plantilla').'.xlsx';
        $escritor = new EscritorXlsx;
        $escritor->openToFile($ruta);
        $escritor->addRow(Row::fromValues(array_values(self::COLUMNAS)));
        $escritor->addRow(Row::fromValues(['CEM-001', 'Cemento gris 42.5 kg', 520, 430, '18', 'Construcción', '7460000000017', 'producto', 'no', '', 25, 5, '', 'si']));
        $escritor->addRow(Row::fromValues(['CLA-025', 'Clavo de 2½ pulgadas', 45, 30, '18', 'Ferretería', '', 'producto', 'si', 'libra', 80, 10, 'Se vende por libra', 'si']));
        $escritor->close();

        return $ruta;
    }

    /** @return array<int, array<string, string>> filas indexadas por número de fila del Excel */
    private function leer(string $ruta): array
    {
        $extension = strtolower(pathinfo($ruta, PATHINFO_EXTENSION));
        $lector = match ($extension) {
            'xlsx' => new LectorXlsx,
            'csv', 'txt' => new LectorCsv,
            default => throw new RuntimeException('Use un archivo Excel (.xlsx) o CSV.'),
        };

        $lector->open($ruta);
        $encabezados = null;
        $filas = [];

        try {
            foreach ($lector->getSheetIterator() as $hoja) {
                $numero = 0;
                foreach ($hoja->getRowIterator() as $fila) {
                    $numero++;
                    $valores = array_map(fn ($v) => $v instanceof \DateTimeInterface ? $v->format('Y-m-d') : trim((string) $v), $fila->toArray());

                    if ($encabezados === null) {
                        $encabezados = array_map(fn ($h) => $this->claveColumna($h), $valores);
                        if (! in_array('codigo', $encabezados, true) || ! in_array('nombre', $encabezados, true) || ! in_array('precio', $encabezados, true)) {
                            throw new RuntimeException('No se reconocen los encabezados. Descargue la plantilla y use sus columnas (Código, Nombre, Precio...).');
                        }

                        continue;
                    }

                    if (implode('', $valores) === '') {
                        continue;
                    }

                    $filas[$numero] = [];
                    foreach ($encabezados as $i => $clave) {
                        if ($clave !== null) {
                            $filas[$numero][$clave] = $valores[$i] ?? '';
                        }
                    }
                }
                break; // solo la primera hoja
            }
        } finally {
            $lector->close();
        }

        return $filas;
    }

    /** "Código *", "codigo", "CÓDIGO" → codigo. Columnas desconocidas se ignoran. */
    private function claveColumna(string $encabezado): ?string
    {
        $limpio = Str::of($encabezado)->ascii()->lower()->replaceMatches('/\(.*\)|\*/', '')->trim()->toString();

        foreach (self::COLUMNAS as $clave => $etiqueta) {
            $etiquetaLimpia = Str::of($etiqueta)->ascii()->lower()->replaceMatches('/\(.*\)|\*/', '')->trim()->toString();
            if ($limpio === $clave || $limpio === $etiquetaLimpia || str_replace(' ', '_', $limpio) === $clave) {
                return $clave;
            }
        }

        return null;
    }

    /** @return array{0: array<int, array<string, mixed>>, 1: array<int, string>} */
    private function validar(array $filas, Empresa $empresa): array
    {
        $datos = [];
        $errores = [];
        $codigosVistos = [];
        $barrasVistas = [];

        $barrasExistentes = Producto::where('empresa_id', $empresa->id)
            ->whereNotNull('codigo_barra')
            ->pluck('codigo', 'codigo_barra')
            ->all();

        foreach ($filas as $n => $f) {
            $err = [];
            $codigo = mb_substr($f['codigo'] ?? '', 0, 50);
            $nombre = $f['nombre'] ?? '';

            if ($codigo === '') {
                $err[] = 'falta el código';
            } elseif (isset($codigosVistos[mb_strtolower($codigo)])) {
                $err[] = "el código {$codigo} está repetido (fila {$codigosVistos[mb_strtolower($codigo)]})";
            } else {
                $codigosVistos[mb_strtolower($codigo)] = $n;
            }

            if ($nombre === '') {
                $err[] = 'falta el nombre';
            }

            $precio = $this->numero($f['precio'] ?? '');
            if ($precio === null || bccomp($precio, '0', 2) < 0) {
                $err[] = 'precio inválido';
            }

            $costo = ($f['costo'] ?? '') === '' ? null : $this->numero($f['costo']);
            if (($f['costo'] ?? '') !== '' && ($costo === null || bccomp($costo, '0', 2) < 0)) {
                $err[] = 'costo inválido';
            }

            $itbis = null;
            if (($f['itbis'] ?? '') !== '') {
                $valor = strtoupper(rtrim(rtrim(str_replace(['%', ' '], '', $f['itbis']), '0'), '.'));
                $itbis = match ($valor) {
                    '18', '0.18' => TasaItbis::DIECIOCHO,
                    '16', '0.16' => TasaItbis::DIECISEIS,
                    '', '0' => TasaItbis::CERO,
                    'E', 'EXENTO' => TasaItbis::EXENTO,
                    default => null,
                };
                if ($itbis === null) {
                    $err[] = 'ITBIS debe ser 18, 16, 0 o E';
                }
            }

            $tipo = match (mb_strtolower($f['tipo'] ?? '')) {
                '', 'producto' => ($f['tipo'] ?? '') === '' ? null : TipoProducto::PRODUCTO,
                'servicio' => TipoProducto::SERVICIO,
                default => false,
            };
            if ($tipo === false) {
                $err[] = 'tipo debe ser producto o servicio';
                $tipo = null;
            }

            $porPeso = $this->siNo($f['por_peso'] ?? '');
            if ($porPeso === false && ($f['por_peso'] ?? '') !== '' && ! in_array(mb_strtolower($f['por_peso']), ['no', 'n', '0', 'false'], true)) {
                $err[] = '"se vende por peso" debe ser si o no';
            }
            $controla = ($f['controla_stock'] ?? '') === '' ? null : $this->siNo($f['controla_stock']);
            if ($controla === false && ! in_array(mb_strtolower($f['controla_stock']), ['no', 'n', '0', 'false'], true)) {
                $err[] = '"controla inventario" debe ser si o no';
            }
            if ($controla === false && (float) ($f['existencia'] ?? 0) > 0) {
                $err[] = 'tiene existencia pero dice que no controla inventario';
            }
            $unidad = mb_strtolower($f['unidad_peso'] ?? '');
            $unidad = match ($unidad) {
                'lb', 'libra', 'libras' => 'libra', 'kg', 'kilo', 'kilogramo', 'kilogramos' => 'kilogramo', '' => null, default => false
            };
            if ($unidad === false) {
                $err[] = 'unidad de peso debe ser libra o kilogramo';
                $unidad = null;
            }

            $existencia = ($f['existencia'] ?? '') === '' ? null : $this->numero($f['existencia']);
            if (($f['existencia'] ?? '') !== '' && ($existencia === null || bccomp($existencia, '0', 3) < 0)) {
                $err[] = 'existencia inválida';
            }

            $minimo = ($f['stock_minimo'] ?? '') === '' ? null : $this->numero($f['stock_minimo']);
            if (($f['stock_minimo'] ?? '') !== '' && $minimo === null) {
                $err[] = 'stock mínimo inválido';
            }

            $barra = ($f['codigo_barra'] ?? '') === '' ? null : preg_replace('/\.0+$/', '', $f['codigo_barra']);
            if ($barra !== null) {
                if (isset($barrasVistas[$barra])) {
                    $err[] = "el código de barras {$barra} está repetido (fila {$barrasVistas[$barra]})";
                } elseif (isset($barrasExistentes[$barra]) && mb_strtolower($barrasExistentes[$barra]) !== mb_strtolower($codigo)) {
                    $err[] = "el código de barras {$barra} ya lo usa el producto {$barrasExistentes[$barra]}";
                }
                $barrasVistas[$barra] = $n;
            }

            if ($err !== []) {
                $errores[$n] = "Fila {$n}: ".implode('; ', $err).'.';

                continue;
            }

            $datos[$n] = [
                'codigo' => $codigo,
                'nombre' => mb_substr($nombre, 0, 255),
                'precio' => $precio,
                'costo' => $costo,
                'itbis' => $itbis,
                'categoria' => ($f['categoria'] ?? '') === '' ? null : mb_substr($f['categoria'], 0, 100),
                'codigo_barra' => $barra,
                'tipo' => $tipo,
                'tipo_venta' => $porPeso ? TipoVenta::PESADO : (($f['por_peso'] ?? '') === '' ? null : TipoVenta::CONTABLE),
                'unidad_base' => $porPeso ? ($unidad ?? 'libra') : (($f['por_peso'] ?? '') === '' ? null : 'unidad'),
                'controla_stock' => $tipo === TipoProducto::SERVICIO ? null : $controla,
                'existencia' => $existencia,
                'stock_minimo' => $minimo,
                'descripcion' => ($f['descripcion'] ?? '') === '' ? null : $f['descripcion'],
            ];
        }

        return [$datos, $errores];
    }

    /** "1,250.50", "RD$ 95", "95" → "1250.50". null si no es un número. */
    private function numero(string $valor): ?string
    {
        $limpio = str_replace(['RD$', '$', ',', ' '], '', trim($valor));

        return is_numeric($limpio) ? (string) round((float) $limpio, 3) : null;
    }

    private function siNo(string $valor): bool
    {
        return in_array(Str::of($valor)->ascii()->lower()->trim()->toString(), ['si', 's', '1', 'x', 'yes', 'true'], true);
    }
}
