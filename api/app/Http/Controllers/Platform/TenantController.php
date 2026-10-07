<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\StoreTenantRequest;
use App\Http\Requests\Platform\UpdateTenantRequest;
use App\Http\Resources\Platform\TenantResource;
use App\Models\Tenant;
use App\Services\Platform\TenantLifecycleService;
use App\Services\Platform\TenantProvisioningService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TenantController extends Controller
{
    public function __construct(private readonly TenantLifecycleService $lifecycle) {}

    public function index(Request $request): JsonResponse
    {
        $status = ListQuery::filter($request, 'status');
        $billingStatus = ListQuery::filter($request, 'billing_status');
        $search = ListQuery::stringParam($request, 'search');
        $query = Tenant::query()->withCount(['pharmacies', 'users'])
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($billingStatus !== null, fn (Builder $q) => $q->where('billing_status', $billingStatus))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like($search);
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('cif', 'like', $term)->orWhere('contact_email', 'like', $term));
            });

        ListQuery::applySort($query, $request, ['name', 'created_at', 'status', 'trial_ends_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), TenantResource::class);
    }

    public function store(StoreTenantRequest $request, TenantProvisioningService $provisioning): JsonResponse
    {
        $validated = $request->validated();
        $data = [
            'tenant' => $validated['tenant'],
            'pharmacy' => $validated['pharmacy'],
            'owner' => $validated['owner'],
            'plan' => $validated['plan'],
            'mode' => $validated['billing_mode'],
            'demo_request_id' => $validated['demo_request_id'] ?? null,
        ];
        $tenant = $provisioning->provision($data);

        return (new TenantResource($tenant->loadCount(['pharmacies', 'users'])))->response()->setStatusCode(201);
    }

    public function show(Tenant $tenant): TenantResource
    {
        return new TenantResource($tenant->loadCount(['pharmacies', 'users']));
    }

    public function update(UpdateTenantRequest $request, Tenant $tenant): TenantResource
    {
        $tenant->update($request->validated());

        return new TenantResource($tenant->loadCount(['pharmacies', 'users']));
    }

    public function suspend(Tenant $tenant): TenantResource
    {
        return new TenantResource($this->lifecycle->suspend($tenant)->loadCount(['pharmacies', 'users']));
    }

    public function reactivate(Tenant $tenant): TenantResource
    {
        return new TenantResource($this->lifecycle->reactivate($tenant)->loadCount(['pharmacies', 'users']));
    }

    public function cancel(Tenant $tenant): TenantResource
    {
        return new TenantResource($this->lifecycle->cancel($tenant)->loadCount(['pharmacies', 'users']));
    }
}
