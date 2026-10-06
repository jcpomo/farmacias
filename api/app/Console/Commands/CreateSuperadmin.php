<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class CreateSuperadmin extends Command
{
    protected $signature = 'gesfar:create-superadmin {--email=} {--name=} {--password=}';

    protected $description = 'Crea un usuario Super-administrador de la plataforma';

    public function handle(): int
    {
        // `?:` y no `??`: una variable de entorno vacía llega como '' y debe acabar en la pregunta interactiva.
        $email = Str::lower(trim((string) ($this->option('email') ?: config('gesfar.app.superadmin.email') ?: $this->ask('Email'))));
        $name = (string) ($this->option('name') ?: config('gesfar.app.superadmin.name') ?: $this->ask('Nombre'));
        $password = (string) ($this->option('password') ?: config('gesfar.app.superadmin.password') ?: $this->secret('Contraseña (mínimo 12 caracteres)'));

        $validator = Validator::make(
            compact('email', 'name', 'password'),
            ['email' => ['required', 'email', 'unique:users,email'], 'name' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'min:12']],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user = new User(['name' => $name, 'email' => $email]);
        $user->password = Hash::make($password);
        $user->is_superadmin = true;
        $user->save();

        $this->info("Super-administrador {$email} creado.");

        return self::SUCCESS;
    }
}
