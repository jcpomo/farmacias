<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

class AccountController extends Controller
{
    public function __invoke(TenantContext $context): JsonResponse
    {
        $tenant = $context->tenant();

        return response()->json(['data' => [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'cif' => $tenant->cif,
            'contact_email' => $tenant->contact_email,
            'contact_phone' => $tenant->contact_phone,
            'status' => $tenant->status->value,
        ]]);
    }
}
