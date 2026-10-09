<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\UpdateCenterTechniciansRequest;
use App\Http\Resources\CenterResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Centers\TechnicianAssignments;

class CenterTechnicianController extends Controller
{
    public function __construct(private readonly TechnicianAssignments $assignments) {}

    public function update(UpdateCenterTechniciansRequest $request, Center $center): CenterResource
    {
        $actor = $request->user();
        assert($actor instanceof User);

        $this->assignments->syncForCenter($center, $request->userIds(), $actor);

        return CenterResource::detail($center, $actor);
    }
}
