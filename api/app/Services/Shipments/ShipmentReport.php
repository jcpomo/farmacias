<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Models\Shipment;
use App\Models\ShipmentItem;
use App\Models\ShipmentStatusHistory;
use App\Models\ShipmentTemperatureLog;
use App\Support\Shipments\TemperatureRanges;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Storage;

/**
 * Datos del PDF del albarán (hito 5, §3.6): cabecera, origen y conductor, destino, tiempos, carga, líneas (devueltas
 * marcadas), neveras y temperaturas (fuera de rango en rojo con el rango), firma, motivo de cierre y observaciones.
 * Sin fotos ni historial completo. Las fechas, en display_timezone.
 */
final class ShipmentReport
{
    public const CLOSING_REASON_LABELS = [
        Shipment::STATUS_CANCELLED => 'Motivo de la cancelación',
        Shipment::STATUS_FAILED => 'Motivo del fallo',
        Shipment::STATUS_RETURNED => 'Motivo de la devolución',
    ];

    public function __construct(private readonly TenantContext $context) {}

    /**
     * @return array<string, mixed>
     */
    public function data(Shipment $shipment): array
    {
        $shipment->load(['pharmacy', 'center', 'driver', 'items', 'temperatureLogs', 'signature.file', 'statusHistory']);
        $center = $shipment->center;
        $driver = $shipment->driver;

        return [
            'tenant_name' => $this->context->tenant()->name,
            'shipment' => $shipment,
            'status_label' => Shipment::STATUS_LABELS[$shipment->status] ?? $shipment->status,
            'type_label' => Shipment::TYPE_LABELS[$shipment->type] ?? $shipment->type,
            'pharmacy_name' => (string) $shipment->pharmacy?->name,
            'driver_name' => $driver === null ? null : trim($driver->name.' '.$driver->last_name),
            'center' => $center === null ? null : [
                'name' => $center->nombre_centro,
                'address' => implode(', ', array_filter([
                    (string) $center->getAttribute('direccion'),
                    trim($center->getAttribute('zip').' '.$center->ciudad),
                    (string) $center->provincia,
                ], fn (string $part): bool => $part !== '')),
            ],
            'times' => [
                ['label' => 'Programado', 'value' => $this->date($shipment->scheduled_at)],
                ['label' => 'Salida', 'value' => $this->date($shipment->departed_at)],
                ['label' => 'Llegada', 'value' => $this->date($shipment->arrived_at)],
                ['label' => 'Cierre', 'value' => $this->date($shipment->completed_at)],
            ],
            'load' => [
                ['label' => 'Bultos', 'value' => (string) $shipment->num_packages],
                ['label' => 'Contenedores', 'value' => (string) $shipment->num_containers],
                ['label' => 'Nº de serie de los contenedores', 'value' => $shipment->container_serials ?? '—'],
                ['label' => 'Caja de alimentación', 'value' => $shipment->has_food_box ? 'Sí' : 'No'],
                ['label' => 'Pañales', 'value' => $shipment->has_diapers ? 'Sí' : 'No'],
                ['label' => 'Otros productos', 'value' => $shipment->other_products ?? '—'],
                ['label' => 'Documentación incluida', 'value' => $shipment->documentation_included ? 'Sí' : 'No'],
            ],
            'items' => $shipment->items->map(fn (ShipmentItem $item): array => [
                'name' => $item->name,
                'national_code' => $item->national_code,
                'quantity' => $item->quantity,
                'batch' => $item->batch,
                'expiry_date' => $item->expiry_date?->format('d/m/Y'),
                'cold_chain' => $item->requires_cold_chain ? 'Sí' : 'No',
                'returned' => $item->is_returned ? 'Devuelta'.($item->return_reason !== null ? ': '.$item->return_reason : '') : '',
            ])->values()->all(),
            'coolers' => $this->coolers($shipment),
            'temperatures' => $shipment->temperatureLogs->map(fn (ShipmentTemperatureLog $log): array => [
                'cooler' => TemperatureRanges::LABELS[$log->cooler_type] ?? $log->cooler_type,
                'value' => number_format((float) $log->temp_celsius, 2, ',', '').' °C',
                'recorded_at' => $this->date($log->recorded_at),
                'out_of_range' => $log->is_out_of_range,
                'range' => TemperatureRanges::describe($log->cooler_type),
            ])->values()->all(),
            'signature' => $this->signature($shipment),
            'closing_reason' => $this->closingReason($shipment),
            'generated_at' => $this->date(now()),
        ];
    }

    public function filename(Shipment $shipment): string
    {
        return "Albaran_{$shipment->code}.pdf";
    }

    /**
     * @return list<array{label: string, serial: string|null, range: string}>
     */
    private function coolers(Shipment $shipment): array
    {
        $coolers = [];

        if ($shipment->has_room_cooler) {
            $coolers[] = ['label' => TemperatureRanges::LABELS[TemperatureRanges::ROOM], 'serial' => $shipment->room_cooler_serial, 'range' => TemperatureRanges::describe(TemperatureRanges::ROOM)];
        }

        if ($shipment->has_cold_chain_cooler) {
            $coolers[] = ['label' => TemperatureRanges::LABELS[TemperatureRanges::COLD_CHAIN], 'serial' => $shipment->cold_chain_cooler_serial, 'range' => TemperatureRanges::describe(TemperatureRanges::COLD_CHAIN)];
        }

        return $coolers;
    }

    /**
     * La imagen va incrustada (data URI): dompdf no puede pedir la URL firmada.
     *
     * @return array{image: string|null, name: string, document: string|null, signed_at: string|null}|null
     */
    private function signature(Shipment $shipment): ?array
    {
        $signature = $shipment->signature;

        if ($signature === null) {
            return null;
        }

        $file = $signature->file;
        $contents = $file === null ? null : Storage::disk($file->disk)->get($file->path);

        return [
            'image' => $contents === null ? null : 'data:image/png;base64,'.base64_encode($contents),
            'name' => $signature->signer_name,
            'document' => $signature->signer_id_document,
            'signed_at' => $this->date($signature->signed_at),
        ];
    }

    /**
     * Motivo de la última transición a cancelado, fallido o devuelto, si tiene.
     *
     * @return array{label: string, reason: string}|null
     */
    private function closingReason(Shipment $shipment): ?array
    {
        $row = $shipment->statusHistory
            ->filter(fn (ShipmentStatusHistory $h): bool => isset(self::CLOSING_REASON_LABELS[$h->to_status]) && $h->reason !== null)
            ->last();

        return $row === null ? null : ['label' => self::CLOSING_REASON_LABELS[$row->to_status], 'reason' => (string) $row->reason];
    }

    private function date(?CarbonInterface $date): ?string
    {
        return $date?->copy()->timezone((string) config('gesfar.app.display_timezone'))->format('d/m/Y H:i');
    }
}
