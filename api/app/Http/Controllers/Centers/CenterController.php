<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\RestoreCenterRequest;
use App\Http\Requests\Centers\StoreCenterRequest;
use App\Http\Requests\Centers\UpdateCenterStepRequest;
use App\Http\Resources\CenterListResource;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Centers\CenterService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CenterController extends Controller
{
    public function __construct(private readonly CenterService $centers) {}

    public function index(Request $request): JsonResponse
    {
        return $this->listing($request, null);
    }

    /**
     * Centros visibles que atiende una farmacia (pestaña «Centros» de la ficha de farmacia).
     */
    public function forPharmacy(Request $request, Pharmacy $pharmacy): JsonResponse
    {
        return $this->listing($request, $pharmacy);
    }

    public function store(StoreCenterRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $center = $this->centers->create($request->centerAttributes(), $request->pharmacyIds(), $actor);

        return CenterResource::detail($center, $actor)->response()->setStatusCode(201);
    }

    public function show(Request $request, Center $center): CenterResource
    {
        return CenterResource::detail($center, $this->actor($request));
    }

    public function updateStep(UpdateCenterStepRequest $request, Center $center): CenterResource
    {
        $actor = $this->actor($request);
        $center = $this->centers->updateStep($center, $request->step(), $request->stepAttributes(), $request->pharmacyIds(), $actor);

        return CenterResource::detail($center, $actor);
    }

    public function destroy(Center $center): Response
    {
        $this->centers->delete($center);

        return response()->noContent();
    }

    public function restore(RestoreCenterRequest $request, Center $center): CenterResource
    {
        return CenterResource::detail($this->centers->restore($center, $request->pharmacyIds()), $this->actor($request));
    }

    /**
     * Listado de centros visibles (§3.3 del hito 4), opcionalmente de una farmacia.
     */
    private function listing(Request $request, ?Pharmacy $pharmacy): JsonResponse
    {
        $actor = $this->actor($request);
        $search = ListQuery::stringParam($request, 'search');
        $status = ListQuery::filter($request, 'status');
        $pharmacyFilter = ListQuery::filter($request, 'pharmacy');
        $trashed = ListQuery::filter($request, 'trashed') === 'only';

        if ($trashed && ! $actor->checkPermissionTo('centers.delete')) {
            throw ApiException::forbidden('No tienes permiso para ver los centros eliminados.');
        }

        $visiblePharmacies = Pharmacy::query()->visibleTo($actor)->select('pharmacies.id');

        $query = Center::query()->visibleTo($actor)
            ->with(['avatar', 'pharmacies' => fn ($q) => $q->whereIn('pharmacies.id', $visiblePharmacies)->orderBy('pharmacies.name')])
            ->when($trashed, fn (Builder $q) => $q->onlyTrashed())
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like((string) $search);
                $q->where(fn (Builder $w) => $w->where('nombre_centro', 'like', $term)->orWhere('ciudad', 'like', $term));
            })
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            // La farmacia del filtro también tiene que ser visible: si no, el filtro revelaría qué centros atiende.
            ->when($pharmacyFilter !== null, fn (Builder $q) => $q->whereHas('pharmacies', fn (Builder $p) => $p
                ->whereIn('pharmacies.id', $visiblePharmacies)
                ->where('pharmacies.id', (int) $pharmacyFilter)));

        if ($pharmacy !== null) {
            $query->whereHas('pharmacies', fn (Builder $p) => $p->where('pharmacies.id', $pharmacy->id));
        }

        ListQuery::applySort($query, $request, ['nombre_centro', 'ciudad', 'status', 'created_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), CenterListResource::class);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
