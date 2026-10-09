<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Users\SaveUserRequest;
use App\Http\Resources\UserResource;
use App\Models\Center;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Users\UserService;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use App\Support\Permissions\BaseRole;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class UserController extends Controller
{
    public function __construct(private readonly UserService $users) {}

    public function index(Request $request): JsonResponse
    {
        $actor = $this->actor($request);
        $visiblePharmacies = $this->visiblePharmacyIds($actor);
        $search = ListQuery::stringParam($request, 'search');
        $role = ListQuery::filter($request, 'role');
        $pharmacy = ListQuery::filter($request, 'pharmacy');
        $active = ListQuery::filter($request, 'active');
        $assignedOnly = ListQuery::filter($request, 'centers_assigned_only');

        $query = User::query()->visibleTo($actor)->with($this->relations($visiblePharmacies, $actor))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like($search);
                $q->where(fn (Builder $w) => $w->where('name', 'like', $term)->orWhere('last_name', 'like', $term)->orWhere('email', 'like', $term));
            })
            ->when($role !== null, fn (Builder $q) => $q->whereHas('roles', fn (Builder $r) => $r->where('roles.name', $role)))
            // La farmacia del filtro también tiene que ser visible: si no, el filtro revelaría quién está en ella.
            ->when($pharmacy !== null, fn (Builder $q) => $q->whereHas('pharmacies', fn (Builder $p) => $p
                ->where('pharmacies.id', (int) $pharmacy)
                ->whereIn('pharmacies.id', $visiblePharmacies)))
            ->when(in_array($active, ['true', '1', 'false', '0'], true), fn (Builder $q) => $q->where('active', in_array($active, ['true', '1'], true)))
            // Candidatos a técnico: rol con centers.view_assigned_only, salvo el Titular (tiene todos los permisos).
            ->when(in_array($assignedOnly, ['true', '1'], true), fn (Builder $q) => $q->whereHas('roles', fn (Builder $r) => $r
                ->where('roles.name', '!=', BaseRole::OWNER)
                ->whereHas('permissions', fn (Builder $p) => $p->where('permissions.name', 'centers.view_assigned_only'))));

        ListQuery::applySort($query, $request, ['name', 'email', 'created_at', 'last_login_at'], '-created_at');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), UserResource::class);
    }

    public function store(SaveUserRequest $request): JsonResponse
    {
        $actor = $this->actor($request);
        $user = $this->users->create($request->validated(), $request->pharmacyIds(), $actor, $request->centerIds());

        return $this->resource($user, $actor)->response()->setStatusCode(201);
    }

    public function show(Request $request, User $user): UserResource
    {
        return $this->resource($user, $this->actor($request));
    }

    public function update(SaveUserRequest $request, User $user): UserResource
    {
        $actor = $this->actor($request);

        return $this->resource(
            $this->users->update($user, $request->validated(), $request->pharmacyIds(), $actor, $request->centerIds()),
            $actor,
        );
    }

    public function destroy(Request $request, User $user): Response
    {
        $this->users->delete($user, $this->actor($request));

        return response()->noContent();
    }

    public function activate(Request $request, User $user): UserResource
    {
        return $this->resource($this->users->activate($user), $this->actor($request));
    }

    public function deactivate(Request $request, User $user): UserResource
    {
        $actor = $this->actor($request);

        return $this->resource($this->users->deactivate($user, $actor), $actor);
    }

    public function resendInvite(User $user): JsonResponse
    {
        $this->users->resendInvite($user);

        return response()->json(['data' => ['message' => 'Invitación enviada.']]);
    }

    private function resource(User $user, User $actor): UserResource
    {
        return new UserResource($user->load($this->relations($this->visiblePharmacyIds($actor), $actor)));
    }

    /**
     * @param  list<int>  $visiblePharmacies
     * @return array<int|string, mixed>
     */
    private function relations(array $visiblePharmacies, User $actor): array
    {
        return [
            'roles',
            'avatar',
            // Solo las farmacias que ve quien consulta.
            'pharmacies' => fn (BelongsToMany $q) => $q->whereIn('pharmacies.id', $visiblePharmacies)->orderBy('pharmacies.name'),
            // Centros asignados como técnico: solo los que ve quien consulta, y ninguno sin centers.view.
            'centers' => fn ($q) => $q
                ->whereIn('centers.id', $actor->checkPermissionTo('centers.view') ? Center::query()->visibleTo($actor)->select('centers.id') : [])
                ->orderBy('centers.nombre_centro'),
        ];
    }

    /**
     * @return list<int>
     */
    private function visiblePharmacyIds(User $actor): array
    {
        return Pharmacy::query()->visibleTo($actor)->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
