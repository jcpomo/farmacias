<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\ResolveIncidentRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\User;
use App\Services\Incidents\IncidentWorkflow;
use Illuminate\Http\Request;

/**
 * Cambios de estado. Cada uno responde 200 con la ficha actualizada.
 */
class IncidentActionController extends Controller
{
    public function __construct(private readonly IncidentWorkflow $workflow) {}

    public function start(Request $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->workflow->start($incident, $this->actor($request)));
    }

    public function resolve(ResolveIncidentRequest $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->workflow->resolve($incident, $this->actor($request), $request->notes()));
    }

    public function reopen(Request $request, Incident $incident): IncidentResource
    {
        return IncidentResource::detail($this->workflow->reopen($incident, $this->actor($request)));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
