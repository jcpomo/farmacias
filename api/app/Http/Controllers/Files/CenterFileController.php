<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Files\Concerns\HandlesOwnerDocuments;
use App\Http\Requests\Files\StoreFileRequest;
use App\Models\Center;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

class CenterFileController extends Controller
{
    use HandlesOwnerDocuments;

    public function index(Center $center): JsonResponse
    {
        return $this->listDocuments($center);
    }

    public function store(StoreFileRequest $request, Center $center, FileStorage $storage): JsonResponse
    {
        return $this->storeDocument($request, $center, $storage);
    }
}
