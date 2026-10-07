<?php

declare(strict_types=1);

namespace App\Http\Requests\Platform;

use App\Support\Billing\PlanQuantities;
use Illuminate\Foundation\Http\FormRequest;

class PlanLimitsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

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
