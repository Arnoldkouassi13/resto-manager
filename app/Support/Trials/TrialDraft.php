<?php

declare(strict_types=1);

namespace App\Support\Trials;

use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Contrat serveur du brouillon d’essai public.
 *
 * Le navigateur conserve le brouillon dans IndexedDB ; ces règles sont la
 * seule source de vérité au moment où le visiteur décide de créer son compte.
 * Aucune écriture en base n’est acceptée avant cette validation.
 */
final class TrialDraft
{
    public const SESSION_KEY = 'trial_draft';

    public const MAX_PRODUCTS = 30;

    /**
     * @return array<string, mixed>
     */
    public static function rules(string $prefix = 'draft.'): array
    {
        return [
            $prefix.'company_name' => ['nullable', 'string', 'max:120'],
            $prefix.'owner_name' => ['nullable', 'string', 'max:120'],
            $prefix.'email' => ['nullable', 'string', 'email', 'max:255'],
            $prefix.'currency_code' => [
                'nullable',
                'string',
                'size:3',
                'regex:/^[A-Z]{3}$/',
                Rule::exists('currencies', 'code')->where(fn ($query) => $query->where('is_active', true)),
            ],
            $prefix.'timezone' => ['nullable', 'string', 'max:64', 'timezone'],
            $prefix.'locale' => ['nullable', Rule::in(config('resto.supported_locales', ['fr', 'en']))],
            $prefix.'products' => ['nullable', 'array', 'max:'.self::MAX_PRODUCTS],
            $prefix.'products.*.name' => ['required', 'string', 'max:160'],
            $prefix.'products.*.price_minor' => ['required', 'integer', 'min:0', 'max:1000000000'],
            $prefix.'products.*.unit_code' => [
                'required',
                'string',
                'max:20',
                Rule::exists('units', 'code')->where(fn ($query) => $query->where('is_active', true)),
            ],
            $prefix.'products.*.is_service' => ['nullable', 'boolean'],
            $prefix.'products.*.track_stock' => ['nullable', 'boolean'],
            $prefix.'settings.auto_print_kitchen' => ['nullable', 'boolean'],
            $prefix.'settings.auto_print_bar' => ['nullable', 'boolean'],
            $prefix.'settings.auto_print_receipt' => ['nullable', 'boolean'],
            $prefix.'settings.printer_paper_size' => ['nullable', Rule::in(['58mm', '80mm'])],
        ];
    }

    /**
     * @param  array<string, mixed>  $draft
     * @return array{company_name: string, owner_name: string, email: string, currency_code: string|null, timezone: string|null, locale: string|null, products: array<int, array{name: string, price_minor: int, unit_code: string, is_service: bool, track_stock: bool}>, settings: array<string, bool|string>}
     */
    public static function normalize(array $draft): array
    {
        $products = [];

        foreach (self::array($draft['products'] ?? []) as $product) {
            if (! is_array($product)) {
                continue;
            }

            $products[] = [
                'name' => trim((string) ($product['name'] ?? '')),
                'price_minor' => (int) ($product['price_minor'] ?? 0),
                'unit_code' => strtoupper((string) ($product['unit_code'] ?? '')),
                'is_service' => (bool) ($product['is_service'] ?? false),
                'track_stock' => (bool) ($product['track_stock'] ?? true),
            ];
        }

        $settings = [];
        $sourceSettings = is_array($draft['settings'] ?? null) ? $draft['settings'] : [];

        foreach (['auto_print_kitchen', 'auto_print_bar', 'auto_print_receipt'] as $key) {
            if (array_key_exists($key, $sourceSettings)) {
                $settings[$key] = (bool) $sourceSettings[$key];
            }
        }

        if (array_key_exists('printer_paper_size', $sourceSettings)) {
            $settings['printer_paper_size'] = (string) $sourceSettings['printer_paper_size'];
        }

        return [
            'company_name' => trim((string) ($draft['company_name'] ?? '')),
            'owner_name' => trim((string) ($draft['owner_name'] ?? '')),
            'email' => Str::lower(trim((string) ($draft['email'] ?? ''))),
            'currency_code' => self::nullableString($draft['currency_code'] ?? null),
            'timezone' => self::nullableString($draft['timezone'] ?? null),
            'locale' => self::nullableString($draft['locale'] ?? null),
            'products' => $products,
            'settings' => $settings,
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private static function array(mixed $value): array
    {
        return is_array($value) ? array_values($value) : [];
    }

    private static function nullableString(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return trim($value);
    }
}
