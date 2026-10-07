<?php

declare(strict_types=1);

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Billing\ManageBillingRequest;
use App\Services\Billing\BillingSummary;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;

class BillingController extends Controller
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly BillingSummary $summary,
    ) {}

    public function show(ManageBillingRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->summary->for($this->context->tenant())]);
    }
}
