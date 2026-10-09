<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

final class StoreCenterInvitationRequest extends FormRequest
{
    /**
     * La autorización la declara la ruta (`can:create`).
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
            // Las mismas reglas que las farmacias del centro (4A): al menos una, del cliente, visibles para quien
            // invita (spec §3.5) y sin repetir.
            ...CenterRules::pharmacyIds($actor),
            'email' => ['nullable', 'string', 'email', 'max:255'],
        ];
    }

    /**
     * @return list<int>
     */
    public function pharmacyIds(): array
    {
        /** @var list<int|string> $ids */
        $ids = $this->validated('pharmacy_ids');

        return array_values(array_unique(array_map('intval', $ids)));
    }

    public function invitationEmail(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) && $email !== '' ? mb_strtolower($email) : null;
    }
}
