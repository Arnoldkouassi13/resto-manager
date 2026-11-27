<?php

declare(strict_types=1);

namespace App\Exceptions;

use RuntimeException;

final class SyncConflictException extends RuntimeException
{
    /**
     * @param  array<int, array<string, mixed>>  $conflicts
     */
    public function __construct(
        string $message,
        public readonly array $conflicts = [],
        public readonly ?string $idempotencyKey = null,
    ) {
        parent::__construct($message);
    }
}
