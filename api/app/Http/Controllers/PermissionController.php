<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\Permissions\PermissionCatalog;
use Illuminate\Http\JsonResponse;

class PermissionController extends Controller
{
    public function __invoke(PermissionCatalog $catalog): JsonResponse
    {
        return response()->json(['data' => $catalog->forApi()]);
    }
}
