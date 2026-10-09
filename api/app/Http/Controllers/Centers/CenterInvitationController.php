<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Enums\CenterInvitationStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Centers\StoreCenterInvitationRequest;
use App\Http\Resources\CenterInvitationResource;
use App\Models\Center;
use App\Models\CenterInvitation;
use App\Models\User;
use App\Services\Centers\CenterInvitationService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CenterInvitationController extends Controller
{
    public function __construct(private readonly CenterInvitationService $invitations) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $status = CenterInvitationStatus::tryFrom(ListQuery::filter($request, 'status') ?? '');
        $query = CenterInvitation::query()->visibleTo($actor)->with(['creator', 'center' => $this->visibleCenter($actor)]);

        if ($status !== null) {
            $query->withStatus($status);
        }

        ListQuery::applySort($query, $request, ['created_at', 'expires_at'], '-created_at');
        $page = $query->paginate(ListQuery::perPage($request));
        CenterInvitation::hydratePharmacies($page->getCollection(), $actor);

        return ApiResponse::paginated($page, CenterInvitationResource::class);
    }

    public function store(StoreCenterInvitationRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        [$invitation, $token] = $this->invitations->create($request->pharmacyIds(), $request->invitationEmail(), $actor);

        return $this->withUrl($invitation, $token, $actor)->response()->setStatusCode(201);
    }

    public function destroy(CenterInvitation $centerInvitation): Response
    {
        $this->invitations->revoke($centerInvitation);

        return response()->noContent();
    }

    public function resend(Request $request, CenterInvitation $centerInvitation): CenterInvitationResource
    {
        [$invitation, $token] = $this->invitations->resend($centerInvitation);

        return $this->withUrl($invitation, $token, $this->actor($request));
    }

    private function withUrl(CenterInvitation $invitation, string $token, User $actor): CenterInvitationResource
    {
        // El centro creado solo se enseña a quien lo ve (Center::visibleTo); si no, `center` es null.
        $invitation->load(['creator', 'center' => $this->visibleCenter($actor)]);
        CenterInvitation::hydratePharmacies([$invitation], $actor);

        return (new CenterInvitationResource($invitation))->withUrl($this->invitations->url($token));
    }

    /**
     * @return \Closure(Relation<*, *, *>): mixed
     */
    private function visibleCenter(User $actor): \Closure
    {
        return fn (Relation $center) => $center->whereIn('centers.id', Center::query()->visibleTo($actor)->select('centers.id'));
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
