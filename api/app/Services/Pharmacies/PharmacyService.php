<?php

declare(strict_types=1);

namespace App\Services\Pharmacies;

use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Api\ErrorCode;
use App\Support\Audit\AuditDiff;
use App\Support\Billing\PlanLimits;
use App\Support\Tenancy\TenantLock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class PharmacyService
{
    /** Campos de la farmacia que se auditan con su valor (hito 6C, §3.2). */
    public const AUDITED_FIELDS = [
        'name', 'pharmacy_number', 'address', 'city', 'province', 'zip_code', 'country', 'website',
        'owner_name', 'owner_last_name', 'professional_college', 'collegiate_number',
        'order_manager', 'order_manager_2', 'robot_manager', 'robot_manager_2', 'current_system',
        'has_robot', 'has_robot_space', 'robot_space_area', 'num_technicians', 'num_pharmacists',
        'has_spd_experience', 'num_spd_patients', 'pharmacy_systems', 'has_center_management_experience',
    ];

    /** Sensibles: el NIF (suele ser el del titular), el IBAN y todos los teléfonos y emails; se marcan cambiados sin valor. */
    public const REDACTED_FIELDS = [
        'nif', 'iban', 'phone', 'owner_phone', 'owner_email',
        'order_manager_phone', 'order_manager_email', 'order_manager_2_phone', 'order_manager_2_email',
        'robot_manager_phone', 'robot_manager_email', 'robot_manager_2_phone', 'robot_manager_2_email',
    ];

    public function __construct(
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(array $data, User $actor): Pharmacy
    {
        return DB::transaction(function () use ($data, $actor): Pharmacy {
            $this->limits->assertCanAdd($this->lock->acquire(), 'pharmacies');

            $pharmacy = Pharmacy::query()->create($data);

            // Si no, crearía una farmacia que luego no podría ver.
            if (! $actor->hasAllPharmacies()) {
                $pharmacy->users()->attach($actor->id);
            }

            Audit::record('pharmacy.created', $pharmacy, [], $actor);

            return $pharmacy->refresh();
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(Pharmacy $pharmacy, array $data): Pharmacy
    {
        return DB::transaction(function () use ($pharmacy, $data): Pharmacy {
            $columns = [...self::AUDITED_FIELDS, ...self::REDACTED_FIELDS];
            $before = $pharmacy->only($columns);
            $pharmacy->update($data);
            $changes = AuditDiff::between($before, $pharmacy->only($columns), self::AUDITED_FIELDS, self::REDACTED_FIELDS);

            if ($changes !== []) {
                Audit::record('pharmacy.updated', $pharmacy, $changes);
            }

            return $pharmacy->refresh();
        });
    }

    public function delete(Pharmacy $pharmacy): void
    {
        DB::transaction(function () use ($pharmacy): void {
            $this->lock->acquire();

            if (Pharmacy::query()->count() <= 1) {
                throw new ApiException(ErrorCode::LastPharmacy, 'No se puede eliminar la única farmacia de la cuenta.', 422);
            }

            $this->assertNotExclusiveForCenters($pharmacy);
            $this->assertNoOpenShipments($pharmacy);

            $pharmacy->users()->detach();
            // También de los centros en la papelera: al restaurarlos, si no les queda farmacia, se pide otra.
            $pharmacy->centers()->detach();
            $pharmacy->delete();
            Audit::record('pharmacy.deleted', $pharmacy);
        });
    }

    /**
     * Una farmacia con albaranes sin cerrar (borrador, pendiente o en ruta, fuera de la papelera) no se borra (hito 5, §2).
     */
    private function assertNoOpenShipments(Pharmacy $pharmacy): void
    {
        $open = Shipment::query()->where('pharmacy_id', $pharmacy->id)->whereIn('status', Shipment::OPEN_STATUSES)->count();

        if ($open === 0) {
            return;
        }

        throw new ApiException(ErrorCode::ResourceInUse, $open === 1
            ? 'Esta farmacia tiene 1 albarán sin cerrar.'
            : "Esta farmacia tiene {$open} albaranes sin cerrar.", 409);
    }

    /**
     * Todo centro no borrado debe conservar al menos una farmacia viva (hito 4, §2).
     */
    private function assertNotExclusiveForCenters(Pharmacy $pharmacy): void
    {
        $exclusive = Center::query()
            ->whereHas('pharmacies', fn (Builder $q) => $q->whereKey($pharmacy->id))
            ->whereDoesntHave('pharmacies', fn (Builder $q) => $q->whereKeyNot($pharmacy->id))
            ->count();

        if ($exclusive === 0) {
            return;
        }

        $message = $exclusive === 1
            ? 'Esta farmacia atiende en exclusiva a 1 centro. Asígnale otra farmacia o bórralo antes.'
            : "Esta farmacia atiende en exclusiva a {$exclusive} centros. Asígnales otra farmacia o bórralos antes.";

        throw new ApiException(ErrorCode::ResourceInUse, $message, 409);
    }
}
