<?php

declare(strict_types=1);

it('responde ok en /api/health', function () {
    $this->getJson('/api/health')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok']]);
});
