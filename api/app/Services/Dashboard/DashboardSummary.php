<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Http\Resources\ShipmentResource;
use App\Models\Center;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Dashboard\DashboardPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Panel de inicio (hito 6C, §4). Todo sale de los scopes de visibilidad de cada módulo (nunca de condiciones propias),
 * con recuentos GROUP BY status y sin caché. $pharmacy llega ya validada como visible y viva (DashboardRequest).
 */
final class DashboardSummary
{
    /** Tamaño de las listas cortas (upcoming y pending). */
    public const LIST_LIMIT = 5;

    /** Claves de los recuentos de albaranes, en el orden del contrato con la web. */
    public const SHIPMENT_STATUSES = [
        Shipment::STATUS_DRAFT,
        Shipment::STATUS_PENDING,
        Shipment::STATUS_IN_TRANSIT,
        Shipment::STATUS_DELIVERED,
        Shipment::STATUS_FAILED,
        Shipment::STATUS_RETURNED,
        Shipment::STATUS_CANCELLED,
    ];

    /**
     * Respuesta de GET /dashboard: cada bloque, null sin su permiso (§4). counts siempre es un objeto; sus recuentos
     * pueden ser null.
     *
     * @return array{shipments: array<string, mixed>|null, incidents: array<string, mixed>|null, counts: array{centers: int|null, pharmacies: int|null, users: int|null}}
     */
    public function for(User $user, ?Pharmacy $pharmacy = null): array
    {
        return [
            'shipments' => $user->checkPermissionTo('shipments.view') ? $this->shipments($user, $pharmacy) : null,
            'incidents' => $user->checkPermissionTo('incidents.view') ? $this->incidents($user, $pharmacy) : null,
            'counts' => $this->counts($user, $pharmacy),
        ];
    }

    /**
     * Albaranes visibles (sin papelera): recuentos por estado de hoy y de la semana (scheduled_at en display_timezone),
     * los que están en ruta (sin fecha) y hasta 5 pendientes o en ruta de hoy por hora. Los borradores solo cuentan si
     * la visibilidad los incluye (el conductor nunca los ve).
     *
     * @return array{today: array<string, int>, week: array<string, int>, in_transit_now: int, upcoming: array<int, array<string, mixed>>}
     */
    public function shipments(User $user, ?Pharmacy $pharmacy = null): array
    {
        $pharmacyId = $pharmacy?->id;
        [$todayFrom, $todayTo] = DashboardPeriod::today();
        [$weekFrom, $weekTo] = DashboardPeriod::week();

        $upcoming = $this->shipmentQuery($user, $pharmacyId)
            ->whereIn('shipments.status', [Shipment::STATUS_PENDING, Shipment::STATUS_IN_TRANSIT])
            ->where('shipments.scheduled_at', '>=', $todayFrom)
            ->where('shipments.scheduled_at', '<', $todayTo)
            ->with(['center', 'driver'])
            ->orderBy('shipments.scheduled_at')
            ->orderBy('shipments.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'today' => $this->shipmentCounts($this->shipmentQuery($user, $pharmacyId), $todayFrom, $todayTo),
            'week' => $this->shipmentCounts($this->shipmentQuery($user, $pharmacyId), $weekFrom, $weekTo),
            'in_transit_now' => $this->shipmentQuery($user, $pharmacyId)
                ->where('shipments.status', Shipment::STATUS_IN_TRANSIT)
                ->count(),
            'upcoming' => $upcoming->map(function (Shipment $shipment): array {
                $center = $shipment->center;

                return [
                    'id' => $shipment->id,
                    'code' => $shipment->code,
                    'status' => $shipment->status,
                    'center' => $center === null ? null : ['id' => $center->id, 'name' => $center->nombre_centro],
                    'scheduled_at' => $shipment->scheduled_at?->toIso8601String(),
                    'driver' => ShipmentResource::person($shipment->driver),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Incidencias visibles: recuentos de abiertas y en curso y hasta 5 sin resolver, de la más antigua a la más nueva.
     * Con $pharmacy, las de los centros que atiende esa farmacia.
     *
     * @return array{open: int, in_progress: int, pending: array<int, array<string, mixed>>}
     */
    public function incidents(User $user, ?Pharmacy $pharmacy = null): array
    {
        $pharmacyId = $pharmacy?->id;

        $totals = $this->incidentQuery($user, $pharmacyId)
            ->whereIn('incidents.status', [Incident::STATUS_OPEN, Incident::STATUS_IN_PROGRESS])
            ->select('incidents.status')
            ->selectRaw('count(*) as total')
            ->groupBy('incidents.status')
            ->toBase()
            ->pluck('total', 'status');

        $pending = $this->incidentQuery($user, $pharmacyId)
            ->where('incidents.status', '!=', Incident::STATUS_RESOLVED)
            ->with('center')
            ->orderBy('incidents.created_at')
            ->orderBy('incidents.id')
            ->limit(self::LIST_LIMIT)
            ->get();

        return [
            'open' => (int) $totals->get(Incident::STATUS_OPEN, 0),
            'in_progress' => (int) $totals->get(Incident::STATUS_IN_PROGRESS, 0),
            'pending' => $pending->map(function (Incident $incident): array {
                $center = $incident->center;
                assert($center instanceof Center);

                return [
                    'id' => $incident->id,
                    'code' => $incident->code,
                    'title' => $incident->title,
                    'status' => $incident->status,
                    'center' => ['id' => $center->id, 'name' => $center->nombre_centro],
                    'created_at' => $incident->created_at?->toIso8601String(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * @return Builder<Shipment>
     */
    private function shipmentQuery(User $user, ?int $pharmacyId): Builder
    {
        $query = Shipment::query()->visibleTo($user);

        if ($pharmacyId !== null) {
            $query->where('shipments.pharmacy_id', $pharmacyId);
        }

        return $query;
    }

    /**
     * Tamaño del cliente según lo que ve quien pide: centros activos, farmacias vivas y usuarios activos. Cada recuento
     * es null sin su permiso de ver. Con $pharmacy, los centros que atiende y los usuarios asignados a ella; las
     * farmacias no cambian.
     *
     * @return array{centers: int|null, pharmacies: int|null, users: int|null}
     */
    public function counts(User $user, ?Pharmacy $pharmacy = null): array
    {
        $pharmacyId = $pharmacy?->id;

        return [
            'centers' => $user->checkPermissionTo('centers.view') ? $this->activeCenters($user, $pharmacyId) : null,
            'pharmacies' => $user->checkPermissionTo('pharmacies.view') ? Pharmacy::query()->visibleTo($user)->count() : null,
            'users' => $user->checkPermissionTo('users.view') ? $this->activeUsers($user, $pharmacyId) : null,
        ];
    }

    /**
     * @return Builder<Incident>
     */
    private function incidentQuery(User $user, ?int $pharmacyId): Builder
    {
        $query = Incident::query()->visibleTo($user);

        if ($pharmacyId !== null) {
            $query->whereIn('incidents.center_id', DB::table('center_pharmacy')->where('pharmacy_id', $pharmacyId)->select('center_id'));
        }

        return $query;
    }

    private function activeCenters(User $user, ?int $pharmacyId): int
    {
        $query = Center::query()->visibleTo($user)->where('centers.status', Center::STATUS_ACTIVE);

        if ($pharmacyId !== null) {
            $query->whereIn('centers.id', DB::table('center_pharmacy')->where('pharmacy_id', $pharmacyId)->select('center_id'));
        }

        return $query->count();
    }

    /**
     * User::visibleTo ya filtra por el cliente actual (sin Super-administradores); SoftDeletes quita a los borrados.
     */
    private function activeUsers(User $user, ?int $pharmacyId): int
    {
        $query = User::query()->visibleTo($user)->where('users.active', true);

        if ($pharmacyId !== null) {
            $query->whereIn('users.id', DB::table('pharmacy_user')->where('pharmacy_id', $pharmacyId)->select('user_id'));
        }

        return $query->count();
    }

    /**
     * Recuento por estado de los albaranes con scheduled_at en [$from, $to), con todas las claves (las que faltan, 0).
     *
     * @param  Builder<Shipment>  $query
     * @return array<string, int>
     */
    private function shipmentCounts(Builder $query, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $totals = $query
            ->where('shipments.scheduled_at', '>=', $from)
            ->where('shipments.scheduled_at', '<', $to)
            ->select('shipments.status')
            ->selectRaw('count(*) as total')
            ->groupBy('shipments.status')
            ->toBase()
            ->pluck('total', 'status');

        $counts = [];

        foreach (self::SHIPMENT_STATUSES as $status) {
            $counts[$status] = (int) $totals->get($status, 0);
        }

        return $counts;
    }
}
