<?php

declare(strict_types=1);

namespace App\Services\Centers;

use App\Exceptions\ApiException;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Audit\Audit;
use App\Support\Api\ErrorCode;
use App\Support\Audit\AuditDiff;
use App\Support\Billing\PlanLimits;
use App\Support\Centers\CenterFields;
use App\Support\Centers\CenterOptions;
use App\Support\Tenancy\TenantLock;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CenterService
{
    /**
     * Datos de contacto y notas de la ficha (anexo del hito 4): director, supervisor y filas de profesionales
     * ({nombre, telefono, email}), responsable de pedidos y áreas de texto libre. Se auditan sin valor (hito 6C, §3.2);
     * el resto de columnas de CenterFields se audita con su valor.
     */
    public const REDACTED_FIELDS = [
        'director', 'supervisor',
        'medicos', 'enfermeros', 'fisioterapeutas', 'terapeutas', 'trabajadores_sociales', 'dietistas', 'otros',
        'nombre_responsable_pedidos',
        'otros_profesionales_descripcion', 'otros_miembros', 'descripcion_almacenamiento', 'distribucion_descripcion',
    ];

    public function __construct(
        private readonly TenantLock $lock,
        private readonly PlanLimits $limits,
    ) {}

    /**
     * Alta. Un centro activo ocupa una plaza del plan; pendiente o inactivo, no. Sin $actor (invitación pública, 4C)
     * el centro queda sin autor.
     *
     * @param  array<string, mixed>  $attributes  columnas normalizadas de los 7 pasos
     * @param  list<int>  $pharmacyIds
     */
    public function create(array $attributes, array $pharmacyIds, ?User $actor): Center
    {
        return DB::transaction(function () use ($attributes, $pharmacyIds, $actor): Center {
            $tenant = $this->lock->acquire();

            if (($attributes['status'] ?? null) === Center::STATUS_ACTIVE) {
                $this->limits->assertCanAdd($tenant, 'centers');
            }

            $center = new Center($attributes);
            $center->forceFill(['created_by' => $actor?->id])->save();
            $center->pharmacies()->sync($pharmacyIds);
            // Sin $actor ni sesión (invitación pública), el registro queda como «Invitación pública».
            Audit::record('center.created', $center, [], $actor);

            return $center->refresh();
        });
    }

    /**
     * Guarda los campos de un paso. Paso 1: pasar a activo desde otro estado exige plaza. Paso 6: sustituye las farmacias.
     * Auditoría: el cambio de estado va en center.status_changed y el resto del paso (con las farmacias) en center.updated.
     *
     * @param  array<string, mixed>  $attributes  columnas normalizadas del paso
     * @param  list<int>|null  $pharmacyIds
     */
    public function updateStep(Center $center, int $step, array $attributes, ?array $pharmacyIds, User $actor): Center
    {
        return DB::transaction(function () use ($center, $step, $attributes, $pharmacyIds, $actor): Center {
            $tenant = $this->lock->acquire();
            // Con el cliente bloqueado se decide sobre el estado actual, no sobre el cargado antes.
            $center->refresh();

            if ($step === 1 && $attributes['status'] === Center::STATUS_ACTIVE && $center->status !== Center::STATUS_ACTIVE) {
                $this->limits->assertCanAdd($tenant, 'centers');
            }

            $fields = CenterFields::STEPS[$step];
            $before = self::auditValues($center, $fields);
            $beforePharmacies = $pharmacyIds !== null ? $this->pharmacyNames($center) : null;

            $center->fill($attributes)->save();

            if ($pharmacyIds !== null) {
                $center->pharmacies()->sync($this->withHiddenPharmacies($center, $pharmacyIds, $actor));
            }

            $changes = AuditDiff::between($before, self::auditValues($center, $fields), $fields, self::REDACTED_FIELDS);
            $status = $changes['status'] ?? null;
            unset($changes['status']);

            if ($beforePharmacies !== null) {
                $pharmacyChanges = AuditDiff::lists($beforePharmacies, $this->pharmacyNames($center));

                if ($pharmacyChanges !== null) {
                    $changes['pharmacies'] = $pharmacyChanges;
                }
            }

            if ($status !== null) {
                Audit::record('center.status_changed', $center, ['status' => $status], $actor);
            }

            if ($changes !== []) {
                Audit::record('center.updated', $center, ['step' => ['old' => null, 'new' => CenterReport::STEP_TITLES[$step]], ...$changes], $actor);
            }

            return $center;
        });
    }

    /**
     * Borrado lógico: conserva farmacias, técnicos y documentos para poder restaurarlo. Con albaranes sin cerrar
     * (borrador, pendiente o en ruta, fuera de la papelera) responde 409 (hito 5, §2). Bloquea el cliente: el alta,
     * la edición y la restauración de albaranes también lo bloquean.
     */
    public function delete(Center $center): void
    {
        DB::transaction(function () use ($center): void {
            $this->lock->acquire();
            $open = Shipment::query()->where('center_id', $center->id)->whereIn('status', Shipment::OPEN_STATUSES)->count();

            if ($open > 0) {
                throw new ApiException(ErrorCode::ResourceInUse, $open === 1
                    ? 'Este centro tiene 1 albarán sin cerrar.'
                    : "Este centro tiene {$open} albaranes sin cerrar.", 409);
            }

            $center->delete();
            Audit::record('center.trashed', $center);
        });
    }

    /**
     * Restaura de la papelera. Si sus farmacias se borraron mientras tanto, exige otras (pharmacy_ids); si siguen vivas,
     * pharmacy_ids se ignora. Un centro activo vuelve a ocupar plaza.
     *
     * @param  list<int>|null  $pharmacyIds
     */
    public function restore(Center $center, ?array $pharmacyIds): Center
    {
        return DB::transaction(function () use ($center, $pharmacyIds): Center {
            $tenant = $this->lock->acquire();
            $center->refresh();

            if (! $center->trashed()) {
                return $center;
            }

            if (! $center->pharmacies()->exists()) {
                if ($pharmacyIds === null) {
                    throw ValidationException::withMessages([
                        'pharmacy_ids' => ['Este centro ya no tiene farmacias. Elige al menos una para restaurarlo.'],
                    ]);
                }

                $center->pharmacies()->sync($pharmacyIds);
            }

            if ($center->status === Center::STATUS_ACTIVE) {
                $this->limits->assertCanAdd($tenant, 'centers');
            }

            $center->restore();
            Audit::record('center.restored', $center);

            return $center;
        });
    }

    /**
     * Quien no ve todas las farmacias solo cambia las suyas: las que el centro tiene fuera de su alcance se conservan.
     *
     * @param  list<int>  $requested
     * @return list<int>
     */
    private function withHiddenPharmacies(Center $center, array $requested, User $actor): array
    {
        if ($actor->hasAllPharmacies()) {
            return $requested;
        }

        $hidden = $center->pharmacies()
            ->whereNotIn('pharmacies.id', Pharmacy::query()->visibleTo($actor)->select('pharmacies.id'))
            ->pluck('pharmacies.id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_unique([...$requested, ...$hidden]));
    }

    /**
     * Valores de la ficha tal como se auditan: las opciones con su etiqueta (center_options.php), el resto tal cual.
     *
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function auditValues(Center $center, array $fields): array
    {
        $values = [];

        foreach ($fields as $field) {
            $value = $center->getAttribute($field);
            $list = CenterFields::OPTION_LISTS[$field] ?? null;

            if ($list !== null && is_string($value)) {
                $value = CenterOptions::label($list, $value);
            } elseif ($list !== null && is_array($value)) {
                $value = array_map(fn ($item) => is_string($item) ? CenterOptions::label($list, $item) : $item, $value);
            }

            $values[$field] = $value;
        }

        return $values;
    }

    /**
     * @return array<int, string>
     */
    private function pharmacyNames(Center $center): array
    {
        return $center->pharmacies()->pluck('pharmacies.name', 'pharmacies.id')->map(fn ($name): string => (string) $name)->all();
    }

    /**
     * Ubicación en el mapa; las dos coordenadas a null la quitan.
     */
    public function updateLocation(Center $center, ?float $latitude, ?float $longitude): Center
    {
        $center->forceFill(['latitude' => $latitude, 'longitude' => $longitude])->save();

        return $center;
    }
}
