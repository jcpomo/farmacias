<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\GeocodeRequest;
use App\Services\Geocoding\GeocodeSearch;
use Illuminate\Http\JsonResponse;

class GeocodeController extends Controller
{
    public function __invoke(GeocodeRequest $request, GeocodeSearch $search): JsonResponse
    {
        return response()->json(['data' => $search->search($request->term())]);
    }
}
