<?php

declare(strict_types=1);

namespace App\Support\Settings;

use App\Models\EstablishmentSetting;
use App\Models\TenantSetting;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Résolution et écriture des paramètres selon la chaîne établie :
 * établissement → entreprise → configuration globale.
 *
 * La devise, le fuseau et la langue restent stockés dans les colonnes déjà
 * utilisées par les modèles : il n’existe donc qu’une seule source de vérité.
 * Les options d’exploitation utilisent les tables de paramètres génériques.
 */
final class SettingService
{
    public function __construct(
        private readonly TenantContext $context,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function all(): array
    {
        $rows = [];

        foreach (SettingCatalog::all() as $definition) {
            $resolved = $this->resolveWithSource($definition['key']);

            $rows[] = [
                ...$definition,
                'value' => $resolved['value'],
                'source' => $resolved['source'],
            ];
        }

        return $rows;
    }

    public function get(string $key): mixed
    {
        return $this->resolveWithSource($key)['value'];
    }

    /**
     * @return array{value: mixed, source: string}
     */
    public function resolveWithSource(string $key): array
    {
        $definition = SettingCatalog::definition($key);
        $tenant = $this->context->requireTenant();
        $establishment = $this->context->requireEstablishment();

        if ($key === 'currency' || $key === 'timezone') {
            if ($establishment->{$key} !== null) {
                return ['value' => $establishment->{$key}, 'source' => SettingCatalog::SCOPE_ESTABLISHMENT];
            }

            if ($tenant->{$key} !== null) {
                return ['value' => $tenant->{$key}, 'source' => SettingCatalog::SCOPE_TENANT];
            }

            return ['value' => SettingCatalog::defaultValue($key), 'source' => SettingCatalog::SCOPE_GLOBAL];
        }

        if ($key === 'locale') {
            if ($tenant->locale !== null) {
                return ['value' => $tenant->locale, 'source' => SettingCatalog::SCOPE_TENANT];
            }

            return ['value' => SettingCatalog::defaultValue($key), 'source' => SettingCatalog::SCOPE_GLOBAL];
        }

        $establishmentValue = EstablishmentSetting::query()
            ->where('establishment_id', $establishment->getKey())
            ->where('key', $key)
            ->first();

        if ($establishmentValue !== null) {
            return ['value' => $establishmentValue->value, 'source' => SettingCatalog::SCOPE_ESTABLISHMENT];
        }

        $tenantValue = TenantSetting::query()
            ->where('key', $key)
            ->first();

        if ($tenantValue !== null) {
            return ['value' => $tenantValue->value, 'source' => SettingCatalog::SCOPE_TENANT];
        }

        return ['value' => SettingCatalog::defaultValue($key), 'source' => SettingCatalog::SCOPE_GLOBAL];
    }

    /**
     * @return array{old: mixed, new: mixed, source: string}
     */
    public function save(string $scope, string $key, mixed $value): array
    {
        $definition = SettingCatalog::definition($key);

        if (! in_array($scope, $definition['scopes'], true)) {
            throw ValidationException::withMessages([
                'scope' => 'Ce paramètre ne peut pas être défini à ce niveau.',
            ]);
        }

        $previous = $this->resolveWithSource($key);
        $tenantId = $this->context->requireTenantId();
        $establishment = $this->context->requireEstablishment();

        $subject = $this->persist($scope, $key, $value, $definition, $tenantId, $establishment->getKey());

        $this->audit->log(
            'settings.updated',
            $subject,
            ['value' => $previous['value'], 'source' => $previous['source']],
            ['value' => $value, 'source' => $scope],
            [
                'key' => $key,
                'scope' => $scope,
                'tenant_id' => $tenantId,
                'establishment_id' => $establishment->getKey(),
            ],
            sprintf('Paramètre %s mis à jour au niveau %s.', $key, $scope),
        );

        return [
            'old' => $previous['value'],
            'new' => $value,
            'source' => $scope,
        ];
    }

    /**
     * @param  array{key: string, label: string, description: string, group: string, type: string, scopes: array<int, string>, options?: array<int, array{value: string, label: string}>}  $definition
     */
    private function persist(
        string $scope,
        string $key,
        mixed $value,
        array $definition,
        int $tenantId,
        int $establishmentId,
    ): Model {
        $tenant = $this->context->requireTenant();
        $establishment = $this->context->requireEstablishment();

        if (in_array($key, ['currency', 'timezone'], true)) {
            $subject = $scope === SettingCatalog::SCOPE_ESTABLISHMENT ? $establishment : $tenant;
            $subject->forceFill([$key => $value])->save();

            return $subject;
        }

        if ($key === 'locale') {
            $tenant->forceFill(['locale' => $value])->save();

            return $tenant;
        }

        $attributes = [
            'tenant_id' => $tenantId,
            'value' => $value,
            'value_type' => $definition['type'],
            'group_name' => $definition['group'],
        ];

        if ($scope === SettingCatalog::SCOPE_ESTABLISHMENT) {
            $setting = EstablishmentSetting::query()->firstOrNew([
                'establishment_id' => $establishmentId,
                'key' => $key,
            ]);
            $setting->fill($attributes)->save();

            return $setting;
        }

        $setting = TenantSetting::query()->firstOrNew([
            'tenant_id' => $tenantId,
            'key' => $key,
        ]);
        $setting->fill($attributes)->save();

        return $setting;
    }
}
