<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\StoreIncidentRequest;
use App\Http\Requests\Incidents\UpdateIncidentRequest;
use App\Http\Resources\IncidentListResource;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Incidents\IncidentService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

class IncidentController extends Controller
{
    public function __construct(private readonly IncidentService $incidents) {}

    /**
     * Listado de incidencias visibles (hito 6B, §4.1). Los filtros solo estrechan lo visible.
     */
    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $search = ListQuery::stringParam($request, 'search');

        $query = Incident::query()->visibleTo($actor)
            ->with(['center', 'creator'])
            ->withCount('comments')
            ->when($search !== null, fn (Builder $q) => $q->where(fn (Builder $match) => $match
                ->where('code', 'like', ListQuery::like((string) $search))
                ->orWhere('title', 'like', ListQuery::like((string) $search))));

        $status = ListQuery::filter($request, 'status');

        if ($status !== null) {
            $query->where('status', $status);
        }

        // Ids solo si son enteros; cualquier otro valor se ignora.
        $centerId = ListQuery::filter($request, 'center_id');

        if ($centerId !== null && ctype_digit($centerId)) {
            $query->where('center_id', (int) $centerId);
        }

        $pharmacyId = ListQuery::filter($request, 'pharmacy_id');

        if ($pharmacyId !== null && ctype_digit($pharmacyId)) {
            // Solo una farmacia visible: con otra, el filtro no revela qué centros atiende (lista vacía).
            $query->whereIn('center_id', DB::table('center_pharmacy')
                ->where('pharmacy_id', (int) $pharmacyId)
                ->whereIn('pharmacy_id', Pharmacy::query()->visibleTo($actor)->select('pharmacies.id'))
                ->select('center_id'));
        }

        $from = self::day(ListQuery::filter($request, 'from'));
        $to = self::day(ListQuery::filter($request, 'to'));

        if ($from !== null) {
            $query->where('incident_date', '>=', $from);
        }

        if ($to !== null) {
            $query->where('incident_date', '<=', $to);
        }

        if (ListQuery::filter($request, 'mine') === 'true') {
            $query->where('created_by', $actor->id);
        }

        ListQuery::applySort($query, $request, ['incident_date', 'created_at', 'code', 'status'], '-incident_date');
        $query->orderByDesc('id');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), IncidentListResource::class);
    }

    public function store(StoreIncidentRequest $request): JsonResponse
    {
        $incident = $this->incidents->create($request->incidentAttributes(), $request->uploads(), $this->actor($request));

        return IncidentResource::detail($incident)->response()->setStatusCode(201);
    }

    public function show(Incident $incident): IncidentResource
    {
        return IncidentResource::detail($incident);
    }

    public function update(UpdateIncidentRequest $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->incidents->update($incident, $request->incidentAttributes(), $this->actor($request)));
    }

    public function destroy(Incident $incident): Response
    {
        $this->incidents->delete($incident);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }

    /**
     * YYYY-MM-DD válido, o null (el filtro se ignora).
     */
    private static function day(?string $value): ?string
    {
        if ($value === null || preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $parts) !== 1
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
            return null;
        }

        return $value;
    }
}
