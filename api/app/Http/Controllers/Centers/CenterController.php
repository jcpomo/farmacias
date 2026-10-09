<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\StoreCenterRequest;
use App\Http\Requests\Centers\UpdateCenterStepRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\CenterService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CenterController extends Controller
{
    public function __construct(private readonly CenterService $centers) {}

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

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
