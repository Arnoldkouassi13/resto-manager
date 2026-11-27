<?php

declare(strict_types=1);

namespace App\Enums;

enum TenantStatus: string
{
    case Trial = 'trial';
    case Active = 'active';
    case PastDue = 'past_due';
    case Suspended = 'suspended';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Trial => 'Essai',
            self::Active => 'Actif',
            self::PastDue => 'Paiement en retard',
            self::Suspended => 'Suspendu',
            self::Cancelled => 'Résilié',
        };
    }

    public function allowsAccess(): bool
    {
        return in_array($this, [self::Trial, self::Active, self::PastDue], true);
    }
}
