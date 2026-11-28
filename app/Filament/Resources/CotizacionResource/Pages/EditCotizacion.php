<?php

declare(strict_types=1);

namespace App\Filament\Resources\CotizacionResource\Pages;

use App\Filament\Resources\CotizacionResource;
use App\Models\Cotizacion;
use App\Services\CotizacionService;
use App\Support\MensajeError;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Throwable;

class EditCotizacion extends EditRecord
{
    protected static string $resource = CotizacionResource::class;

    /** Solo abiertas y vigentes; las demás se ven pero no se editan. */
    protected function authorizeAccess(): void
    {
        parent::authorizeAccess();

        /** @var Cotizacion $record */
        $record = $this->getRecord();
        abort_unless($record->estado->puedeEditar() && ! $record->vencida() && $record->venta_id === null, 403);
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $data['lineas'] = $this->getRecord()->detalles()->get()
            ->mapWithKeys(fn ($d) => [(string) Str::uuid() => [
                'producto_id' => $d->producto_id,
                'cantidad' => (float) $d->cantidad,
                'precio_unitario' => (string) $d->precio_unitario,
            ]])
            ->all();

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        try {
            /** @var Cotizacion $record */
            return app(CotizacionService::class)->actualizar($record, $data + ['lineas' => []], Filament::getTenant());
        } catch (Throwable $e) {
            Notification::make()->title(MensajeError::para($e))->danger()->send();

            throw new Halt;
        }
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
