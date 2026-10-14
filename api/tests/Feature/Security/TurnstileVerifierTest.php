<?php

declare(strict_types=1);

use App\Services\Captcha\CaptchaUnavailable;
use App\Services\Captcha\TurnstileVerifier;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;

beforeEach(fn () => config(['services.turnstile.secret_key' => 'secreto-turnstile']));

it('envía secreto, token e IP por formulario a siteverify y devuelve success', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);

    expect((new TurnstileVerifier)->verify('tok', '83.45.10.2'))->toBeTrue();

    Http::assertSent(fn (HttpRequest $request): bool => $request->url() === 'https://challenges.cloudflare.com/turnstile/v0/siteverify'
        && $request->isForm()
        && $request['secret'] === 'secreto-turnstile'
        && $request['response'] === 'tok'
        && $request['remoteip'] === '83.45.10.2');
});

it('un token rechazado devuelve false', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => false, 'error-codes' => ['timeout-or-duplicate']])]);

    expect((new TurnstileVerifier)->verify('tok', null))->toBeFalse();
});

it('un 5xx de Cloudflare lanza CaptchaUnavailable', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::response('caído', 502)]);

    expect(fn () => (new TurnstileVerifier)->verify('tok', null))->toThrow(CaptchaUnavailable::class);
});

it('sin conexión lanza CaptchaUnavailable', function () {
    Http::fake(['challenges.cloudflare.com/*' => Http::failedConnection()]);

    expect(fn () => (new TurnstileVerifier)->verify('tok', null))->toThrow(CaptchaUnavailable::class);
});

it('sin secreto en local o en pruebas acepta sin llamar a Cloudflare', function () {
    config(['services.turnstile.secret_key' => null]);
    Http::fake();

    expect((new TurnstileVerifier)->verify('tok', null))->toBeTrue();

    Http::assertNothingSent();
});

it('sin secreto fuera de local y pruebas falla cerrado sin llamar a Cloudflare', function () {
    app()->detectEnvironment(fn () => 'production');
    config(['services.turnstile.secret_key' => null]);
    Http::fake();

    expect(fn () => (new TurnstileVerifier)->verify('tok', null))->toThrow(CaptchaUnavailable::class);

    Http::assertNothingSent();
});
