<?php

declare(strict_types=1);

namespace App\Rules;

use App\Contracts\CaptchaVerifier;
use App\Exceptions\ApiException;
use App\Services\Captcha\CaptchaUnavailable;
use App\Support\Api\ErrorCode;
use App\Support\Http\ClientIp;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;

/**
 * Comprobación de Turnstile (hito 7, §4.2) al principio de las FormRequest públicas (prepareForValidation), antes que
 * el resto de reglas: sin CAPTCHA resuelto no se revela nada más (p. ej. si un email ya existe). Falta, forma inválida
 * o token rechazado → 422 solo con `captcha_token`; Cloudflare caído → 503 CAPTCHA_UNAVAILABLE.
 */
final class ValidCaptcha
{
    public const FIELD = 'captcha_token';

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

    public static function enforce(FormRequest $request): void
    {
        $token = $request->input(self::FIELD);

        if (! is_string($token) || trim($token) === '' || mb_strlen($token) > 2048) {
            throw ValidationException::withMessages([self::FIELD => self::messages()[self::FIELD.'.required']]);
        }

        try {
            $valid = app(CaptchaVerifier::class)->verify($token, ClientIp::for($request));
        } catch (CaptchaUnavailable $e) {
            report($e);

            throw new ApiException(ErrorCode::CaptchaUnavailable, 'No se ha podido comprobar que no eres un robot. Inténtalo de nuevo en unos minutos.', 503);
        }

        if (! $valid) {
            throw ValidationException::withMessages([self::FIELD => 'La comprobación de seguridad ha caducado o no es válida. Vuelve a intentarlo.']);
        }
    }
}
