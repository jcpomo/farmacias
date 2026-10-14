<?php

declare(strict_types=1);

namespace App\Http\Requests\Centers;

use App\Models\Center;
use App\Rules\ValidCaptcha;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;

/**
 * Cuerpo del flujo público (spec §3.5 y regla 22 del anexo): las mismas reglas que el alta interna, sin los campos
 * que fija la invitación y con el consentimiento obligatorio. Se valida dentro del cliente de la invitación.
 */
final class SubmitCenterInvitationRequest extends FormRequest
{
    private const CONSENT_MESSAGE = 'Debes aceptar la política de privacidad para enviar la ficha.';

    /**
     * La autorización es el propio token (ResolveCenterInvitation).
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
        // Las reglas del alta interna (4A) sobre el cuerpo completo, sin `status` (lo fija la invitación). `forCreate`
        // no incluye `pharmacy_ids`: si el centro los envía, no se validan ni llegan a validated().
        return [
            ...Arr::except(CenterRules::forCreate($this->all()), ['status']),
            'consentimiento' => ['required', 'accepted'],
            ...ValidCaptcha::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            ...ValidCaptcha::messages(),
            'consentimiento.required' => self::CONSENT_MESSAGE,
            'consentimiento.accepted' => self::CONSENT_MESSAGE,
        ];
    }

    /**
     * @return list<ValidCaptcha>
     */
    public function after(): array
    {
        return [new ValidCaptcha($this->input(ValidCaptcha::FIELD), $this->ip())];
    }

    /**
     * Columnas listas para CenterService::create(): sin `status` validado, normalizeAll() lo deja en null y aquí se
     * fija en pendiente. `consentimiento` se fija en true: `accepted` admite también `yes`, `on` o `true`, que
     * normalize() (solo true, 1 y '1') guardaría como false.
     *
     * @return array<string, mixed>
     */
    public function centerAttributes(): array
    {
        return [...CenterRules::normalizeAll($this->validated()), 'status' => Center::STATUS_PENDING, 'consentimiento' => true];
    }
}
