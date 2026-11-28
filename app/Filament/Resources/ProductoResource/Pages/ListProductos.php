<?php

namespace App\Filament\Resources\ProductoResource\Pages;

use App\Filament\Resources\ProductoResource;
use App\Services\ImportarProductosService;
use App\Support\MensajeError;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\FileUpload;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\HtmlString;
use Throwable;
use Filament\Resources\Pages\ListRecords;

class ListProductos extends ListRecords
{
    protected static string $resource = ProductoResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('importar')
                ->label('Importar desde Excel')
                ->icon(Heroicon::OutlinedArrowUpTray)
                ->color('gray')
                ->visible(fn () => auth()->user()?->can('productos.crear') && auth()->user()?->can('productos.editar'))
                ->modalHeading('Importar productos')
                ->modalDescription(new HtmlString('Use la <a href="'.route('productos.plantilla').'" class="underline font-semibold text-primary-600">plantilla de Excel</a>. Si el código ya existe se actualiza; si no, se crea. Si alguna fila tiene error no se importa nada y le decimos qué corregir. La existencia solo se usa para productos nuevos.'))
                ->modalSubmitActionLabel('Importar')
                ->form([
                    FileUpload::make('archivo')
                        ->label('Archivo (.xlsx o .csv)')
                        ->disk('local')
                        ->directory('importaciones')
                        ->acceptedFileTypes([
                            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                            'text/csv', 'text/plain', 'application/vnd.ms-excel',
                        ])
                        ->maxSize(10240)
                        ->required(),
                ])
                ->action(function (array $data) {
                    $ruta = Storage::disk('local')->path($data['archivo']);

                    try {
                        $r = app(ImportarProductosService::class)->importar($ruta, Filament::getTenant());
                    } catch (Throwable $e) {
                        Notification::make()->title('No se pudo importar')->body(MensajeError::para($e))->danger()->persistent()->send();

                        return;
                    } finally {
                        Storage::disk('local')->delete($data['archivo']);
                    }

                    if ($r['errores'] !== []) {
                        $lista = collect($r['errores'])->take(15)->implode('<br>');
                        $mas = count($r['errores']) > 15 ? '<br>… y '.(count($r['errores']) - 15).' filas más.' : '';
                        Notification::make()
                            ->title('No se importó nada: corrija '.count($r['errores']).' '.(count($r['errores']) === 1 ? 'fila' : 'filas'))
                            ->body(new HtmlString($lista.$mas))
                            ->danger()
                            ->persistent()
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->title('Importación completa')
                        ->body("{$r['creados']} productos nuevos, {$r['actualizados']} actualizados.")
                        ->success()
                        ->send();
                }),

            CreateAction::make(),
        ];
    }
}
