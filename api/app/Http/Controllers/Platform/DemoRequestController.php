<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Enums\DemoRequestStatus;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\UpdateDemoRequestRequest;
use App\Http\Resources\Platform\DemoRequestResource;
use App\Models\DemoRequest;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DemoRequestController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $status = ListQuery::stringParam($request, 'status');
        $search = ListQuery::stringParam($request, 'search');
        $query = DemoRequest::query()
            ->when($status !== null, fn (Builder $q) => $q->where('status', $status))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like($search);
                $q->where(fn (Builder $w) => $w->where('pharmacy_name', 'like', $term)->orWhere('contact_name', 'like', $term)->orWhere('email', 'like', $term));
            });

        ListQuery::applySort($query, $request, ['created_at', 'pharmacy_name', 'status'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), DemoRequestResource::class);
    }

    public function show(DemoRequest $demoRequest): DemoRequestResource
    {
        return new DemoRequestResource($demoRequest);
    }

    public function update(UpdateDemoRequestRequest $request, DemoRequest $demoRequest): DemoRequestResource
    {
        if ($demoRequest->status === DemoRequestStatus::Converted && $request->has('status')) {
            throw ApiException::invalidTransition('Una solicitud convertida en cliente no puede cambiar de estado.');
        }

        $demoRequest->fill($request->safe()->only('internal_notes'));
        if ($request->has('status')) {
            $demoRequest->status = DemoRequestStatus::from($request->string('status')->toString());
        }
        $demoRequest->save();

        return new DemoRequestResource($demoRequest);
    }
}
