<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\Roles\SaveRoleRequest;
use App\Http\Resources\RoleResource;
use App\Models\Role;
use App\Services\Roles\RoleService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class RoleController extends Controller
{
    public function __construct(private readonly RoleService $roles) {}

    public function index(): JsonResponse
    {
        $roles = Role::query()->inCurrentTenant()
            ->withCount('users')
            ->with('permissions')
            ->orderByDesc('is_protected')
            ->orderBy('name')
            ->get();

        return response()->json(['data' => RoleResource::collection($roles)->resolve()]);
    }

    public function store(SaveRoleRequest $request): JsonResponse
    {
        $role = $this->roles->create((string) $request->validated('name'), $request->permissionNames());

        return (new RoleResource($this->present($role)))->response()->setStatusCode(201);
    }

    public function show(Role $role): RoleResource
    {
        return new RoleResource($this->present($role));
    }

    public function update(SaveRoleRequest $request, Role $role): RoleResource
    {
        $role = $this->roles->update($role, (string) $request->validated('name'), $request->permissionNames());

        return new RoleResource($this->present($role));
    }

    public function destroy(Role $role): Response
    {
        $this->roles->delete($role);

        return response()->noContent();
    }

    private function present(Role $role): Role
    {
        return $role->loadCount('users')->load('permissions');
    }
}
