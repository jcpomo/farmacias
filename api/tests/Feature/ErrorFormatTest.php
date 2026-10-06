<?php

declare(strict_types=1);

use App\Exceptions\ApiException;
use App\Models\User;
use App\Support\Api\ErrorCode;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

beforeEach(function () {
    Route::middleware('api')->prefix('api/_test')->group(function () {
        Route::get('/api-exception', fn () => throw new ApiException(ErrorCode::LastOwner, 'Debe quedar al menos un Titular.', 409));
        Route::post('/validation', fn (Request $request) => $request->validate(['name' => 'required']));
        Route::get('/model', fn () => User::query()->findOrFail(999999));
        Route::get('/forbidden', fn () => throw new AuthorizationException);
        Route::get('/auth', fn () => throw new AuthenticationException);
        Route::get('/boom', fn () => throw new RuntimeException('secreto interno'));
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
