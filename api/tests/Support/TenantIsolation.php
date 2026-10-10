<?php

declare(strict_types=1);

use App\Models\User;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Batería de aislamiento (§3.2.8 de la especificación de fase 1). $intruder, usuario de OTRO cliente (normalmente su
 * Titular, con todos los permisos), no puede listar, ver, editar, borrar, ejecutar acciones ni enlazar el recurso $victimId.
 *
 * En las URL, `{id}` se sustituye por $victimId. Claves de $routes (todas opcionales):
 * - list: GET; responde 200 y `data.*.id` no contiene $victimId.
 * - show / delete: GET / DELETE; responden 404.
 * - update: [URL, payload]; PUT; responde 404.
 * - post: URL de acciones; POST sin cuerpo; responden 404.
 * - link: [método, URL, payload, campo]; responde 422 con error de validación en ese campo.
 *
 * $victimId puede ser un UUID (avisos).
 *
 * @param  array{list?: string, show?: string, update?: array{0: string, 1: array<string, mixed>}, delete?: string, post?: list<string>, link?: list<array{0: string, 1: string, 2: array<string, mixed>, 3: string}>}  $routes
 */
function assertTenantIsolation(TestCase $test, User $intruder, int|string $victimId, array $routes): void
{
    Sanctum::actingAs($intruder);
    $url = fn (string $template): string => str_replace('{id}', (string) $victimId, $template);

    if (isset($routes['list'])) {
        $ids = (array) $test->getJson($url($routes['list']))->assertOk()->json('data.*.id');
        expect(in_array($victimId, $ids, true))->toBeFalse("El listado {$routes['list']} incluye un recurso de otro cliente.");
    }

    if (isset($routes['show'])) {
        $test->getJson($url($routes['show']))->assertNotFound();
    }

    if (isset($routes['update'])) {
        [$template, $payload] = $routes['update'];
        $test->putJson($url($template), $payload)->assertNotFound();
    }

    foreach ($routes['post'] ?? [] as $template) {
        $test->postJson($url($template))->assertNotFound();
    }

    if (isset($routes['delete'])) {
        $test->deleteJson($url($routes['delete']))->assertNotFound();
    }

    foreach ($routes['link'] ?? [] as [$method, $template, $payload, $field]) {
        $test->json($method, $url($template), $payload)->assertStatus(422)->assertJsonValidationErrors($field);
    }
}
