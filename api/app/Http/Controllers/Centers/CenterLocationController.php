<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\UpdateCenterLocationRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\CenterService;

class CenterLocationController extends Controller
{
    public function __construct(private readonly CenterService $centers) {}

    public function update(UpdateCenterLocationRequest $request, Center $center): CenterResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $this->centers->updateLocation($center, $request->coordinate('latitude'), $request->coordinate('longitude'));

        return CenterResource::detail($center, $actor);
    }
}
