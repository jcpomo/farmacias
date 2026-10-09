<?php

declare(strict_types=1);

namespace App\Http\Controllers\Centers;

use App\Http\Controllers\Controller;
use App\Support\Centers\CenterOptions;
use Illuminate\Http\JsonResponse;

class CenterOptionsController extends Controller
{
    /**
     * Catálogo {lista: [{value, label}]} de config/gesfar/center_options.php.
     */
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => CenterOptions::forApi()]);
    }
}
