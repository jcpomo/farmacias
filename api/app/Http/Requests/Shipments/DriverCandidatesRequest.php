<?php

declare(strict_types=1);

namespace App\Http\Requests\Shipments;

use App\Models\Pharmacy;
use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;

class DriverCandidatesRequest extends FormRequest
{
    /**
     * La ruta ya autoriza con `can:`.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $actor = $this->user();
        assert($actor instanceof User);

        return [
            'pharmacy_id' => ['bail', 'required', 'integer', new TenantExists(Pharmacy::class), new VisibleTo(Pharmacy::class, $actor)],
        ];
    }

    public function pharmacyId(): int
    {
        return (int) $this->validated('pharmacy_id');
    }
}
