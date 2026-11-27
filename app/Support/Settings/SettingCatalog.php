<?php

declare(strict_types=1);

namespace App\Support\Settings;

use Illuminate\Validation\Rule;

/**
 * Catalogue unique des paramètres modifiables depuis l’interface.
 *
 * Chaque clé définit son groupe, son type, ses niveaux de résolution autorisés
 * et ses règles de validation. Aucune valeur n’est simulée : les valeurs par
 * défaut proviennent de la configuration globale verrouillée du projet.
 */
final class SettingCatalog
{
    public const SCOPE_GLOBAL = 'global';

    public const SCOPE_TENANT = 'tenant';

    public const SCOPE_ESTABLISHMENT = 'establishment';

    /**
     * @var array<int, array{key: string, label: string, description: string, group: string, type: string, scopes: array<int, string>, options?: array<int, array{value: string, label: string}>}>
     */
    private const KEYS = [
        [
            'key' => 'currency',
            'label' => 'Devise',
            'description' => 'Code ISO utilisé pour l’affichage des montants.',
            'group' => 'general',
            'type' => 'string',
            'scopes' => [self::SCOPE_TENANT, self::SCOPE_ESTABLISHMENT],
        ],
        [
            'key' => 'timezone',
            'label' => 'Fuseau horaire',
            'description' => 'Fuseau utilisé pour les horodatages et les rapports.',
            'group' => 'general',
            'type' => 'string',
            'scopes' => [self::SCOPE_TENANT, self::SCOPE_ESTABLISHMENT],
        ],
        [
            'key' => 'locale',
            'label' => 'Langue',
            'description' => 'Langue de l’interface pour les membres de l’entreprise.',
            'group' => 'general',
            'type' => 'string',
            'scopes' => [self::SCOPE_TENANT],
            'options' => [
                ['value' => 'fr', 'label' => 'Français'],
                ['value' => 'en', 'label' => 'English'],
            ],
        ],
        [
            'key' => 'auto_print_kitchen',
            'label' => 'Impression automatique cuisine',
            'description' => 'Émettre le bon de cuisine dès l’envoi de la commande.',
            'group' => 'printing',
            'type' => 'boolean',
            'scopes' => [self::SCOPE_TENANT, self::SCOPE_ESTABLISHMENT],
        ],
        [
            'key' => 'auto_print_bar',
            'label' => 'Impression automatique bar',
            'description' => 'Émettre le bon bar dès l’envoi de la commande.',
            'group' => 'printing',
            'type' => 'boolean',
            'scopes' => [self::SCOPE_TENANT, self::SCOPE_ESTABLISHMENT],
        ],
        [
            'key' => 'auto_print_receipt',
            'label' => 'Impression automatique du ticket',
            'description' => 'Émettre le ticket de caisse après validation de la vente.',
            'group' => 'printing',
            'type' => 'boolean',
            'scopes' => [self::SCOPE_TENANT, self::SCOPE_ESTABLISHMENT],
        ],
        [
            'key' => 'printer_paper_size',
            'label' => 'Largeur de papier',
            'description' => 'Format par défaut des imprimantes de l’établissement.',
            'group' => 'printing',
            'type' => 'string',
            'scopes' => [self::SCOPE_TENANT, self::SCOPE_ESTABLISHMENT],
            'options' => [
                ['value' => '58mm', 'label' => '58 mm'],
                ['value' => '80mm', 'label' => '80 mm'],
            ],
        ],
    ];

    /**
     * @return array<int, array{key: string, label: string, description: string, group: string, type: string, scopes: array<int, string>, options?: array<int, array{value: string, label: string}>}>
     */
    public static function all(): array
    {
        return self::KEYS;
    }

    /**
     * @return array<int, string>
     */
    public static function keys(): array
    {
        return array_column(self::KEYS, 'key');
    }

    /**
     * @return array{key: string, label: string, description: string, group: string, type: string, scopes: array<int, string>, options?: array<int, array{value: string, label: string}>}
     */
    public static function definition(string $key): array
    {
        foreach (self::KEYS as $definition) {
            if ($definition['key'] === $key) {
                return $definition;
            }
        }

        throw new \InvalidArgumentException("Paramètre inconnu : {$key}");
    }

    /**
     * @return array<int, mixed>
     */
    public static function rules(string $key): array
    {
        $definition = self::definition($key);

        if ($definition['type'] === 'boolean') {
            return ['required', 'boolean'];
        }

        return match ($key) {
            'currency' => ['required', 'string', 'size:3', 'regex:/^[A-Z]{3}$/'],
            'timezone' => ['required', 'string', 'max:64', 'timezone'],
            'locale' => ['required', Rule::in(config('resto.supported_locales', ['fr', 'en']))],
            'printer_paper_size' => ['required', Rule::in(['58mm', '80mm'])],
            default => ['required', 'string', 'max:160'],
        };
    }

    public static function defaultValue(string $key): mixed
    {
        return match ($key) {
            'currency' => config('resto.currency.code'),
            'timezone' => config('resto.timezone'),
            'locale' => config('resto.locale'),
            'printer_paper_size' => '80mm',
            default => false,
        };
    }

    /**
     * @return array<string, array<int, array{key: string, label: string, description: string, group: string, type: string, scopes: array<int, string>, options?: array<int, array{value: string, label: string}>}>>
     */
    public static function grouped(): array
    {
        $groups = [];

        foreach (self::KEYS as $definition) {
            $groups[$definition['group']][] = $definition;
        }

        return $groups;
    }
}
