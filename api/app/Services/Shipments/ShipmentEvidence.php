<?php

declare(strict_types=1);

namespace App\Services\Shipments;

use App\Exceptions\ApiException;
use App\Models\File;
use App\Models\Shipment;
use App\Models\ShipmentSignature;
use App\Models\ShipmentTemperatureLog;
use App\Models\User;
use App\Services\Files\FileStorage;
use App\Support\Shipments\OccurredAt;
use App\Support\Shipments\ShipmentStateMachine;
use App\Support\Shipments\TemperatureRanges;
use Carbon\CarbonInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Temperaturas, firma y fotos de un albarán. Los métodos públicos addTemperature y addPhoto abren su propia
 * transacción y bloquean la fila del albarán; el resto se llaman con la fila ya bloqueada (ShipmentWorkflow).
 */
final class ShipmentEvidence
{
    public const NOT_CARRIED = [
        TemperatureRanges::ROOM => 'El albarán no lleva nevera de ambiente.',
        TemperatureRanges::COLD_CHAIN => 'El albarán no lleva nevera de cadena de frío.',
    ];

    public const MISSING = [
        TemperatureRanges::ROOM => 'Indica la temperatura de la nevera de ambiente.',
        TemperatureRanges::COLD_CHAIN => 'Indica la temperatura de la nevera de cadena de frío.',
    ];

    private const READING_FIELDS = [TemperatureRanges::ROOM => 'room_temp', TemperatureRanges::COLD_CHAIN => 'cold_chain_temp'];

    public function __construct(private readonly FileStorage $files, private readonly ShipmentNotifier $notifier) {}

    public static function carries(Shipment $shipment, string $cooler): bool
    {
        return $cooler === TemperatureRanges::ROOM ? $shipment->has_room_cooler : $shipment->has_cold_chain_cooler;
    }

    /**
     * Temperaturas de la salida o la entrega: la de cada nevera que lleva el albarán es obligatoria y la de una que no
     * lleva da 422. Se validan todas antes de guardar ninguna.
     */
    public function logCoolerReadings(Shipment $shipment, ?float $room, ?float $coldChain, CarbonInterface $at, User $actor): void
    {
        $readings = [TemperatureRanges::ROOM => $room, TemperatureRanges::COLD_CHAIN => $coldChain];
        $errors = [];

        foreach ($readings as $cooler => $value) {
            $carried = self::carries($shipment, $cooler);

            if ($carried && $value === null) {
                $errors[self::READING_FIELDS[$cooler]] = [self::MISSING[$cooler]];
            }

            if (! $carried && $value !== null) {
                $errors[self::READING_FIELDS[$cooler]] = [self::NOT_CARRIED[$cooler]];
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        foreach ($readings as $cooler => $value) {
            if ($value !== null) {
                $this->logTemperature($shipment, $cooler, $value, $at, $actor, null);
            }
        }
    }

    /**
     * Una lectura manual. is_out_of_range se calcula aquí con el rango vigente y no cambia si luego cambia el rango.
     * Fuera de rango, avisa a quien creó el albarán (hito 6A): un aviso por lectura, dentro de la transacción de quien llama.
     */
    public function logTemperature(Shipment $shipment, string $cooler, float $celsius, CarbonInterface $at, User $actor, ?string $notes): ShipmentTemperatureLog
    {
        $log = $shipment->temperatureLogs()->create([
            'cooler_type' => $cooler,
            'temp_celsius' => $celsius,
            'recorded_at' => $at,
            'is_out_of_range' => TemperatureRanges::isOutOfRange($cooler, $celsius),
            'source' => ShipmentTemperatureLog::SOURCE_MANUAL,
            'recorded_by' => $actor->id,
            'notes' => $notes,
        ]);

        if ($log->is_out_of_range) {
            $this->notifier->notify($shipment, ShipmentNotifier::TEMPERATURE_OUT_OF_RANGE, $actor, $log);
        }

        return $log;
    }

    /**
     * La imagen (PNG ya validado) va a files (categoría signature) y la fila de la firma la referencia.
     */
    public function storeSignature(Shipment $shipment, string $png, string $signerName, ?string $document, CarbonInterface $at, User $actor): File
    {
        $file = $this->files->storeContents($shipment, $png, "firma-{$shipment->code}.png", 'image/png', 'png', File::CATEGORY_SIGNATURE, $actor);

        try {
            $shipment->signature()->create([
                'type' => ShipmentSignature::TYPE_DELIVERY,
                'signer_name' => $signerName,
                'signer_id_document' => $document,
                'signed_at' => $at,
                'file_id' => $file->id,
            ]);
        } catch (Throwable $e) {
            Storage::disk($file->disk)->delete($file->path);

            throw $e;
        }

        return $file;
    }

    public function assertCanAddPhoto(Shipment $shipment): void
    {
        $max = (int) config('gesfar.shipments.max_photos');

        if ($shipment->photos()->count() >= $max) {
            throw ValidationException::withMessages(['photo' => ["Este albarán ya tiene el máximo de {$max} fotos."]]);
        }
    }

    public function storePhoto(Shipment $shipment, UploadedFile $photo, User $actor): File
    {
        $this->assertCanAddPhoto($shipment);

        return $this->files->store($shipment, $photo, File::CATEGORY_PHOTO, $actor);
    }

    /**
     * Lectura suelta (POST /shipments/{id}/temperature-logs): en estados no finales y para una nevera que lleve.
     */
    public function addTemperature(Shipment $shipment, User $actor, string $cooler, float $celsius, ?string $recordedAt, ?string $notes): Shipment
    {
        return DB::transaction(function () use ($shipment, $actor, $cooler, $celsius, $recordedAt, $notes): Shipment {
            $locked = $this->lockOpen($shipment, 'No se pueden registrar temperaturas en un albarán cerrado.');

            if (! self::carries($locked, $cooler)) {
                throw ValidationException::withMessages(['cooler_type' => [self::NOT_CARRIED[$cooler]]]);
            }

            $this->logTemperature($locked, $cooler, $celsius, OccurredAt::resolve($recordedAt, 'recorded_at'), $actor, $notes);

            return $locked;
        });
    }

    /**
     * Foto suelta (POST /shipments/{id}/photos): en estados no finales, hasta el máximo. Si la transacción se
     * deshace después de escribir el fichero (p. ej. falla el commit), el fichero se borra.
     */
    public function addPhoto(Shipment $shipment, User $actor, UploadedFile $photo): Shipment
    {
        $stored = null;

        try {
            return DB::transaction(function () use ($shipment, $actor, $photo, &$stored): Shipment {
                $locked = $this->lockOpen($shipment, 'No se pueden añadir fotos a un albarán cerrado.');
                $stored = $this->storePhoto($locked, $photo, $actor);

                return $locked;
            });
        } catch (Throwable $e) {
            if ($stored instanceof File) {
                Storage::disk($stored->disk)->delete($stored->path);
            }

            throw $e;
        }
    }

    /**
     * Fila bloqueada (las fotos se cuentan sin carreras) y estado no final, comprobado sobre la fila bloqueada
     * (si no, 422 INVALID_TRANSITION).
     */
    private function lockOpen(Shipment $shipment, string $message): Shipment
    {
        $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->firstOrFail();

        if (ShipmentStateMachine::isFinal($locked->status)) {
            throw ApiException::invalidTransition($message);
        }

        return $locked;
    }
}
