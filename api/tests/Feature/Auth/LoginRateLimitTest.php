<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

it('el limitador de login suma a email+IP un límite por IP de 30 por minuto y 200 por hora', function () {
    $request = Request::create('/api/auth/login', 'POST', ['email' => ' Ana@F.es '], server: ['REMOTE_ADDR' => '83.45.10.2']);

    $limits = RateLimiter::limiter('login')($request);

    expect(array_map(fn (Limit $limit): array => [$limit->key, $limit->maxAttempts, $limit->decaySeconds], $limits))->toBe([
        ['ana@f.es|83.45.10.2', 5, 60],
        ['login-ip|83.45.10.2', 30, 60],
        ['login-ip-hour|83.45.10.2', 200, 3600],
    ]);
});

it('a partir del intento 31 en un minuto desde la misma IP responde 429 aunque cambie el email', function () {
    $users = User::factory()->for(makeTenant())->count(31)->create();

    foreach ($users->take(30) as $user) {
        $this->postJson('/api/auth/login', ['email' => $user->email, 'password' => 'mala'])->assertStatus(401);
    }

    $this->postJson('/api/auth/login', ['email' => $users->last()->email, 'password' => 'password'])
        ->assertStatus(429)->assertJsonPath('code', 'TOO_MANY_REQUESTS');
});
