<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Pharmacies\SavePharmacyRequest;
use App\Http\Resources\PharmacyResource;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Pharmacies\PharmacyService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PharmacyController extends Controller
{
    public function __construct(private readonly PharmacyService $pharmacies) {}

    public function index(Request $request): JsonResponse
    {
        $search = ListQuery::stringParam($request, 'search');
        $query = Pharmacy::query()->visibleTo($this->actor($request))->withCount('users')
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like($search);
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('city', 'like', $term)->orWhere('nif', 'like', $term));
            });

        ListQuery::applySort($query, $request, ['name', 'city', 'created_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), PharmacyResource::class);
    }

    public function store(SavePharmacyRequest $request): JsonResponse
    {
        $pharmacy = $this->pharmacies->create($request->validated(), $this->actor($request));

        return (new PharmacyResource($pharmacy->loadCount('users')))->response()->setStatusCode(201);
    }

    public function show(Pharmacy $pharmacy): PharmacyResource
    {
        return new PharmacyResource($pharmacy->loadCount('users'));
    }

    public function update(SavePharmacyRequest $request, Pharmacy $pharmacy): PharmacyResource
    {
        return new PharmacyResource($this->pharmacies->update($pharmacy, $request->validated())->loadCount('users'));
    }

    public function destroy(Pharmacy $pharmacy): Response
    {
        $this->pharmacies->delete($pharmacy);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
