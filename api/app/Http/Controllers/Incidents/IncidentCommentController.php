<?php

declare(strict_types=1);

namespace App\Http\Controllers\Incidents;

use App\Http\Controllers\Controller;
use App\Http\Requests\Incidents\StoreIncidentCommentRequest;
use App\Http\Requests\Incidents\UpdateIncidentCommentRequest;
use App\Http\Resources\IncidentResource;
use App\Models\Incident;
use App\Models\IncidentComment;
use App\Models\User;
use App\Services\Incidents\IncidentComments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class IncidentCommentController extends Controller
{
    public function __construct(private readonly IncidentComments $comments) {}

    public function store(StoreIncidentCommentRequest $request, Incident $incident): JsonResponse
    {
        $updated = $this->comments->add($incident, $request->body(), $request->uploads(), $this->actor($request));

        return IncidentResource::detail($updated)->response()->setStatusCode(201);
    }

    public function update(UpdateIncidentCommentRequest $request, Incident $incident, IncidentComment $comment): IncidentResource
    {
        return IncidentResource::detail($this->comments->edit($incident, $comment, $request->body(), $this->actor($request)));
    }

    public function destroy(Request $request, Incident $incident, IncidentComment $comment): Response
    {
        $this->comments->delete($incident, $comment, $this->actor($request));

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
