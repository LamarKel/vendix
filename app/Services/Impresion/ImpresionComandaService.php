<?php

declare(strict_types=1);

namespace App\Services\Impresion;

use App\Enums\AnchoPapel;
use App\Enums\ModuloImpresion;
use App\Models\AreaComanda;
use App\Models\Comanda;
use App\Models\Empresa;
use App\Models\Impresora;
use App\Models\User;
use App\Support\DocumentoComanda;
use Illuminate\Support\Str;
use Mike42\Escpos\PrintConnectors\DummyPrintConnector;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\Printer;
use Throwable;

/**
 * Papeles del restaurante, con los mismos tres modos que el ticket de venta (red, agente, navegador).
 *
 * Con una sola impresora en el negocio no hay que configurar nada: sin impresora de Cocina, la
 * comanda sale por la de Facturación. El día que compren otra, se registra con el módulo Cocina o se
 * le pone a un área de comanda (AreaComanda: Barra, Postres...).
 */
class ImpresionComandaService
{
    public function __construct(private readonly ImpresionService $impresion, private readonly ColaImpresionService $cola) {}

    public function impresora(Empresa $empresa, ?User $usuario, string $tipo, int $areaId = 0): ?Impresora
    {
        $delArea = $areaId === 0 ? null : Impresora::query()
            ->where('empresa_id', $empresa->id)->activas()
            ->whereIn('id', AreaComanda::query()->where('empresa_id', $empresa->id)->whereKey($areaId)->select('impresora_id'))
            ->first();

        if ($delArea !== null) {
            return $delArea;
        }

        $cocina = $tipo === DocumentoComanda::CUENTA ? null : Impresora::query()
            ->where('empresa_id', $empresa->id)
            ->activas()
            ->porModulo(ModuloImpresion::COCINA)
            ->orderByDesc('predeterminada')
            ->first();

        return $cocina ?? $this->impresion->resolverImpresora(ModuloImpresion::FACTURACION, $usuario);
    }

    /**
     * Cada papel a la impresora de su área. Los que salen por el navegador van juntos en una sola
     * ventana (una hoja por área): el navegador bloquea la segunda ventana que se abre sola.
     *
     * @param  array<int, DocumentoComanda>  $documentos
     * @param  callable(string): string  $url  recibe las áreas ("0-3")
     * @return array<int, array{modo: string, exito: bool, error: ?string, url: string, agente?: array<string, string>, areas: array<int, ?string>}>
     */
    public function imprimirPorArea(Comanda $comanda, Empresa $empresa, ?User $usuario, array $documentos, callable $url): array
    {
        $resultados = $navegador = [];

        foreach ($documentos as $id => $documento) {
            $impresora = $this->impresora($empresa, $usuario, $documento->tipo, $id);

            if ($impresora?->imprimeDirecto()) {
                $resultados[] = [...$this->imprimir($comanda, $documento, $impresora, $url((string) $id)), 'areas' => [$documento->area]];
            } else {
                $navegador[$id] = [$documento, $impresora];
            }
        }

        if ($navegador !== []) {
            [$primero, $impresora] = reset($navegador);
            $resultados[] = [...$this->imprimir($comanda, $primero, $impresora, $url(implode('-', array_keys($navegador)))),
                'areas' => array_values(array_map(fn (array $n) => $n[0]->area, $navegador))];
        }

        return $resultados;
    }

    /**
     * Un fallo de impresión nunca deshace el pedido: se devuelve para avisar y reimprimir.
     *
     * @return array{modo: 'red'|'agente'|'tablet'|'navegador', exito: bool, error: ?string, url: string, agente?: array<string, string>}
     */
    public function imprimir(Comanda $comanda, DocumentoComanda $documento, ?Impresora $impresora, string $url): array
    {
        $ancho = $impresora?->ancho_papel ?? AnchoPapel::MM80;
        $url .= (str_contains($url, '?') ? '&' : '?').'ancho='.$ancho->value;

        if ($impresora?->esDeAgente()) {
            return ['modo' => 'agente', 'exito' => true, 'error' => null, 'url' => $url, 'agente' => [
                'impresora' => (string) ($impresora->nombre_sistema ?? ''),
                'datos' => base64_encode($this->bytes($documento, $ancho)),
                'titulo' => 'Vendix '.$comanda->etiquetaNumero(),
            ]];
        }

        if ($impresora?->esDeTablet()) {
            return $this->cola->encolar($impresora, $this->bytes($documento, $ancho),
                implode(' - ', array_filter([$comanda->titulo(), $documento->encabezado, $documento->area])), $url, auth()->user());
        }

        if ($impresora?->esDeRed()) {
            try {
                $printer = new Printer(new NetworkPrintConnector($impresora->ip, $impresora->puerto ?? 9100, 5));
                $this->escribir($printer, $documento, $ancho);
                $printer->cut();
                $printer->close();
            } catch (Throwable) {
                return ['modo' => 'red', 'exito' => false, 'url' => $url,
                    'error' => "La impresora «{$impresora->nombre}» no responde. Revisa que esté encendida y con papel."];
            }

            return ['modo' => 'red', 'exito' => true, 'error' => null, 'url' => $url];
        }

        return ['modo' => 'navegador', 'exito' => true, 'error' => null, 'url' => $url];
    }

    public function bytes(DocumentoComanda $documento, AnchoPapel $ancho): string
    {
        $conector = new DummyPrintConnector;
        $printer = new Printer($conector);
        $this->escribir($printer, $documento, $ancho);
        $printer->cut();
        $datos = $conector->getData();
        $printer->close();

        return $datos;
    }

    private function escribir(Printer $printer, DocumentoComanda $doc, AnchoPapel $ancho): void
    {
        $columnas = $ancho->columnas();
        // Las térmicas no traen la tabla de acentos por defecto: se imprime en ASCII.
        $linea = fn (string $texto, int $cols) => $printer->text(wordwrap(Str::ascii($texto), $cols, "\n", true)."\n");
        $separador = fn () => $printer->text(str_repeat('-', $columnas)."\n");

        if ($doc->tipo !== DocumentoComanda::CUENTA) {
            $printer->feed(DocumentoComanda::LINEAS_PARA_EL_GANCHO);
        }

        $printer->setJustification(Printer::JUSTIFY_CENTER);
        $printer->setEmphasis(true);
        $linea($doc->encabezado, $columnas);
        $printer->setTextSize(2, 2);
        $linea($doc->titulo, intdiv($columnas, 2));
        $printer->setTextSize(1, 1);
        $printer->setEmphasis(false);
        $printer->setJustification(Printer::JUSTIFY_LEFT);

        foreach ($doc->datos as $dato) {
            $linea($dato, $columnas);
        }

        $separador();

        foreach ($doc->lineas as $i => $l) {
            if ($l['importe'] !== null) {
                $texto = "{$l['cantidad']} x {$l['descripcion']}";
                $partes = explode("\n", wordwrap(Str::ascii($texto), $columnas - strlen($l['importe']) - 1, "\n", true));
                $ultima = array_pop($partes);
                foreach ($partes as $parte) {
                    $printer->text($parte."\n");
                }
                $printer->text($ultima.str_repeat(' ', max(1, $columnas - strlen($ultima) - strlen($l['importe']))).$l['importe']."\n");

                foreach ($l['detalle'] as $detalle) {
                    $linea('   '.$detalle, $columnas);
                }

                continue;
            }

            if ($i > 0) {
                $printer->feed();
            }

            // Cocina: letra al doble de alto para leerse de lejos.
            $printer->setEmphasis(true);
            $printer->setTextSize(1, 2);
            $linea("{$l['cantidad']} x {$l['descripcion']}", $columnas);

            foreach ($l['detalle'] as $detalle) {
                $linea('   '.$detalle, $columnas);
            }

            $printer->setTextSize(1, 1);
            $printer->setEmphasis(false);

            if ($l['nota'] !== null) {
                $linea('   >> '.mb_strtoupper($l['nota']), $columnas);
            }
        }

        $separador();

        foreach ($doc->resumen as $etiqueta => $valor) {
            $etiqueta = Str::ascii($etiqueta);
            $printer->text($etiqueta.str_repeat(' ', max(1, $columnas - strlen($etiqueta) - strlen($valor))).$valor."\n");
        }

        if ($doc->total !== null) {
            $printer->setEmphasis(true);
            $printer->setTextSize(1, 2);
            $printer->text('TOTAL'.str_repeat(' ', max(1, $columnas - 5 - strlen('RD$ '.$doc->total))).'RD$ '.$doc->total."\n");
            $printer->setTextSize(1, 1);
            $printer->setEmphasis(false);
        }

        if ($doc->pie !== null) {
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $linea($doc->pie, $columnas);
            $printer->setJustification(Printer::JUSTIFY_LEFT);
        }

        $printer->feed(2);
    }
}
