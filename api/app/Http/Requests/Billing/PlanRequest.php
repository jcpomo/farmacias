<?php

declare(strict_types=1);

namespace App\Http\Requests\Billing;

use App\Support\Billing\PlanQuantities;

class PlanRequest extends ManageBillingRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return PlanQuantities::rules();
    }

    public function plan(): PlanQuantities
    {
        return PlanQuantities::fromArray($this->validated());
    }
}
