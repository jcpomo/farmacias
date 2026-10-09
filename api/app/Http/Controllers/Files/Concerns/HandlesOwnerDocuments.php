<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files\Concerns;

use App\Http\Requests\Files\StoreFileRequest;
use App\Http\Resources\FileResource;
use App\Models\Center;
use App\Models\File;
use App\Models\Pharmacy;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

/**
 * Listado y subida de documentos (categoría documento) de una ficha dueña con archivos.
 */
trait HandlesOwnerDocuments
{
    protected function listDocuments(Pharmacy|User|Center $owner): JsonResponse
    {
        $files = $owner->files()
            ->where('category', File::CATEGORY_DOCUMENT)
            ->with('uploader')
            ->latest()
            ->orderByDesc('id')
            ->get();

        return response()->json(['data' => FileResource::collection($files)->resolve()]);
    }

    protected function storeDocument(StoreFileRequest $request, Pharmacy|User|Center $owner, FileStorage $storage): JsonResponse
    {
        $uploader = $request->user();
        assert($uploader instanceof User);

        $file = $storage->store($owner, $request->upload(), File::CATEGORY_DOCUMENT, $uploader);

        return (new FileResource($file->load('uploader')))->response()->setStatusCode(201);
    }
}
