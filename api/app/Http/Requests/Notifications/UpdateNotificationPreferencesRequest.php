<?php

declare(strict_types=1);

namespace App\Http\Requests\Notifications;

use App\Models\User;
use Illuminate\Foundation\Http\FormRequest;

/**
 * PUT /me/notification-preferences (hito 6A, §4.2). Solo el Titular recibe avisos de facturación: a los demás se les
 * ignora `billing` sin validarlo.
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
        ];
    }

    /**
     * @return array{shipments: bool, billing?: bool}
     */
    public function changes(): array
    {
        $changes = ['shipments' => $this->boolean('shipments')];

        if (array_key_exists('billing', (array) $this->validated())) {
            $changes['billing'] = $this->boolean('billing');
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
