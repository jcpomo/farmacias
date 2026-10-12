<?php

declare(strict_types=1);

namespace App\Http\Requests\Notifications;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /me/notification-preferences (hito 6A, §4.2; hito 6B, §5). Solo el Titular recibe avisos de facturación y solo
 * quien tiene incidents.view, de incidencias: a los demás se les ignora ese grupo sin validarlo.
 */
class UpdateNotificationPreferencesRequest extends FormRequest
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
        return [
            'shipments' => ['required', 'boolean'],
            'billing' => $this->actor()->isOwner() ? ['sometimes', 'boolean'] : ['exclude'],
            'incidents' => $this->actor()->checkPermissionTo('incidents.view') ? ['sometimes', 'boolean'] : ['exclude'],
        ];
    }

    /**
     * @return array{shipments: bool, billing?: bool, incidents?: bool}
     */
    public function changes(): array
    {
        $changes = ['shipments' => $this->boolean('shipments')];

        $validated = (array) $this->validated();

        foreach (['billing', 'incidents'] as $group) {
            if (array_key_exists($group, $validated)) {
                $changes[$group] = $this->boolean($group);
            }
        }

        return $changes;
    }

    private function actor(): User
    {
        $user = $this->user();
        assert($user instanceof User);

        return $user;
    }
}
