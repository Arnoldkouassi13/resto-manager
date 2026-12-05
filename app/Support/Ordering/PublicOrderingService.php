<?php

declare(strict_types=1);

namespace App\Support\Ordering;

use App\Exceptions\ProductUnavailableException;
use App\Support\Audit\AuditLogger;
use App\Support\Catalog\AvailabilityService;
use App\Support\Catalog\PriceService;
use App\Support\Service\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Commandes publiques : QR de table, borne tactile et commande à emporter.
 *
 * Une demande publique n’est jamais une commande : elle est d’abord stockée
 * dans `order_requests`, sans réservation de stock, puis un membre du personnel
 * l’accepte. La commande réelle est alors créée par `OrderService` avec
 * `created_by = utilisateur`, ce qui respecte l’intégrité existante.
 */
final class PublicOrderingService
{
    public const CHANNELS = ['dine_in', 'takeaway'];

    public const SOURCES = ['qr', 'kiosk', 'web'];

    public const PAYMENT_METHODS = ['counter', 'online'];

    public function __construct(
        private readonly PriceService $prices,
        private readonly AvailabilityService $availability,
        private readonly OrderService $orders,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function findOpenEstablishment(string $uuid): ?array
    {
        $row = DB::table('establishments as e')
            ->join('tenants as t', 't.id', '=', 'e.tenant_id')
            ->leftJoin('establishment_order_settings as s', function ($join): void {
                $join->on('s.establishment_id', '=', 'e.id')
                    ->on('s.tenant_id', '=', 'e.tenant_id');
            })
            ->where('e.uuid', $uuid)
            ->whereNull('e.deleted_at')
            ->whereNull('t.deleted_at')
            ->where('e.is_active', true)
            ->whereIn('t.status', ['trial', 'active', 'past_due'])
            ->first([
                'e.id',
                'e.uuid',
                'e.tenant_id',
                'e.name',
                'e.slug',
                'e.address',
                'e.city',
                'e.phone',
                'e.currency as establishment_currency',
                't.name as tenant_name',
                't.currency as tenant_currency',
                's.is_enabled as setting_is_enabled',
                's.table_ordering_enabled as setting_table_ordering_enabled',
                's.counter_ordering_enabled as setting_counter_ordering_enabled',
                's.takeaway_ordering_enabled as setting_takeaway_ordering_enabled',
                's.online_payment_enabled as setting_online_payment_enabled',
                's.notice as setting_notice',
            ]);

        if ($row === null) {
            return null;
        }

        return [
            'id' => (int) $row->id,
            'uuid' => (string) $row->uuid,
            'tenant_id' => (int) $row->tenant_id,
            'name' => (string) $row->name,
            'slug' => (string) $row->slug,
            'address' => $row->address,
            'city' => $row->city,
            'phone' => $row->phone,
            'tenant_name' => (string) $row->tenant_name,
            'currency_code' => $this->currency(
                $row->establishment_currency,
                $row->tenant_currency,
            ),
            'settings' => $this->mapSettings($row),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function settingsFor(int $tenantId, int $establishmentId): array
    {
        $row = DB::table('establishment_order_settings')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->first();

        return $this->mapSettings($row);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function saveSettings(int $tenantId, int $establishmentId, array $payload): array
    {
        $existing = DB::table('establishment_order_settings')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->first();

        $notice = trim((string) ($payload['notice'] ?? ''));

        $values = [
            'is_enabled' => (bool) ($payload['is_enabled'] ?? false),
            'table_ordering_enabled' => (bool) ($payload['table_ordering_enabled'] ?? false),
            'counter_ordering_enabled' => (bool) ($payload['counter_ordering_enabled'] ?? false),
            'takeaway_ordering_enabled' => (bool) ($payload['takeaway_ordering_enabled'] ?? false),
            'online_payment_enabled' => (bool) ($payload['online_payment_enabled'] ?? false),
            'notice' => $notice === '' ? null : mb_substr($notice, 0, 500),
            'updated_at' => now(),
        ];

        if ($existing === null) {
            DB::table('establishment_order_settings')->insert($values + [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'created_at' => now(),
            ]);
        } else {
            DB::table('establishment_order_settings')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->update($values);
        }

        $this->audit->log(
            'order_request.settings_updated',
            null,
            [
                'is_enabled' => (bool) ($existing->is_enabled ?? false),
                'table_ordering_enabled' => (bool) ($existing->table_ordering_enabled ?? true),
                'counter_ordering_enabled' => (bool) ($existing->counter_ordering_enabled ?? true),
                'takeaway_ordering_enabled' => (bool) ($existing->takeaway_ordering_enabled ?? true),
                'online_payment_enabled' => (bool) ($existing->online_payment_enabled ?? false),
            ],
            [
                'is_enabled' => $values['is_enabled'],
                'table_ordering_enabled' => $values['table_ordering_enabled'],
                'counter_ordering_enabled' => $values['counter_ordering_enabled'],
                'takeaway_ordering_enabled' => $values['takeaway_ordering_enabled'],
                'online_payment_enabled' => $values['online_payment_enabled'],
            ],
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
            ],
            'Configuration de la commande publique mise à jour.',
        );

        return $this->settingsFor($tenantId, $establishmentId);
    }

    /**
     * @return array{id: int, code: string, name: string, status: string, current_order_id: int|null}|null
     */
    public function tableByToken(int $tenantId, int $establishmentId, string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        $table = DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('public_token', $token)
            ->where('is_active', true)
            ->first(['id', 'code', 'name', 'status', 'current_order_id']);

        if ($table === null) {
            return null;
        }

        return [
            'id' => (int) $table->id,
            'code' => (string) $table->code,
            'name' => (string) $table->name,
            'status' => (string) $table->status,
            'current_order_id' => $table->current_order_id === null
                ? null
                : (int) $table->current_order_id,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function menuFor(int $tenantId, int $establishmentId, string $currencyCode): array
    {
        $categories = DB::table('categories')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'sort_order'])
            ->map(fn ($category): array => [
                'id' => (int) $category->id,
                'name' => (string) $category->name,
                'slug' => (string) $category->slug,
                'sort_order' => (int) $category->sort_order,
            ])
            ->all();

        $products = DB::table('products as p')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->join('units as u', 'u.id', '=', 'p.base_unit_id')
            ->where('p.tenant_id', $tenantId)
            ->where('p.is_active', true)
            ->whereNull('p.deleted_at')
            ->where(function ($query): void {
                $query->whereNull('p.category_id')->orWhere('c.is_active', true);
            })
            ->orderBy('c.sort_order')
            ->orderBy('p.name')
            ->get([
                'p.id',
                'p.category_id',
                'p.name',
                'p.description',
                'p.image_path',
                'p.is_service',
                'p.track_stock',
                'c.name as category_name',
                'u.code as unit_code',
            ]);

        $variantRows = DB::table('product_variants')
            ->where('tenant_id', $tenantId)
            ->where('is_active', true)
            ->whereIn('product_id', $products->pluck('id')->all())
            ->orderBy('name')
            ->get(['id', 'product_id', 'name'])
            ->groupBy('product_id');

        $rows = [];

        foreach ($products as $product) {
            $productId = (int) $product->id;
            $basePrice = $this->prices->resolve(
                $tenantId,
                $productId,
                null,
                $establishmentId,
                $currencyCode,
            );
            $baseAvailability = $this->availability->resolve(
                $tenantId,
                $establishmentId,
                $productId,
            );

            $variants = [];

            foreach ($variantRows->get($productId, collect()) as $variant) {
                $variantPrice = $this->prices->resolve(
                    $tenantId,
                    $productId,
                    (int) $variant->id,
                    $establishmentId,
                    $currencyCode,
                );

                if ($variantPrice === null) {
                    continue;
                }

                $variantAvailability = $this->availability->resolve(
                    $tenantId,
                    $establishmentId,
                    $productId,
                    (int) $variant->id,
                );

                $variants[] = [
                    'id' => (int) $variant->id,
                    'name' => (string) $variant->name,
                    'price_minor' => (int) $variantPrice['price_minor'],
                    'is_available' => (bool) $variantAvailability['is_available'],
                    'reason' => $variantAvailability['reason'],
                ];
            }

            $lowestVariantPrice = $variants === []
                ? null
                : min(array_column($variants, 'price_minor'));

            if ($basePrice === null && $lowestVariantPrice === null) {
                continue;
            }

            $hasBasePrice = $basePrice !== null;
            $availableVariant = collect($variants)->contains(fn (array $variant): bool => $variant['is_available']);
            $isAvailable = ($hasBasePrice && (bool) $baseAvailability['is_available'])
                || $availableVariant;

            $rows[] = [
                'id' => $productId,
                'category_id' => $product->category_id === null ? null : (int) $product->category_id,
                'category_name' => $product->category_name ?? 'Menu',
                'name' => (string) $product->name,
                'description' => $product->description,
                'image_url' => $product->image_path === null || $product->image_path === ''
                    ? null
                    : Storage::disk('public')->url($product->image_path),
                'unit_code' => (string) $product->unit_code,
                'price_minor' => $hasBasePrice
                    ? (int) $basePrice['price_minor']
                    : (int) $lowestVariantPrice,
                'requires_variant' => ! $hasBasePrice && $variants !== [],
                'is_available' => $isAvailable,
                'reason' => $isAvailable ? null : $baseAvailability['reason'],
                'variants' => $variants,
            ];
        }

        $groups = [];
        $usedCategoryIds = [];

        foreach ($categories as $category) {
            $categoryProducts = array_values(array_filter(
                $rows,
                fn (array $product): bool => $product['category_id'] === $category['id'],
            ));

            if ($categoryProducts === []) {
                continue;
            }

            $usedCategoryIds[] = $category['id'];
            $groups[] = [
                'id' => $category['id'],
                'name' => $category['name'],
                'slug' => $category['slug'],
                'products' => $categoryProducts,
            ];
        }

        $orphans = array_values(array_filter(
            $rows,
            fn (array $product): bool => $product['category_id'] === null
                || ! in_array($product['category_id'], $usedCategoryIds, true),
        ));

        if ($orphans !== []) {
            $groups[] = [
                'id' => null,
                'name' => 'Menu',
                'slug' => 'menu',
                'products' => $orphans,
            ];
        }

        return $groups;
    }

    /**
     * @param  array{
     *     tenant_id: int,
     *     establishment_id: int,
     *     channel: string,
     *     source?: string,
     *     table_id?: int|null,
     *     customer_name?: string|null,
     *     customer_phone?: string|null,
     *     notes?: string|null,
     *     payment_method?: string,
     *     idempotency_key?: string|null,
     *     currency_code: string,
     *     items: array<int, array{product_id: int, variant_id?: int|null, quantity: float|int|string, notes?: string|null}>
     * }  $payload
     * @return array{id: int, token: string, status: string}
     */
    public function createRequest(array $payload): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $channel = (string) $payload['channel'];
        $currencyCode = strtoupper((string) $payload['currency_code']);
        $items = $payload['items'] ?? [];
        $settings = $this->settingsFor($tenantId, $establishmentId);

        if (! $settings['is_enabled']) {
            throw new RuntimeException('La commande publique est désactivée pour cet établissement.');
        }

        if (! in_array($channel, self::CHANNELS, true)) {
            throw new InvalidArgumentException('Canal de commande invalide.');
        }

        $tableId = ($payload['table_id'] ?? null) === null ? null : (int) $payload['table_id'];

        if ($tableId !== null && ! $settings['table_ordering_enabled']) {
            throw new RuntimeException('La commande depuis une table est désactivée.');
        }

        if ($tableId === null && $channel === 'dine_in' && ! $settings['counter_ordering_enabled']) {
            throw new RuntimeException('La commande au comptoir est désactivée.');
        }

        if ($channel === 'takeaway' && ! $settings['takeaway_ordering_enabled']) {
            throw new RuntimeException('La commande à emporter est désactivée.');
        }

        if ($items === []) {
            throw new InvalidArgumentException('Votre panier est vide.');
        }

        $source = (string) ($payload['source'] ?? ($tableId !== null ? 'qr' : 'web'));

        if (! in_array($source, self::SOURCES, true)) {
            $source = 'web';
        }

        $paymentMethod = (string) ($payload['payment_method'] ?? 'counter');

        if (! in_array($paymentMethod, self::PAYMENT_METHODS, true)) {
            throw new InvalidArgumentException('Mode de paiement invalide.');
        }

        if ($paymentMethod === 'online' && ! $settings['online_payment_enabled']) {
            throw new InvalidArgumentException('Le paiement en ligne n’est pas activé pour cet établissement.');
        }

        if ($paymentMethod === 'online' && ! (bool) config('resto.public_ordering.online_payment_ready', false)) {
            throw new InvalidArgumentException('Le paiement en ligne n’est pas encore disponible. Choisissez le paiement au comptoir.');
        }

        $idempotencyKey = trim((string) ($payload['idempotency_key'] ?? ''));
        $idempotencyKey = $idempotencyKey === '' ? null : mb_substr($idempotencyKey, 0, 64);

        if ($idempotencyKey !== null) {
            $existing = DB::table('order_requests')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('idempotency_key', $idempotencyKey)
                ->first(['id', 'public_token', 'status']);

            if ($existing !== null) {
                return [
                    'id' => (int) $existing->id,
                    'token' => (string) $existing->public_token,
                    'status' => (string) $existing->status,
                ];
            }
        }

        return DB::transaction(function () use (
            $tenantId,
            $establishmentId,
            $channel,
            $source,
            $tableId,
            $currencyCode,
            $items,
            $payload,
            $paymentMethod,
            $idempotencyKey,
        ): array {
            $preparedItems = [];
            $totalMinor = 0;

            foreach ($items as $item) {
                $productId = (int) $item['product_id'];
                $variantId = ($item['variant_id'] ?? null) === null ? null : (int) $item['variant_id'];
                $quantity = round((float) $item['quantity'], 3);

                if ($quantity <= 0 || $quantity > 50) {
                    throw new InvalidArgumentException('Chaque quantité doit être comprise entre 0,001 et 50.');
                }

                $product = DB::table('products')
                    ->where('tenant_id', $tenantId)
                    ->where('id', $productId)
                    ->where('is_active', true)
                    ->whereNull('deleted_at')
                    ->first(['id', 'name', 'base_unit_id']);

                if ($product === null) {
                    throw new InvalidArgumentException('Un produit du panier est introuvable ou indisponible.');
                }

                $variant = null;

                if ($variantId !== null) {
                    $variant = DB::table('product_variants')
                        ->where('tenant_id', $tenantId)
                        ->where('product_id', $productId)
                        ->where('id', $variantId)
                        ->where('is_active', true)
                        ->first(['id', 'name']);

                    if ($variant === null) {
                        throw new InvalidArgumentException('Une variante du panier est invalide.');
                    }
                }

                $availability = $this->availability->resolve(
                    $tenantId,
                    $establishmentId,
                    $productId,
                    $variantId,
                    $quantity,
                );

                if (! $availability['is_available']) {
                    throw new ProductUnavailableException((string) $availability['reason'], [
                        'tenant_id' => $tenantId,
                        'establishment_id' => $establishmentId,
                        'product_id' => $productId,
                        'variant_id' => $variantId,
                    ]);
                }

                $price = $this->prices->resolve(
                    $tenantId,
                    $productId,
                    $variantId,
                    $establishmentId,
                    $currencyCode,
                );

                if ($price === null) {
                    throw new InvalidArgumentException(sprintf(
                        'Aucun prix actif pour « %s ».',
                        $product->name,
                    ));
                }

                $unitPriceMinor = (int) $price['price_minor'];
                $lineTotalMinor = (int) round($unitPriceMinor * $quantity, 0, PHP_ROUND_HALF_UP);
                $totalMinor += $lineTotalMinor;
                $notes = trim((string) ($item['notes'] ?? ''));

                $preparedItems[] = [
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'variant_id' => $variantId,
                    'unit_id' => (int) $product->base_unit_id,
                    'product_name' => mb_substr((string) $product->name, 0, 160),
                    'variant_name' => $variant === null ? null : mb_substr((string) $variant->name, 0, 120),
                    'quantity' => $quantity,
                    'unit_price_minor' => $unitPriceMinor,
                    'total_minor' => $lineTotalMinor,
                    'notes' => $notes === '' ? null : mb_substr($notes, 0, 1000),
                ];
            }

            $token = Str::random(48);
            $notes = trim((string) ($payload['notes'] ?? ''));
            $requestId = (int) DB::table('order_requests')->insertGetId([
                'uuid' => (string) Str::uuid(),
                'public_token' => $token,
                'idempotency_key' => $idempotencyKey,
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'dining_table_id' => $tableId,
                'channel' => $channel,
                'source' => $source,
                'status' => 'pending',
                'customer_name' => $this->nullableLimited($payload['customer_name'] ?? null, 120),
                'customer_phone' => $this->nullableLimited($payload['customer_phone'] ?? null, 30),
                'notes' => $notes === '' ? null : mb_substr($notes, 0, 1000),
                'total_minor' => $totalMinor,
                'currency_code' => $currencyCode,
                'payment_method' => $paymentMethod,
                'payment_status' => $paymentMethod === 'online' ? 'pending' : 'unpaid',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($preparedItems as $preparedItem) {
                DB::table('order_request_items')->insert($preparedItem + [
                    'order_request_id' => $requestId,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            }

            $this->audit->log(
                'order_request.created',
                null,
                [],
                [
                    'order_request_id' => $requestId,
                    'status' => 'pending',
                    'total_minor' => $totalMinor,
                    'channel' => $channel,
                    'source' => $source,
                    'table_id' => $tableId,
                ],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_request_id' => $requestId,
                ],
                'Demande de commande publique reçue.',
            );

            return ['id' => $requestId, 'token' => $token, 'status' => 'pending'];
        });
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function pendingRequests(int $tenantId, int $establishmentId): array
    {
        $rows = DB::table('order_requests as r')
            ->leftJoin('dining_tables as t', function ($join): void {
                $join->on('t.id', '=', 'r.dining_table_id')
                    ->on('t.tenant_id', '=', 'r.tenant_id');
            })
            ->where('r.tenant_id', $tenantId)
            ->where('r.establishment_id', $establishmentId)
            ->where('r.status', 'pending')
            ->orderBy('r.id')
            ->get([
                'r.id',
                'r.channel',
                'r.source',
                'r.status',
                'r.customer_name',
                'r.customer_phone',
                'r.notes',
                'r.total_minor',
                'r.currency_code',
                'r.payment_method',
                'r.payment_status',
                'r.created_at',
                't.code as table_code',
                't.name as table_name',
            ]);

        $items = DB::table('order_request_items')
            ->where('tenant_id', $tenantId)
            ->whereIn('order_request_id', $rows->pluck('id')->all())
            ->orderBy('id')
            ->get([
                'order_request_id',
                'product_name',
                'variant_name',
                'quantity',
                'unit_price_minor',
                'total_minor',
                'notes',
            ])
            ->groupBy('order_request_id');

        return $rows->map(fn ($row): array => [
            'id' => (int) $row->id,
            'channel' => (string) $row->channel,
            'source' => (string) $row->source,
            'status' => (string) $row->status,
            'customer_name' => $row->customer_name,
            'customer_phone' => $row->customer_phone,
            'notes' => $row->notes,
            'total_minor' => (int) $row->total_minor,
            'currency_code' => (string) $row->currency_code,
            'payment_method' => (string) $row->payment_method,
            'payment_status' => (string) $row->payment_status,
            'table_code' => $row->table_code,
            'table_name' => $row->table_name,
            'created_at' => $row->created_at,
            'items' => $items->get((int) $row->id, collect())->map(fn ($item): array => [
                'product_name' => (string) $item->product_name,
                'variant_name' => $item->variant_name,
                'quantity' => (float) $item->quantity,
                'unit_price_minor' => (int) $item->unit_price_minor,
                'total_minor' => (int) $item->total_minor,
                'notes' => $item->notes,
            ])->all(),
        ])->all();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findRequestByToken(int $tenantId, int $establishmentId, string $token): ?array
    {
        $row = DB::table('order_requests as r')
            ->leftJoin('dining_tables as t', function ($join): void {
                $join->on('t.id', '=', 'r.dining_table_id')
                    ->on('t.tenant_id', '=', 'r.tenant_id');
            })
            ->leftJoin('orders as o', 'o.id', '=', 'r.accepted_order_id')
            ->where('r.tenant_id', $tenantId)
            ->where('r.establishment_id', $establishmentId)
            ->where('r.public_token', $token)
            ->first([
                'r.id',
                'r.channel',
                'r.source',
                'r.status',
                'r.customer_name',
                'r.customer_phone',
                'r.notes',
                'r.total_minor',
                'r.currency_code',
                'r.payment_method',
                'r.payment_status',
                'r.created_at',
                'r.accepted_at',
                'r.rejected_at',
                'r.rejection_reason',
                'o.number as order_number',
                't.code as table_code',
                't.name as table_name',
            ]);

        if ($row === null) {
            return null;
        }

        $items = DB::table('order_request_items')
            ->where('tenant_id', $tenantId)
            ->where('order_request_id', (int) $row->id)
            ->orderBy('id')
            ->get([
                'product_name',
                'variant_name',
                'quantity',
                'unit_price_minor',
                'total_minor',
                'notes',
            ])
            ->map(fn ($item): array => [
                'product_name' => (string) $item->product_name,
                'variant_name' => $item->variant_name,
                'quantity' => (float) $item->quantity,
                'unit_price_minor' => (int) $item->unit_price_minor,
                'total_minor' => (int) $item->total_minor,
                'notes' => $item->notes,
            ])
            ->all();

        return [
            'id' => (int) $row->id,
            'channel' => (string) $row->channel,
            'source' => (string) $row->source,
            'status' => (string) $row->status,
            'customer_name' => $row->customer_name,
            'customer_phone' => $row->customer_phone,
            'notes' => $row->notes,
            'total_minor' => (int) $row->total_minor,
            'currency_code' => (string) $row->currency_code,
            'payment_method' => (string) $row->payment_method,
            'payment_status' => (string) $row->payment_status,
            'table_code' => $row->table_code,
            'table_name' => $row->table_name,
            'order_number' => $row->order_number,
            'created_at' => $row->created_at,
            'accepted_at' => $row->accepted_at,
            'rejected_at' => $row->rejected_at,
            'rejection_reason' => $row->rejection_reason,
            'items' => $items,
        ];
    }

    /**
     * @return array{order_id: int, number: string, table_assigned: bool}
     */
    public function accept(int $tenantId, int $establishmentId, int $requestId, int $userId): array
    {
        return DB::transaction(function () use ($tenantId, $establishmentId, $requestId, $userId): array {
            $request = DB::table('order_requests')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('id', $requestId)
                ->lockForUpdate()
                ->first();

            if ($request === null) {
                throw new RuntimeException('Demande de commande introuvable.');
            }

            if ((string) $request->status !== 'pending') {
                throw new InvalidArgumentException('Cette demande a déjà été traitée.');
            }

            $items = DB::table('order_request_items')
                ->where('tenant_id', $tenantId)
                ->where('order_request_id', $requestId)
                ->orderBy('id')
                ->get(['product_id', 'variant_id', 'unit_id', 'quantity', 'notes']);

            if ($items->isEmpty()) {
                throw new RuntimeException('Cette demande ne contient aucune ligne.');
            }

            $tableId = null;

            if ($request->dining_table_id !== null) {
                $table = DB::table('dining_tables')
                    ->where('tenant_id', $tenantId)
                    ->where('establishment_id', $establishmentId)
                    ->where('id', (int) $request->dining_table_id)
                    ->lockForUpdate()
                    ->first(['id', 'status', 'current_order_id', 'is_active']);

                $isAssignable = $table !== null
                    && (bool) $table->is_active
                    && in_array((string) $table->status, ['free', 'cleaning'], true)
                    && $table->current_order_id === null;

                $tableId = $isAssignable ? (int) $table->id : null;
            }

            $created = $this->orders->create([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'created_by' => $userId,
                'currency_code' => (string) $request->currency_code,
                'channel' => (string) $request->channel,
                'customer_name' => $request->customer_name,
                'table_id' => $tableId,
                'items' => $items->map(fn ($item): array => [
                    'product_id' => (int) $item->product_id,
                    'variant_id' => $item->variant_id === null ? null : (int) $item->variant_id,
                    'unit_id' => $item->unit_id === null ? null : (int) $item->unit_id,
                    'quantity' => (float) $item->quantity,
                    'notes' => $item->notes,
                ])->all(),
            ]);

            $this->orders->send($tenantId, $establishmentId, $created['order_id'], $userId, [
                'source' => 'public_order_request',
                'order_request_id' => $requestId,
                'requested_table_id' => $request->dining_table_id === null ? null : (int) $request->dining_table_id,
                'table_assigned' => $tableId !== null,
            ]);

            DB::table('order_requests')
                ->where('tenant_id', $tenantId)
                ->where('id', $requestId)
                ->update([
                    'status' => 'accepted',
                    'accepted_order_id' => $created['order_id'],
                    'accepted_by' => $userId,
                    'accepted_at' => now(),
                    'updated_at' => now(),
                ]);

            $this->audit->log(
                'order_request.accepted',
                null,
                ['status' => 'pending'],
                ['status' => 'accepted', 'order_id' => $created['order_id']],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_request_id' => $requestId,
                    'order_id' => $created['order_id'],
                    'requested_table_id' => $request->dining_table_id === null ? null : (int) $request->dining_table_id,
                    'table_assigned' => $tableId !== null,
                ],
                sprintf('Demande publique acceptée et transformée en commande %s.', $created['number']),
            );

            return [
                'order_id' => (int) $created['order_id'],
                'number' => (string) $created['number'],
                'table_assigned' => $tableId !== null,
            ];
        });
    }

    public function reject(int $tenantId, int $establishmentId, int $requestId, int $userId, string $reason): void
    {
        DB::transaction(function () use ($tenantId, $establishmentId, $requestId, $userId, $reason): void {
            $request = DB::table('order_requests')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('id', $requestId)
                ->lockForUpdate()
                ->first();

            if ($request === null) {
                throw new RuntimeException('Demande de commande introuvable.');
            }

            if ((string) $request->status !== 'pending') {
                throw new InvalidArgumentException('Cette demande a déjà été traitée.');
            }

            $reason = trim($reason) === '' ? 'Demande refusée par le personnel.' : mb_substr(trim($reason), 0, 240);

            DB::table('order_requests')
                ->where('tenant_id', $tenantId)
                ->where('id', $requestId)
                ->update([
                    'status' => 'rejected',
                    'rejected_at' => now(),
                    'rejection_reason' => $reason,
                    'updated_at' => now(),
                ]);

            $this->audit->log(
                'order_request.rejected',
                null,
                ['status' => 'pending'],
                ['status' => 'rejected', 'reason' => $reason],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_request_id' => $requestId,
                    'rejected_by' => $userId,
                ],
                'Demande publique refusée.',
            );
        });
    }

    public function ensureTableToken(int $tenantId, int $establishmentId, int $tableId): ?string
    {
        $table = DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $tableId)
            ->first(['id', 'public_token']);

        if ($table === null) {
            return null;
        }

        if ($table->public_token !== null && $table->public_token !== '') {
            return (string) $table->public_token;
        }

        $token = Str::random(48);

        DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('id', $tableId)
            ->update(['public_token' => $token, 'updated_at' => now()]);

        return $token;
    }

    /**
     * @return array<string, mixed>
     */
    private function mapSettings(?object $row): array
    {
        if ($row === null) {
            return [
                'is_enabled' => false,
                'table_ordering_enabled' => true,
                'counter_ordering_enabled' => true,
                'takeaway_ordering_enabled' => true,
                'online_payment_enabled' => false,
                'notice' => null,
            ];
        }

        $isEnabled = property_exists($row, 'setting_is_enabled')
            ? $row->setting_is_enabled
            : ($row->is_enabled ?? false);

        return [
            'is_enabled' => (bool) $isEnabled,
            'table_ordering_enabled' => (bool) (property_exists($row, 'setting_table_ordering_enabled')
                ? $row->setting_table_ordering_enabled
                : ($row->table_ordering_enabled ?? true)),
            'counter_ordering_enabled' => (bool) (property_exists($row, 'setting_counter_ordering_enabled')
                ? $row->setting_counter_ordering_enabled
                : ($row->counter_ordering_enabled ?? true)),
            'takeaway_ordering_enabled' => (bool) (property_exists($row, 'setting_takeaway_ordering_enabled')
                ? $row->setting_takeaway_ordering_enabled
                : ($row->takeaway_ordering_enabled ?? true)),
            'online_payment_enabled' => (bool) (property_exists($row, 'setting_online_payment_enabled')
                ? $row->setting_online_payment_enabled
                : ($row->online_payment_enabled ?? false)),
            'notice' => property_exists($row, 'setting_notice')
                ? $row->setting_notice
                : ($row->notice ?? null),
        ];
    }

    private function currency(mixed $establishmentCurrency, mixed $tenantCurrency): string
    {
        $currency = trim((string) ($establishmentCurrency ?? ''));

        if ($currency === '') {
            $currency = trim((string) ($tenantCurrency ?? ''));
        }

        if ($currency === '') {
            $currency = (string) config('resto.currency.code');
        }

        return strtoupper($currency);
    }

    private function nullableLimited(mixed $value, int $limit): ?string
    {
        $value = trim((string) ($value ?? ''));

        return $value === '' ? null : mb_substr($value, 0, $limit);
    }
}
