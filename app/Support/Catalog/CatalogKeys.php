<?php

declare(strict_types=1);

namespace App\Support\Catalog;

/**
 * Clés de portée déterministes, stockées pour contourner la limitation des
 * index uniques sur les colonnes NULL (MySQL et SQLite autorisent plusieurs
 * NULL dans un index unique).
 */
final class CatalogKeys
{
    public static function priceScopeKey(
        ?int $variantId,
        ?int $establishmentId,
        string $currencyCode,
        ?string $effectiveAt,
    ): string {
        return sprintf(
            'v%d|e%d|%s|%s',
            $variantId ?? 0,
            $establishmentId ?? 0,
            strtoupper($currencyCode),
            $effectiveAt ?? '0000-00-00 00:00:00',
        );
    }

    public static function availabilityScopeKey(?int $variantId, ?int $establishmentId): string
    {
        return sprintf('v%d|e%d', $variantId ?? 0, $establishmentId ?? 0);
    }
}
