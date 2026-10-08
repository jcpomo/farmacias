<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Api\ApiErrorRenderer;
use App\Support\Api\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\Access\Response as AuthResponse;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('api')->prefix('api/_test')->group(function () {
        Route::get('/api-exception', fn () => throw new ApiException(ErrorCode::LastOwner, 'Debe quedar al menos un Titular.', 409));
        Route::get('/api-exception-errors', fn () => throw new ApiException(ErrorCode::ResourceInUse, 'En uso.', 409, ['user_id' => 5, 'name' => 'Ana']));
        Route::post('/validation', fn (Request $request) => $request->validate(['name' => 'required']));
        Route::get('/model', fn () => User::query()->findOrFail(999999));
        Route::get('/forbidden', fn () => throw new AuthorizationException);
        Route::get('/auth', fn () => throw new AuthenticationException);
        Route::get('/boom', fn () => throw new RuntimeException('secreto interno'));
        Route::get('/abort-403', fn () => abort(403, 'Forbidden internal'));
        Route::get('/abort-401', fn () => abort(401));
        Route::get('/abort-404', fn () => abort(404, 'Internal not found text'));
        Route::get('/abort-418', fn () => abort(418, 'I am a teapot'));
        Route::get('/deny-as-not-found', function () {
            Gate::define('test-hidden', fn (?User $user = null) => AuthResponse::denyAsNotFound());
            Gate::authorize('test-hidden');
        });
        Route::get('/deny-with-message', function () {
            Gate::define('test-explained', fn (?User $user = null) => AuthResponse::deny('Solo un Titular puede hacerlo.', ErrorCode::Forbidden->value));
            Gate::authorize('test-explained');
        });
        Route::get('/deny-english', function () {
            Gate::define('test-english', fn (?User $user = null) => AuthResponse::deny('Internal reason'));
            Gate::authorize('test-english');
        });
        Route::get('/get-only', fn () => response()->json(['data' => true]));
        Route::get('/throttled', fn () => response()->json(['data' => true]))->middleware('throttle:1,1');
        Route::get('/http-response', fn () => throw new HttpResponseException(response()->json(['data' => 'personalizada'], 202)));
    });
});

it('renderiza ApiException con su código y estado', function () {
    $this->getJson('/api/_test/api-exception')
        ->assertStatus(409)
        ->assertExactJson(['message' => 'Debe quedar al menos un Titular.', 'code' => 'LAST_OWNER']);
});

it('renderiza la validación con errors por campo', function () {
    $this->postJson('/api/_test/validation', [])
        ->assertStatus(422)
        ->assertJsonPath('code', 'VALIDATION_FAILED')
        ->assertJsonPath('message', 'Los datos enviados no son válidos.')
        ->assertJsonStructure(['message', 'code', 'errors' => ['name']]);
});

it('renderiza modelo no encontrado y ruta inexistente como NOT_FOUND', function () {
    $this->getJson('/api/_test/model')->assertStatus(404)
        ->assertExactJson(['message' => 'Recurso no encontrado.', 'code' => 'NOT_FOUND']);
    $this->getJson('/api/no-existe')->assertStatus(404)->assertJsonPath('code', 'NOT_FOUND');
});

it('renderiza falta de permiso como FORBIDDEN', function () {
    $this->getJson('/api/_test/forbidden')->assertStatus(403)
        ->assertExactJson(['message' => 'No tienes permiso para realizar esta acción.', 'code' => 'FORBIDDEN']);
});

it('renderiza no autenticado como UNAUTHENTICATED', function () {
    $this->getJson('/api/_test/auth')->assertStatus(401)
        ->assertExactJson(['message' => 'No autenticado.', 'code' => 'UNAUTHENTICATED']);
});

it('oculta los detalles de un error interno cuando debug está desactivado', function () {
    config(['app.debug' => false]);

    $this->getJson('/api/_test/boom')->assertStatus(500)
        ->assertExactJson(['message' => 'Error interno del servidor.', 'code' => 'SERVER_ERROR']);
});

it('abort(403) se renderiza como FORBIDDEN sin el mensaje del framework', function () {
    $this->getJson('/api/_test/abort-403')->assertStatus(403)
        ->assertExactJson(['message' => 'No tienes permiso para realizar esta acción.', 'code' => 'FORBIDDEN']);
});

it('abort(401) se renderiza como UNAUTHENTICATED', function () {
    $this->getJson('/api/_test/abort-401')->assertStatus(401)
        ->assertExactJson(['message' => 'No autenticado.', 'code' => 'UNAUTHENTICATED']);
});

it('abort(404) se renderiza como NOT_FOUND', function () {
    $this->getJson('/api/_test/abort-404')->assertStatus(404)
        ->assertExactJson(['message' => 'Recurso no encontrado.', 'code' => 'NOT_FOUND']);
});

it('una denegación como no encontrado se renderiza como NOT_FOUND', function () {
    $this->getJson('/api/_test/deny-as-not-found')->assertStatus(404)
        ->assertExactJson(['message' => 'Recurso no encontrado.', 'code' => 'NOT_FOUND']);
});

it('otros estados HTTP usan HTTP_ERROR con un mensaje genérico en español', function () {
    $this->getJson('/api/_test/abort-418')->assertStatus(418)
        ->assertExactJson(['message' => 'No se ha podido procesar la petición.', 'code' => 'HTTP_ERROR']);
});

it('un método no permitido responde HTTP_ERROR en español y conserva la cabecera Allow', function () {
    $response = $this->postJson('/api/_test/get-only')->assertStatus(405)
        ->assertExactJson(['message' => 'No se ha podido procesar la petición.', 'code' => 'HTTP_ERROR']);

    expect($response->headers->get('Allow'))->toContain('GET');
});

it('el 429 conserva la cabecera Retry-After', function () {
    $this->getJson('/api/_test/throttled')->assertOk();

    $this->getJson('/api/_test/throttled')->assertStatus(429)
        ->assertJsonPath('code', 'TOO_MANY_REQUESTS')
        ->assertHeader('Retry-After');
});

it('una HttpResponseException devuelve su propia respuesta', function () {
    $this->getJson('/api/_test/http-response')->assertStatus(202)->assertExactJson(['data' => 'personalizada']);
});

it('el renderer devuelve la respuesta de una HttpResponseException lanzada fuera del controlador', function () {
    $response = ApiErrorRenderer::render(new HttpResponseException(response()->json(['data' => 'personalizada'], 202)));

    expect($response?->getStatusCode())->toBe(202)->and($response?->getContent())->toBe('{"data":"personalizada"}');
});

it('devuelve los datos extra de una ApiException en errors', function () {
    $this->getJson('/api/_test/api-exception-errors')->assertStatus(409)
        ->assertExactJson(['message' => 'En uso.', 'code' => 'RESOURCE_IN_USE', 'errors' => ['user_id' => 5, 'name' => 'Ana']]);
});

it('muestra el mensaje de una política que niega con el código FORBIDDEN, y oculta el resto', function () {
    $this->getJson('/api/_test/deny-with-message')->assertStatus(403)
        ->assertExactJson(['message' => 'Solo un Titular puede hacerlo.', 'code' => 'FORBIDDEN']);
    $this->getJson('/api/_test/deny-english')->assertStatus(403)
        ->assertExactJson(['message' => 'No tienes permiso para realizar esta acción.', 'code' => 'FORBIDDEN']);
});
