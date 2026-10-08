<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Models\File;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class FileController extends Controller
{
    public function __construct(private readonly FileStorage $storage) {}

    public function url(File $file): JsonResponse
    {
        return response()->json(['data' => $this->storage->temporaryUrl($file)]);
    }

    public function destroy(File $file): Response
    {
        $this->storage->delete($file);

        return response()->noContent();
    }
}
