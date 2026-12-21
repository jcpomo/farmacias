<?php

declare(strict_types=1);

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\UpdateErrorReportRequest;
use App\Http\Resources\Platform\ErrorReportListResource;
use App\Http\Resources\Platform\ErrorReportResource;
use App\Models\ErrorReport;
use App\Support\Api\ApiResponse;
use App\Support\Api\ListQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Panel «Errores» del Super-administrador (hito 8, §3.4): listado, ficha y resolver/reabrir.
 */
class ErrorReportController extends Controller
{
    public const STATUSES = ['open', 'resolved'];

    public function index(Request $request): JsonResponse
    {
        $status = ListQuery::filter($request, 'status');
        $source = ListQuery::filter($request, 'source');
        $search = ListQuery::stringParam($request, 'search');

        $errors = [];
        if ($status !== null && ! in_array($status, self::STATUSES, true)) {
            $errors['filter.status'] = ['El estado no es válido.'];
        }
        if ($source !== null && ! in_array($source, ErrorReport::SOURCES, true)) {
            $errors['filter.source'] = ['El origen no es válido.'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $query = ErrorReport::query()
            ->when($status === 'open', fn (Builder $q) => $q->whereNull('resolved_at'))
            ->when($status === 'resolved', fn (Builder $q) => $q->whereNotNull('resolved_at'))
            ->when($source !== null, fn (Builder $q) => $q->where('source', $source))
            ->when($search !== null, function (Builder $q) use ($search): void {
                $term = ListQuery::like((string) $search);
                $q->where(fn (Builder $w) => $w->where('message', 'like', $term)->orWhere('exception_class', 'like', $term));
            });

        ListQuery::applySort($query, $request, ['last_seen_at', 'first_seen_at', 'occurrences'], '-last_seen_at');
        $query->orderByDesc('id');

        return ApiResponse::paginated($query->paginate(ListQuery::perPage($request)), ErrorReportListResource::class);
    }

    public function show(ErrorReport $errorReport): ErrorReportResource
    {
        return new ErrorReportResource($errorReport);
    }

    /** Resolver pone `resolved_at` (si ya lo estaba, conserva la fecha); reabrir lo vacía. */
    public function update(UpdateErrorReportRequest $request, ErrorReport $errorReport): ErrorReportResource
    {
        $errorReport->resolved_at = $request->boolean('resolved') ? ($errorReport->resolved_at ?? Carbon::now()) : null;
        $errorReport->save();

        return new ErrorReportResource($errorReport);
    }
}
