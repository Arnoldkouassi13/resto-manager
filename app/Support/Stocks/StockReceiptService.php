<?php

declare(strict_types=1);

namespace App\Support\Stocks;

use App\Support\Audit\AuditLogger;
use App\Support\Service\DocumentService;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Réception de marchandise : un document RCV multi-lignes posté dans le stock
 * via le noyau signé et idempotent des mouvements.
 */
final class StockReceiptService
{
    private const MAX_LINES = 50;

    public function __construct(
        private readonly DocumentService $documents,
        private readonly StockMovementService $movements,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array{
     *     tenant_id: int,
     *     establishment_id: int,
     *     request_id: string,
     *     lines: array<int, array<string, mixed>>,
     *     user_id?: int|null
     * }  $payload
     * @return array{id: int, number: string, replayed: bool, lines: int, quantity: float, movement_ids: array<int, int>}
     */
    public function store(array $payload): array
    {
        $tenantId = (int) ($payload['tenant_id'] ?? 0);
        $establishmentId = (int) ($payload['establishment_id'] ?? 0);
        $userId = ($payload['user_id'] ?? null) === null ? null : (int) $payload['user_id'];
        $requestId = trim((string) ($payload['request_id'] ?? ''));

        if ($tenantId <= 0 || $establishmentId <= 0) {
            throw new InvalidArgumentException('La réception doit être rattachée à une entreprise et à un établissement.');
        }

        if (! Str::isUuid($requestId)) {
            throw new InvalidArgumentException('La réception exige un identifiant de requête UUID.');
        }

        if (! DB::table('establishments')
            ->where('id', $establishmentId)
            ->where('tenant_id', $tenantId)
            ->exists()) {
            throw new InvalidArgumentException('Établissement introuvable dans cette entreprise.');
        }

        $lines = $this->normalizeLines($tenantId, $payload['lines'] ?? []);
        $keys = [];

        foreach (array_keys($lines) as $index) {
            $keys[] = sprintf('goods-receipt:%s:%d', $requestId, $index + 1);
        }

        $existing = DB::table('stock_movements')
            ->where('tenant_id', $tenantId)
            ->whereIn('idempotency_key', $keys)
            ->get(['id', 'reference', 'idempotency_key'])
            ->keyBy('idempotency_key');

        if ($existing->isNotEmpty()) {
            if ($existing->count() !== count($lines)) {
                throw new RuntimeException('Cette réception est partiellement enregistrée : prolongement impossible.');
            }

            $number = (string) $existing->first()->reference;
            $document = $this->findDocument($tenantId, $establishmentId, $number);

            if ($document === null) {
                throw new RuntimeException('Le document de cette réception est introuvable.');
            }

            return [
                'id' => (int) $document->id,
                'number' => $number,
                'replayed' => true,
                'lines' => count($lines),
                'quantity' => $this->totalQuantity($lines),
                'movement_ids' => array_map(
                    fn (string $key): int => (int) $existing->get($key)?->id,
                    $keys,
                ),
            ];
        }

        $number = $this->documents->nextNumber($tenantId, $establishmentId, 'reception', 'RCV');
        $metadata = [
            'request_id' => $requestId,
            'line_count' => count($lines),
            'lines' => array_map(static fn (array $line): array => [
                'product_id' => $line['product_id'],
                'product_name' => $line['product_name'],
                'variant_id' => $line['variant_id'],
                'unit_id' => $line['unit_id'],
                'quantity' => $line['quantity'],
                'unit_cost_minor' => $line['unit_cost_minor'],
                'lot_number' => $line['lot_number'],
                'expiry_date' => $line['expiry_date'],
            ], $lines),
        ];

        $movementIds = DB::transaction(function () use (
            $tenantId,
            $establishmentId,
            $userId,
            $requestId,
            $number,
            $metadata,
            $lines,
            $keys,
        ): array {
            $document = $this->documents->create(
                $tenantId,
                $establishmentId,
                'reception',
                'goods_receipt',
                null,
                $metadata,
                $userId,
                $number,
            );

            $movementIds = [];

            foreach ($lines as $index => $line) {
                $result = $this->movements->record([
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'product_id' => $line['product_id'],
                    'variant_id' => $line['variant_id'],
                    'unit_id' => $line['unit_id'],
                    'direction' => 'in',
                    'quantity' => $line['quantity'],
                    'type' => 'goods_receipt',
                    'source_type' => 'goods_receipt',
                    'source_id' => $document['id'],
                    'reference' => $number,
                    'idempotency_key' => $keys[$index],
                    'unit_cost_minor' => $line['unit_cost_minor'],
                    'lot_number' => $line['lot_number'],
                    'expiry_date' => $line['expiry_date'],
                    'user_id' => $userId,
                ]);

                $movementIds[] = $result['movement_id'];
            }

            $this->audit->log(
                'stock.receipt_recorded',
                null,
                [],
                [
                    'document_id' => $document['id'],
                    'number' => $number,
                    'line_count' => count($lines),
                    'quantity' => $this->totalQuantity($lines),
                    'movement_ids' => $movementIds,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'request_id' => $requestId,
                    'source_type' => 'goods_receipt',
                    'source_id' => $document['id'],
                ],
                sprintf('Marchandise stockée : %s (%d ligne(s)).', $number, count($lines)),
            );

            return $movementIds;
        });

        $document = $this->findDocument($tenantId, $establishmentId, $number);

        if ($document === null) {
            throw new RuntimeException('Le document de cette réception est introuvable.');
        }

        return [
            'id' => (int) $document->id,
            'number' => $number,
            'replayed' => false,
            'lines' => count($lines),
            'quantity' => $this->totalQuantity($lines),
            'movement_ids' => $movementIds,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function normalizeLines(int $tenantId, mixed $rawLines): array
    {
        if (! is_array($rawLines) || count($rawLines) < 1 || count($rawLines) > self::MAX_LINES) {
            throw new InvalidArgumentException(sprintf(
                'Une réception doit contenir entre 1 et %d lignes.',
                self::MAX_LINES,
            ));
        }

        $lines = [];

        foreach ($rawLines as $rawLine) {
            if (! is_array($rawLine)) {
                throw new InvalidArgumentException('Chaque ligne de réception doit être un objet valide.');
            }

            $productId = (int) ($rawLine['product_id'] ?? 0);
            $variantId = ($rawLine['variant_id'] ?? null) === null || ($rawLine['variant_id'] ?? '') === ''
                ? null
                : (int) $rawLine['variant_id'];
            $unitId = (int) ($rawLine['unit_id'] ?? 0);
            $quantity = (float) ($rawLine['quantity'] ?? 0);
            $unitCostMinor = ($rawLine['unit_cost_minor'] ?? null) === null || ($rawLine['unit_cost_minor'] ?? '') === ''
                ? null
                : (int) $rawLine['unit_cost_minor'];
            $lotNumber = trim((string) ($rawLine['lot_number'] ?? ''));
            $expiryDate = trim((string) ($rawLine['expiry_date'] ?? ''));

            if ($productId <= 0 || $unitId <= 0 || $quantity <= 0) {
                throw new InvalidArgumentException('Produit, unité et quantité sont obligatoires pour chaque ligne.');
            }

            if ($unitCostMinor !== null && $unitCostMinor < 0) {
                throw new InvalidArgumentException('Le coût unitaire ne peut pas être négatif.');
            }

            if (strlen($lotNumber) > 80) {
                throw new InvalidArgumentException('Le numéro de lot ne peut pas dépasser 80 caractères.');
            }

            if ($expiryDate !== '' && DateTimeImmutable::createFromFormat('Y-m-d', $expiryDate) === false) {
                throw new InvalidArgumentException('La date d’expiration doit être au format AAAA-MM-JJ.');
            }

            $product = DB::table('products')
                ->where('tenant_id', $tenantId)
                ->where('id', $productId)
                ->whereNull('deleted_at')
                ->first(['id', 'name', 'is_active', 'is_service']);

            if ($product === null || ! (bool) $product->is_active || (bool) $product->is_service) {
                throw new InvalidArgumentException('Produit introuvable ou non stockable dans cette entreprise.');
            }

            if ($variantId !== null && ! DB::table('product_variants')
                ->where('tenant_id', $tenantId)
                ->where('id', $variantId)
                ->where('product_id', $productId)
                ->exists()) {
                throw new InvalidArgumentException('La variante ne correspond pas au produit réceptionné.');
            }

            if (! DB::table('units')
                ->where('id', $unitId)
                ->where('is_active', true)
                ->exists()) {
                throw new InvalidArgumentException('Unité inactive ou introuvable.');
            }

            $lines[] = [
                'product_id' => $productId,
                'product_name' => (string) $product->name,
                'variant_id' => $variantId,
                'unit_id' => $unitId,
                'quantity' => $quantity,
                'unit_cost_minor' => $unitCostMinor,
                'lot_number' => $lotNumber === '' ? null : $lotNumber,
                'expiry_date' => $expiryDate === '' ? null : $expiryDate,
            ];
        }

        return $lines;
    }

    /**
     * @param  array<int, array<string, mixed>>  $lines
     */
    private function totalQuantity(array $lines): float
    {
        return array_sum(array_map(static fn (array $line): float => (float) $line['quantity'], $lines));
    }

    private function findDocument(int $tenantId, int $establishmentId, string $number): ?object
    {
        return DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('type', 'reception')
            ->where('source_type', 'goods_receipt')
            ->where('number', $number)
            ->first();
    }
}
