<?php

declare(strict_types=1);

namespace App\Enums;

enum MembershipStatus: string
{
    case Active = 'active';
    case Invited = 'invited';
    case Suspended = 'suspended';

    public function allowsAccess(): bool
    {
        return $this === self::Active;
    }
}
