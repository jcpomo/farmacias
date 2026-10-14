<?php

declare(strict_types=1);

namespace App\Rules;

use App\Contracts\CaptchaVerifier;
use App\Exceptions\ApiException;
use App\Services\Captcha\CaptchaUnavailable;
use App\Support\Api\ErrorCode;
use Illuminate\Contracts\Validation\Validator;

/**
 * Comprobación de Turnstile (hito 7, §4.2) en el after() de las FormRequest públicas. Solo consulta a Cloudflare si el
 * resto del formulario es válido: el token es de un solo uso y no se gasta en un envío que iba a fallar igualmente.
 * Cloudflare caído → 503 CAPTCHA_UNAVAILABLE; token rechazado → 422 en captcha_token.
 */
final class ValidCaptcha
{
    public const FIELD = 'captcha_token';

    public function __construct(
        private readonly mixed $token,
        private readonly ?string $ip,
    ) {}

    /**
     * @return array<string, list<string>>
     */
    public static function rules(): array
    {
        return [self::FIELD => ['required', 'string', 'max:2048']];
    }

    /**
     * @return array<string, string>
     */
    public static function messages(): array
    {
        return [self::FIELD.'.required' => 'Completa la comprobación de seguridad.'];
    }

    public function __invoke(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || ! is_string($this->token)) {
            return;
        }

        try {
            $valid = app(CaptchaVerifier::class)->verify($this->token, $this->ip);
        } catch (CaptchaUnavailable $e) {
            report($e);

            throw new ApiException(ErrorCode::CaptchaUnavailable, 'No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.', 503);
        }

        if (! $valid) {
            $validator->errors()->add(self::FIELD, 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.');
        }
    }
}
