<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Requests\Files\StoreFileRequest;
use App\Http\Resources\FileResource;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

class PharmacyFileController extends Controller
{
    public function index(Pharmacy $pharmacy): JsonResponse
    {
        $files = $pharmacy->files()
            ->where('category', File::CATEGORY_DOCUMENT)
            ->with('uploader')
            ->latest()
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => FileResource::collection($files)->resolve()]);
    }

    public function store(StoreFileRequest $request, Pharmacy $pharmacy, FileStorage $storage): JsonResponse
    {
        $uploader = $request->user();
        assert($uploader instanceof User);

        $file = $storage->store($pharmacy, $request->upload(), File::CATEGORY_DOCUMENT, $uploader);

        return (new FileResource($file->load('uploader')))->response()->setStatusCode(201);
    }
}
