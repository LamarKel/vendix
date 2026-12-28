<?php

declare(strict_types=1);

namespace App\Filament\Resources\IngredienteResource\Pages;

use App\Filament\Resources\IngredienteResource;
use App\Enums\TipoProducto;
use App\Enums\TipoVenta;
use App\Models\Producto;
use Filament\Facades\Filament;
use Filament\Resources\Pages\CreateRecord;

class CreateIngrediente extends CreateRecord
{
    protected static string $resource = IngredienteResource::class;

    /** El código lo pone el sistema. Lo que no va por unidad se trata como "por peso": al comprarlo se digita la cantidad y lo pagado. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $empresaId = Filament::getTenant()->id;
        $n = Producto::where('empresa_id', $empresaId)->where('es_insumo', true)->count();

        do {
            $codigo = 'ING-'.str_pad((string) ++$n, 4, '0', STR_PAD_LEFT);
        } while (Producto::where('empresa_id', $empresaId)->where('codigo', $codigo)->exists());

        return [
            ...$data, 'codigo' => $codigo, 'es_insumo' => true, 'tipo' => TipoProducto::PRODUCTO, 'precio' => 0, 'controla_stock' => true,
            'tipo_venta' => $data['unidad_base'] === 'unidad' ? TipoVenta::CONTABLE : TipoVenta::PESADO,
        ];
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
