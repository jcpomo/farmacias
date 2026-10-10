<?php

declare(strict_types=1);

namespace App\Http\Controllers\Shipments;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Shipments\SaveShipmentRequest;
use App\Http\Resources\ShipmentListResource;
use App\Http\Resources\ShipmentResource;
use App\Models\Shipment;
use App\Models\User;
use App\Services\Shipments\ShipmentService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

class ShipmentController extends Controller
{
    public function __construct(private readonly ShipmentService $shipments) {}

    /**
     * Listado de albaranes visibles (hito 5, §3.3). Los filtros de fecha son días en display_timezone sobre scheduled_at.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $search = ListQuery::stringParam($request, 'search');
        $trashed = ListQuery::filter($request, 'trashed') === 'only';

        if ($trashed && ! $actor->checkPermissionTo('shipments.delete')) {
            throw ApiException::forbidden('No tienes permiso para ver los albaranes eliminados.');
        }

        // Los filtros solo estrechan lo visible: filtrar por una farmacia o un centro ajenos no revela nada.
        $query = Shipment::query()->visibleTo($actor)
            ->with(['pharmacy', 'center', 'driver'])
            ->withCount('items')
            ->when($trashed, fn (Builder $q) => $q->onlyTrashed())
            ->when($search !== null, fn (Builder $q) => $q->where('code', 'like', ListQuery::like((string) $search)));

        foreach (['status', 'type'] as $field) {
            $value = ListQuery::filter($request, $field);

            if ($value !== null) {
                $query->where($field, $value);
            }
        }

        foreach (['pharmacy_id', 'center_id', 'driver_id'] as $field) {
            $value = ListQuery::filter($request, $field);

            if ($value !== null) {
                $query->where($field, (int) $value);
            }
        }

        $from = self::day(ListQuery::filter($request, 'date_from'));
        $to = self::day(ListQuery::filter($request, 'date_to'));

        if ($from !== null) {
            $query->where('scheduled_at', '>=', $from->copy()->utc());
        }

        if ($to !== null) {
            $query->where('scheduled_at', '<', $to->copy()->addDay()->utc());
        }

        ListQuery::applySort($query, $request, ['code', 'scheduled_at', 'status', 'created_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), ShipmentListResource::class);
    }

    public function store(SaveShipmentRequest $request): JsonResponse
    {
        $shipment = $this->shipments->create(
            $request->shipmentAttributes(),
            $request->itemRows(),
            $request->wantsPublish(),
            $this->actor($request),
        );

        return ShipmentResource::detail($shipment)->response()->setStatusCode(201);
    }

    /**
     * También un albarán de la papelera (la ruta lleva withTrashed): la ficha trae deleted_at y sus abilities a false.
     */
    public function show(Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($shipment);
    }

    public function update(SaveShipmentRequest $request, Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->shipments->update(
            $shipment,
            $request->shipmentAttributes(),
            $request->itemRows(),
            $request->wantsPublish(),
            $this->actor($request),
        ));
    }

    public function destroy(Shipment $shipment): Response
    {
        $this->shipments->delete($shipment);

        return response()->noContent();
    }

    public function restore(Shipment $shipment): ShipmentResource
    {
        return ShipmentResource::detail($this->shipments->restore($shipment));
    }

    public function forceDestroy(Shipment $shipment): Response
    {
        $this->shipments->forceDelete($shipment);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }

    /**
     * Medianoche del día YYYY-MM-DD en display_timezone, o null si no es una fecha válida (el filtro se ignora).
     */
    private static function day(?string $value): ?Carbon
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return Carbon::parse($value, (string) config('gesfar.app.display_timezone'))->startOfDay();
    }
}
