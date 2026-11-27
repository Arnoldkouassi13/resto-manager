<?php

declare(strict_types=1);

namespace App\Support\Catalog;

use Illuminate\Support\Facades\DB;

/**
 * Conversion d'unités fondée sur unit_conversions.
 *
 * Un facteur from → to signifie : 1 unité from = facteur unité to.
 * La conversion inverse est déduite du même enregistrement, sans créer de
 * deuxième source de vérité.
 */
final class UnitConversionService
{
    public function factor(int $fromUnitId, int $toUnitId): ?float
    {
        if ($fromUnitId === $toUnitId) {
            return 1.0;
        }

        $direct = DB::table('unit_conversions')
            ->where('from_unit_id', $fromUnitId)
            ->where('to_unit_id', $toUnitId)
            ->value('factor');

        if ($direct !== null) {
            return (float) $direct;
        }

        $reverse = DB::table('unit_conversions')
            ->where('from_unit_id', $toUnitId)
            ->where('to_unit_id', $fromUnitId)
            ->value('factor');

        if ($reverse === null || (float) $reverse <= 0) {
            return null;
        }

        return 1 / (float) $reverse;
    }

    public function convert(int $fromUnitId, int $toUnitId, float $quantity): ?float
    {
        $factor = $this->factor($fromUnitId, $toUnitId);

        return $factor === null ? null : $quantity * $factor;
    }
}
