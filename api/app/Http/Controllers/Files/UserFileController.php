<?php

declare(strict_types=1);

namespace App\Http\Controllers\Files;

use App\Http\Controllers\Controller;
use App\Http\Controllers\Files\Concerns\HandlesOwnerDocuments;
use App\Http\Requests\Files\StoreFileRequest;
use App\Models\User;
use App\Services\Files\FileStorage;
use Illuminate\Http\JsonResponse;

class UserFileController extends Controller
{
    use HandlesOwnerDocuments;

    public function index(User $user): JsonResponse
    {
        return $this->listDocuments($user);
    }

    public function store(StoreFileRequest $request, User $user, FileStorage $storage): JsonResponse
    {
        return $this->storeDocument($request, $user, $storage);
    }
}
