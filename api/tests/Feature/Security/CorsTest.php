<?php

declare(strict_types=1);

it('permite el origen configurado y rechaza otros', function () {
    config(['cors.allowed_origins' => ['https://app.gesfar.es']]);

    $this->withHeaders(['Origin' => 'https://app.gesfar.es', 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/auth/login')
        ->assertHeader('Access-Control-Allow-Origin', 'https://app.gesfar.es');

    // Con un único origen permitido, la librería responde con ese origen (nunca con '*' ni con el solicitante),
    // de modo que el navegador rechaza al origen malicioso.
    $response = $this->withHeaders(['Origin' => 'https://malicioso.example', 'Access-Control-Request-Method' => 'POST'])
        ->options('/api/auth/login');

    expect($response->headers->get('Access-Control-Allow-Origin'))->not->toBe('https://malicioso.example')->not->toBe('*');
});
