<?php

declare(strict_types=1);

namespace App\Http\Controllers\Notifications;

use App\Http\Controllers\Controller;
use App\Http\Resources\NotificationResource;
use App\Models\User;
use App\Services\Notifications\NotificationInbox;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Campana del usuario autenticado (hito 6A, §4.2). Sin Policy: todo se consulta sobre sus propios avisos.
 */
class NotificationController extends Controller
{
    public function __construct(private readonly NotificationInbox $inbox) {}

    public function index(Request $request): JsonResponse
    {
        $query = $this->inbox->forUser($this->actor($request))->orderByDesc('created_at')->orderByDesc('id');

        if (ListQuery::filter($request, 'unread') === 'true') {
            $query->whereNull('read_at');
        }

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), NotificationResource::class);
    }

    public function unreadCount(Request $request): JsonResponse
    {
        return response()->json(['data' => ['count' => $this->inbox->unreadCount($this->actor($request))]]);
    }

    public function read(Request $request, string $notification): NotificationResource
    {
        return new NotificationResource($this->inbox->markAsRead($this->actor($request), $notification));
    }

    public function readAll(Request $request): JsonResponse
    {
        return response()->json(['data' => ['updated' => $this->inbox->markAllAsRead($this->actor($request))]]);
    }

    public function destroy(Request $request, string $notification): Response
    {
        $this->inbox->delete($this->actor($request), $notification);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
