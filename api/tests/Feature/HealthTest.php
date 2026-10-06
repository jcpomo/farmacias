<?php

declare(strict_types=1);

it('responde ok en /api/health', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok']]);
});

it('no expone la página de bienvenida de Laravel', function () {
    $this->get('/')->assertNotFound();

    expect(view()->exists('welcome'))->toBeFalse();
});
