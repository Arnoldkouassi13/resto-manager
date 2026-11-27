<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class TenantContextMissingException extends RuntimeException
{
    public static function forRequest(): self
    {
        return new self('Aucun tenant actif dans le contexte de la requête.');
    }

    public static function forModel(string $model): self
    {
        return new self(sprintf(
            'Requête refusée sur [%s] : aucun tenant actif. Utilisez TenantContext::bypass() pour une opération système explicite.',
            $model,
        ));
    }
}
