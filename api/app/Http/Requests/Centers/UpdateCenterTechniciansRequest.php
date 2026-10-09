<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\User;
use App\Rules\TenantExists;
use App\Rules\VisibleTo;
use Illuminate\Foundation\Http\FormRequest;

class UpdateCenterTechniciansRequest extends FormRequest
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
            'user_ids' => ['present', 'list'],
            'user_ids.*' => ['bail', 'integer', 'distinct', new TenantExists(User::class), new VisibleTo(User::class, $actor)],
        ];
    }

    /**
     * @return list<int>
     */
    public function userIds(): array
    {
        return array_values(array_map('intval', (array) $this->validated('user_ids')));
    }
}
