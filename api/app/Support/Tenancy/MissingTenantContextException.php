<?php

declare(strict_types=1);

namespace App\Support\Tenancy;

use LogicException;

final class MissingTenantContextException extends LogicException
{
    public function __construct()
    {
        parent::__construct('No hay un cliente activo en el contexto: la operación se bloquea por seguridad.');
    }
}
