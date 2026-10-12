<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\MentionCandidatesRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Center;
use App\Models\User;
use App\Services\Incidents\IncidentAudience;
use Illuminate\Http\JsonResponse;

/**
 * Candidatos a mención del editor (hito 6B, §4.1): {id, name}, sin emails, así que no exige users.view.
 */
class MentionCandidatesController extends Controller
{
    public function __invoke(MentionCandidatesRequest $request, IncidentAudience $audience): JsonResponse
    {
        $center = Center::query()->findOrFail($request->centerId());
        $users = $audience->mentionCandidates($center, $request->search());

        return response()->json(['data' => $users->map(fn (User $user): ?array => IncidentResource::person($user))->values()->all()]);
    }
}
