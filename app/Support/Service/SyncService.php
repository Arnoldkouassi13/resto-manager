<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Exceptions\SyncConflictException;
use App\Support\Audit\AuditLogger;
use App\Support\Catalog\PriceService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Rejeu d'une vente préparée hors ligne. Le client fournit une clé
 * d'idempotence et un instantané de prix à titre de comparaison ; le serveur
 * recalcule tous les montants, ne réserve aucun stock et ne valide pas la
 * vente. Un second rejeu renvoie la vente existante sans aucune écriture.
 */
final class SyncService
{
    public function __construct(
        private readonly PriceService $prices,
        private readonly DocumentService $documents,
        private readonly AlertService $alerts,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array{replayed: bool, status: string, sale: array<string, mixed>}
     */
    public function replaySale(int $tenantId, int $establishmentId, int $userId, array $payload): array
    {
        $idempotencyKey = (string) $payload['idempotency_key'];
        $eventUuid = (string) $payload['uuid'];

        $existingSale = DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existingSale !== null) {
            if ((int) $existingSale->establishment_id !== $establishmentId) {
                throw new SyncConflictException(
                    'Cette vente a déjà été synchronisée dans un autre établissement.',
                    [['field' => 'idempotency_key', 'message' => 'Établissement d’origine différent.']],
                    $idempotencyKey,
                );
            }

            $this->markSynced($tenantId, $eventUuid, $idempotencyKey, $existingSale, $payload);

            return [
                'replayed' => true,
                'status' => 'synced',
                'sale' => $this->salePayload($existingSale),
            ];
        }

        $duplicateUuid = DB::table('sync_events')
            ->where('uuid', $eventUuid)
            ->where('idempotency_key', '!=', $idempotencyKey)
            ->first();

        if ($duplicateUuid !== null) {
            throw new SyncConflictException(
                'Cet événement de synchronisation a déjà été utilisé pour une autre vente.',
                [['field' => 'uuid', 'message' => 'UUID d’événement déjà connu.']],
                $idempotencyKey,
            );
        }

        $clientCreatedAt = $this->parseClientDate((string) $payload['client_created_at']);
        $this->assertFresh($clientCreatedAt, $idempotencyKey);

        $deviceId = null;

        if (isset($payload['device_uuid']) && $payload['device_uuid'] !== '') {
            $deviceId = DB::table('devices')
                ->where('tenant_id', $tenantId)
                ->where('uuid', (string) $payload['device_uuid'])
                ->whereNull('revoked_at')
                ->value('id');
        }

        $currency = strtoupper((string) (
            DB::table('establishments')->where('id', $establishmentId)->value('currency')
            ?: DB::table('tenants')->where('id', $tenantId)->value('currency')
            ?: 'XOF'
        ));

        $lines = $this->resolveLines($tenantId, $establishmentId, $currency, $clientCreatedAt, $payload['lines'], $idempotencyKey);
        $totalMinor = array_sum(array_column($lines, 'total_minor'));

        $sale = DB::transaction(function () use (
            $tenantId,
            $establishmentId,
            $userId,
            $idempotencyKey,
            $eventUuid,
            $deviceId,
            $clientCreatedAt,
            $currency,
            $lines,
            $totalMinor,
            $payload,
        ): array {
            $number = $this->documents->nextNumber($tenantId, $establishmentId, 'sale', 'VTE');
            $now = now();

            $saleId = (int) DB::table('sales')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'order_id' => null,
                'number' => $number,
                'status' => 'draft',
                'currency_code' => $currency,
                'exchange_rate' => 1,
                'subtotal_minor' => $totalMinor,
                'tax_minor' => 0,
                'discount_minor' => 0,
                'total_minor' => $totalMinor,
                'idempotency_key' => $idempotencyKey,
                'created_by' => $userId,
                'validated_at' => null,
                'source' => 'offline',
                'client_created_at' => $clientCreatedAt,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            foreach ($lines as $line) {
                DB::table('sale_items')->insert([
                    'tenant_id' => $tenantId,
                    'sale_id' => $saleId,
                    'product_id' => $line['product_id'],
                    'recipe_version_id' => null,
                    'recipe_snapshot_id' => null,
                    'product_name' => $line['product_name'],
                    'quantity' => $line['quantity'],
                    'unit_price_minor' => $line['unit_price_minor'],
                    'tax_rate' => null,
                    'tax_minor' => 0,
                    'discount_minor' => 0,
                    'total_minor' => $line['total_minor'],
                    'currency_code' => $currency,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            $this->writeEvent($tenantId, $eventUuid, $idempotencyKey, $deviceId, $saleId, $payload, 'synced', null);

            $this->audit->log(
                'sync.sale_replayed',
                null,
                [],
                ['sale_id' => $saleId, 'sale_number' => $number, 'total_minor' => $totalMinor],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'idempotency_key' => $idempotencyKey,
                    'client_created_at' => $clientCreatedAt->toIso8601String(),
                ],
                sprintf('Vente hors ligne %s synchronisée en brouillon.', $number),
            );

            return [
                'id' => $saleId,
                'number' => $number,
                'status' => 'draft',
                'total_minor' => $totalMinor,
                'currency_code' => $currency,
                'source' => 'offline',
                'client_created_at' => $clientCreatedAt->toIso8601String(),
            ];
        });

        return ['replayed' => false, 'status' => 'synced', 'sale' => $sale];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public function recordConflict(
        int $tenantId,
        ?int $establishmentId,
        int $userId,
        string $idempotencyKey,
        string $reason,
        array $payload = [],
    ): void {
        $requestedUuid = isset($payload['uuid']) && is_string($payload['uuid']) && $payload['uuid'] !== ''
            ? $payload['uuid']
            : (string) Str::uuid();
        try {
            $uuid = $this->eventUuidFor($tenantId, $idempotencyKey, $requestedUuid);
        } catch (SyncConflictException) {
            $uuid = (string) Str::uuid();
        }

        DB::transaction(function () use ($tenantId, $establishmentId, $idempotencyKey, $reason, $payload, $uuid): void {
            $this->writeEvent($tenantId, $uuid, $idempotencyKey, null, null, $payload, 'conflict', $reason);

            $this->audit->log(
                'sync.sale_conflict',
                null,
                [],
                ['idempotency_key' => $idempotencyKey, 'reason' => $reason],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'idempotency_key' => $idempotencyKey,
                ],
                'Synchronisation hors ligne en conflit : '.$reason,
            );
        });

        $this->alerts->syncError($tenantId, $establishmentId, $userId, $idempotencyKey, $reason);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function markSynced(int $tenantId, string $eventUuid, string $idempotencyKey, object $sale, array $payload): void
    {
        $this->writeEvent(
            $tenantId,
            $this->eventUuidFor($tenantId, $idempotencyKey, $eventUuid),
            $idempotencyKey,
            null,
            (int) $sale->id,
            $payload,
            'synced',
            null,
        );

        $this->audit->log(
            'sync.sale_replayed',
            null,
            [],
            ['sale_id' => (int) $sale->id, 'replayed' => true],
            ['tenant_id' => $tenantId, 'idempotency_key' => $idempotencyKey],
            'Vente hors ligne déjà synchronisée : aucun doublon créé.',
        );
    }

    private function eventUuidFor(int $tenantId, string $idempotencyKey, string $requestedUuid): string
    {
        $existing = DB::table('sync_events')
            ->where('tenant_id', $tenantId)
            ->where('idempotency_key', $idempotencyKey)
            ->first();

        if ($existing !== null) {
            return (string) $existing->uuid;
        }

        if (DB::table('sync_events')->where('uuid', $requestedUuid)->exists()) {
            throw new SyncConflictException(
                'Cet événement de synchronisation a déjà été utilisé pour une autre vente.',
                [['field' => 'uuid', 'message' => 'UUID d’événement déjà connu.']],
                $idempotencyKey,
            );
        }

        return $requestedUuid;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function writeEvent(
        int $tenantId,
        string $uuid,
        string $idempotencyKey,
        ?int $deviceId,
        ?int $saleId,
        array $payload,
        string $status,
        ?string $error,
    ): void {
        $now = now();

        DB::table('sync_events')->updateOrInsert(
            ['tenant_id' => $tenantId, 'idempotency_key' => $idempotencyKey],
            [
                'uuid' => $uuid,
                'device_id' => $deviceId,
                'entity_type' => 'sale',
                'entity_id' => $saleId,
                'payload' => json_encode([
                    'client_created_at' => $payload['client_created_at'] ?? null,
                    'lines' => $payload['lines'] ?? [],
                ], JSON_THROW_ON_ERROR),
                'status' => $status,
                'attempts' => 1,
                'next_attempt_at' => null,
                'last_error' => $error,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     * @return array<int, array<string, mixed>>
     */
    private function resolveLines(
        int $tenantId,
        int $establishmentId,
        string $currency,
        Carbon $clientCreatedAt,
        array $lines,
        string $idempotencyKey,
    ): array {
        $resolved = [];
        $conflicts = [];

        foreach ($lines as $index => $line) {
            $productId = (int) $line['product_id'];
            $variantId = isset($line['variant_id']) && $line['variant_id'] !== null
                ? (int) $line['variant_id']
                : null;
            $quantity = (float) $line['quantity'];

            $product = DB::table('products')
                ->where('tenant_id', $tenantId)
                ->where('id', $productId)
                ->where('is_active', true)
                ->first(['id', 'name']);

            if ($product === null) {
                $conflicts[] = [
                    'field' => 'lines.'.$index.'.product_id',
                    'message' => 'Produit indisponible dans le catalogue serveur.',
                ];

                continue;
            }

            $price = $this->prices->resolve(
                $tenantId,
                $productId,
                $variantId,
                $establishmentId,
                $currency,
                $clientCreatedAt,
            );

            if ($price === null) {
                $conflicts[] = [
                    'field' => 'lines.'.$index.'.product_id',
                    'message' => 'Aucun prix serveur applicable à cette date.',
                ];

                continue;
            }

            $unitPriceMinor = (int) $price['price_minor'];
            $clientPriceMinor = array_key_exists('unit_price_minor', $line)
                ? (int) $line['unit_price_minor']
                : null;

            if ($clientPriceMinor !== null && $clientPriceMinor !== $unitPriceMinor) {
                $conflicts[] = [
                    'field' => 'lines.'.$index.'.unit_price_minor',
                    'message' => sprintf(
                        'Prix modifié : %d attendu côté client, %d calculé côté serveur.',
                        $clientPriceMinor,
                        $unitPriceMinor,
                    ),
                    'client' => $clientPriceMinor,
                    'server' => $unitPriceMinor,
                ];

                continue;
            }

            $resolved[] = [
                'product_id' => $productId,
                'variant_id' => $variantId,
                'product_name' => (string) $product->name,
                'quantity' => $quantity,
                'unit_price_minor' => $unitPriceMinor,
                'total_minor' => (int) round($unitPriceMinor * $quantity, 0, PHP_ROUND_HALF_UP),
            ];
        }

        if ($conflicts !== []) {
            throw new SyncConflictException(
                'Le catalogue ou les prix ont changé depuis la création de la vente hors ligne.',
                $conflicts,
                $idempotencyKey,
            );
        }

        return $resolved;
    }

    private function parseClientDate(string $value): Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            throw new SyncConflictException(
                'La date de création client est invalide.',
                [['field' => 'client_created_at', 'message' => 'Date invalide.']],
            );
        }
    }

    private function assertFresh(Carbon $clientCreatedAt, string $idempotencyKey): void
    {
        $drift = (int) config('resto.offline.max_clock_drift_seconds', 300);

        if ($clientCreatedAt->gt(now()->addSeconds($drift))) {
            throw new SyncConflictException(
                'L’horloge de l’appareil est en avance.',
                [['field' => 'client_created_at', 'message' => 'Date future au-delà de la tolérance.']],
                $idempotencyKey,
            );
        }

        if ($clientCreatedAt->lt(now()->subHours((int) config('resto.offline.sale_ttl_hours', 72)))) {
            throw new SyncConflictException(
                'Cette vente hors ligne a expiré.',
                [['field' => 'client_created_at', 'message' => 'La durée de conservation est dépassée.']],
                $idempotencyKey,
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function salePayload(object $sale): array
    {
        return [
            'id' => (int) $sale->id,
            'number' => (string) $sale->number,
            'status' => (string) $sale->status,
            'total_minor' => (int) $sale->total_minor,
            'currency_code' => (string) $sale->currency_code,
            'source' => (string) ($sale->source ?? 'pos'),
            'client_created_at' => $sale->client_created_at === null
                ? null
                : (string) $sale->client_created_at,
        ];
    }
}
