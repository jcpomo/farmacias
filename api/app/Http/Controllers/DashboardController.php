<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\DashboardRequest;
use App\Services\Dashboard\DashboardSummary;
use Illuminate\Http\JsonResponse;

/**
 * Panel de inicio (hito 6C, §4): valida el filtro de farmacia y responde con lo que calcula DashboardSummary.
 */
class DashboardController extends Controller
{
    public function __invoke(DashboardRequest $request, DashboardSummary $summary): JsonResponse
    {
        return response()->json(['data' => $summary->for($request->actor(), $request->pharmacy())]);
    }
}
