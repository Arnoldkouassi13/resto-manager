<?php

declare(strict_types=1);

namespace App\Enums;

enum UserStatus: string
{
    case Active = 'active';
    case Invited = 'invited';
    case Suspended = 'suspended';

    public function label(): string
    {
        return match ($this) {
            self::Active => 'Actif',
            self::Invited => 'Invité',
            self::Suspended => 'Suspendu',
        };
    }

    public function canAuthenticate(): bool
    {
        return $this === self::Active;
    }
}
