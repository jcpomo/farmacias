<?php

declare(strict_types=1);

namespace App\Services\Dashboard;

use App\Http\Resources\ShipmentResource;
use App\Models\Pharmacy;
use App\Models\Shipment;
use App\Models\User;
use App\Support\Dashboard\DashboardPeriod;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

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
