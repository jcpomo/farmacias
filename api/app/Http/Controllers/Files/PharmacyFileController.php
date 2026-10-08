<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Files\Concerns\HandlesOwnerDocuments;
use App\Http\Requests\Files\StoreFileRequest;
use App\Models\Pharmacy;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

class PharmacyFileController extends Controller
{
    use HandlesOwnerDocuments;

    public function index(Pharmacy $pharmacy): JsonResponse
    {
        return $this->listDocuments($pharmacy);
    }

    public function store(StoreFileRequest $request, Pharmacy $pharmacy, FileStorage $storage): JsonResponse
    {
        return $this->storeDocument($request, $pharmacy, $storage);
    }
}
