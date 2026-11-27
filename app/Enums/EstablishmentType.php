<?php

declare(strict_types=1);

namespace App\Enums;

enum EstablishmentType: string
{
    case Restaurant = 'restaurant';
    case Maquis = 'maquis';
    case Bar = 'bar';
    case Lounge = 'lounge';
    case FastFood = 'fast_food';

    public function label(): string
    {
        return match ($this) {
            self::Restaurant => 'Restaurant',
            self::Maquis => 'Maquis',
            self::Bar => 'Bar',
            self::Lounge => 'Lounge',
            self::FastFood => 'Fast-food',
        };
    }
}
