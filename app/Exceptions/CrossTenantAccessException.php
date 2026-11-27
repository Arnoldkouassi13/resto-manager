<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class CrossTenantAccessException extends RuntimeException
{
    public static function forModel(string $model, int $expected, int $given): self
    {
        return new self(sprintf(
            'Tentative d’accès inter-entreprises refusée sur [%s] (tenant attendu : %d, fourni : %d).',
            $model,
            $expected,
            $given,
        ));
    }
}
