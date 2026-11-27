<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\EstablishmentType;
use App\Enums\MembershipStatus;
use App\Enums\TenantStatus;
use App\Enums\UserStatus;
use App\Models\Establishment;
use App\Models\Permission;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserEstablishmentRole;
use App\Support\Catalog\CatalogKeys;
use App\Support\Recipes\RecipeService;
use App\Support\Service\NotificationService;
use App\Support\Service\ReportService;
use App\Support\Stocks\StockMovementService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

/**
 * Jeu de démonstration local. Ne s'exécute jamais en production.
 * Les identifiants sont volontairement documentés pour le développement.
 */
class DemoTenantSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing']) || ! config('resto.demo.enabled')) {
            return;
        }

        $context = app(TenantContext::class);
        $password = (string) (config('resto.demo.password') ?: 'Demo1234!');

        $context->bypass(function () use ($password): void {
            $tenant = Tenant::query()->updateOrCreate(
                ['slug' => 'le-baobab'],
                [
                    'name' => 'Le Baobab',
                    'legal_name' => 'Le Baobab Restauration SARL',
                    'email' => 'contact@lebaobab.test',
                    'phone' => '+225 27 22 00 00 00',
                    'country_code' => 'CI',
                    'currency' => 'XOF',
                    'timezone' => 'Africa/Abidjan',
                    'locale' => 'fr',
                    'status' => TenantStatus::Active->value,
                    'plan_code' => 'pro',
                    'trial_ends_at' => now()->addDays(14),
                ],
            );

            $plateau = Establishment::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'slug' => 'le-baobab-plateau'],
                [
                    'name' => 'Le Baobab — Plateau',
                    'code' => 'BAO-PLT',
                    'type' => EstablishmentType::Restaurant->value,
                    'address' => 'Boulevard Lagunaire, Plateau',
                    'city' => 'Abidjan',
                    'country_code' => 'CI',
                    'phone' => '+225 27 22 00 00 01',
                    'email' => 'plateau@lebaobab.test',
                    'timezone' => 'Africa/Abidjan',
                    'currency' => 'XOF',
                    'is_active' => true,
                    'opened_at' => now()->subMonths(18),
                ],
            );

            $cocody = Establishment::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'slug' => 'le-baobab-cocody'],
                [
                    'name' => 'Le Baobab — Cocody',
                    'code' => 'BAO-COC',
                    'type' => EstablishmentType::Lounge->value,
                    'address' => 'Rue des Jardins, Cocody',
                    'city' => 'Abidjan',
                    'country_code' => 'CI',
                    'phone' => '+225 27 22 00 00 02',
                    'email' => 'cocody@lebaobab.test',
                    'timezone' => 'Africa/Abidjan',
                    'currency' => 'XOF',
                    'is_active' => true,
                    'opened_at' => now()->subMonths(9),
                ],
            );

            $owner = $this->user('Awa Koné', 'owner@resto.test', $password);
            $manager = $this->user('Yao Kouassi', 'manager@resto.test', $password);
            $cashier = $this->user('Fatou Diallo', 'cashier@resto.test', $password);

            $roles = $this->rolesFor($tenant);

            $this->membership($tenant, $owner, true);
            $this->membership($tenant, $manager, false);
            $this->membership($tenant, $cashier, false);

            foreach ([$plateau, $cocody] as $establishment) {
                $this->assign($tenant, $owner, $establishment, $roles['owner']);
            }

            $this->assign($tenant, $manager, $plateau, $roles['manager']);
            $this->assign($tenant, $manager, $cocody, $roles['manager']);
            $this->assign($tenant, $cashier, $plateau, $roles['cashier']);

            $this->seedCatalog($tenant, $plateau, $manager);
            $this->seedPhaseSix($tenant, $plateau, $manager);
            $this->seedPhaseSeven($tenant, $plateau, $manager);
            $this->seedPhaseEight($tenant, $plateau);
            $this->seedPhaseNine($tenant, $plateau, $cashier);
            $this->seedPhaseTen($tenant, $plateau, $manager);
            $this->seedPhaseEleven($tenant, $plateau, $manager, $cashier);
            $this->seedFinance($tenant, $plateau, $manager);
        });
    }

    /**
     * Jeu de démonstration Phase 7. Zones, tables, affectations et commande
     * utilisent des clés fixes : une seconde exécution ne duplique aucune ligne.
     */
    private function seedPhaseSeven(Tenant $tenant, Establishment $establishment, User $manager): void
    {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $managerId = (int) $manager->id;
        $stamp = Carbon::parse('2026-01-06 12:00:00');

        foreach ([
            ['SALLE-DEMO', 'Salle démonstration', 10],
            ['TERRASSE-DEMO', 'Terrasse démonstration', 20],
        ] as [$slug, $name, $sortOrder]) {
            DB::table('service_zones')->updateOrInsert(
                ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId, 'slug' => $slug],
                [
                    'name' => $name,
                    'sort_order' => $sortOrder,
                    'is_active' => true,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        $salleId = (int) DB::table('service_zones')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('slug', 'SALLE-DEMO')
            ->value('id');
        $terrasseId = (int) DB::table('service_zones')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('slug', 'TERRASSE-DEMO')
            ->value('id');

        foreach ([
            ['T01', $salleId, 2],
            ['T02', $salleId, 4],
            ['T03', $salleId, 2],
            ['T04', $salleId, 4],
            ['T05', $terrasseId, 4],
            ['T06', $terrasseId, 6],
        ] as [$code, $zoneId, $capacity]) {
            DB::table('dining_tables')->updateOrInsert(
                ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId, 'code' => $code],
                [
                    'zone_id' => $zoneId,
                    'name' => 'Table '.$code,
                    'capacity' => $capacity,
                    'shape' => 'rect',
                    'status' => 'free',
                    'is_active' => true,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        DB::table('table_groups')->updateOrInsert(
            ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId, 'name' => 'Groupe démonstration'],
            [
                'created_by' => $managerId,
                'closed_at' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $groupId = (int) DB::table('table_groups')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('name', 'Groupe démonstration')
            ->value('id');

        DB::table('orders')->updateOrInsert(
            ['tenant_id' => $tenantId, 'establishment_id' => $establishmentId, 'number' => 'CMD-DEMO-0001'],
            [
                'channel' => 'dine_in',
                'status' => 'preparing',
                'customer_name' => 'Service démonstration',
                'total_minor' => 3000,
                'currency_code' => 'XOF',
                'created_by' => $managerId,
                'assigned_server_id' => $managerId,
                'placed_at' => $stamp,
                'served_at' => null,
                'stock_reserved_at' => null,
                'stock_reservation_details' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $orderId = (int) DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('number', 'CMD-DEMO-0001')
            ->value('id');

        $dishId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', 'attieke-poisson')->value('id');
        $coffeeId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', 'cafe')->value('id');
        $recipeVersionId = (int) DB::table('recipe_versions')->where('tenant_id', $tenantId)->where('version', 1)->value('id');
        $recipeSnapshotId = $recipeVersionId > 0
            ? (int) DB::table('recipe_snapshots')->where('tenant_id', $tenantId)->where('recipe_version_id', $recipeVersionId)->value('id')
            : 0;

        foreach ([
            [$dishId, 'Attiéké poisson', 1, 2200, 'Sans piment'],
            [$coffeeId, 'Café', 1, 800, null],
        ] as [$productId, $productName, $quantity, $priceMinor, $notes]) {
            DB::table('order_items')->updateOrInsert(
                ['tenant_id' => $tenantId, 'order_id' => $orderId, 'product_id' => $productId],
                [
                    'variant_id' => null,
                    'unit_id' => (int) $this->unitId('PC'),
                    'recipe_version_id' => $recipeVersionId > 0 ? $recipeVersionId : null,
                    'recipe_snapshot_id' => $recipeSnapshotId > 0 ? $recipeSnapshotId : null,
                    'product_name' => $productName,
                    'quantity' => $quantity,
                    'unit_price_minor' => $priceMinor,
                    'total_minor' => $priceMinor * $quantity,
                    'notes' => $notes,
                    'status' => 'preparing',
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        foreach ([
            [null, 'pending'],
            ['pending', 'sent'],
            ['sent', 'preparing'],
        ] as [$fromStatus, $toStatus]) {
            DB::table('order_status_history')->updateOrInsert(
                ['tenant_id' => $tenantId, 'order_id' => $orderId, 'to_status' => $toStatus],
                [
                    'from_status' => $fromStatus,
                    'changed_by' => $managerId,
                    'changed_at' => $stamp,
                    'metadata' => json_encode(['source' => 'demo'], JSON_THROW_ON_ERROR),
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        DB::table('kitchen_tickets')->updateOrInsert(
            ['tenant_id' => $tenantId, 'order_id' => $orderId],
            [
                'station' => 'Cuisine chaude',
                'status' => 'preparing',
                'assigned_to' => null,
                'started_at' => $stamp,
                'ready_at' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );

        foreach (['T01', 'T02'] as $code) {
            $tableId = (int) DB::table('dining_tables')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('code', $code)
                ->value('id');

            DB::table('dining_tables')->where('id', $tableId)->update([
                'status' => 'preparing',
                'current_order_id' => $code === 'T01' ? $orderId : null,
                'updated_at' => $stamp,
            ]);

            if (! DB::table('table_assignments')
                ->where('tenant_id', $tenantId)
                ->where('order_id', $orderId)
                ->where('dining_table_id', $tableId)
                ->exists()) {
                DB::table('table_assignments')->insert([
                    'tenant_id' => $tenantId,
                    'order_id' => $orderId,
                    'dining_table_id' => $tableId,
                    'table_group_id' => $groupId,
                    'assigned_at' => $stamp,
                    'released_at' => null,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
            }
        }
    }

    /**
     * Jeu de démonstration Phase 8. Les bons et leurs lignes utilisent des
     * clés fixes : un second passage met à jour les mêmes enregistrements.
     */
    private function seedPhaseEight(Tenant $tenant, Establishment $establishment): void
    {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $stamp = Carbon::now()->subMinutes(10);

        DB::table('preparation_stations')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'code' => 'BAR',
            ],
            [
                'name' => 'Bar démonstration',
                'kind' => 'bar',
                'is_active' => true,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );

        $kitchenId = (int) DB::table('preparation_stations')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('code', 'CUISINE')
            ->value('id');
        $barId = (int) DB::table('preparation_stations')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('code', 'BAR')
            ->value('id');

        $dishId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', 'attieke-poisson')->value('id');
        $coffeeId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', 'cafe')->value('id');

        foreach ([[$dishId, $kitchenId], [$coffeeId, $barId]] as [$productId, $stationId]) {
            DB::table('product_stations')->updateOrInsert(
                [
                    'tenant_id' => $tenantId,
                    'product_id' => $productId,
                    'station_id' => $stationId,
                ],
                [
                    'is_primary' => true,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        $orderId = (int) DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('number', 'CMD-DEMO-0001')
            ->value('id');
        $dishItemId = (int) DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId)
            ->where('product_id', $dishId)
            ->value('id');
        $coffeeItemId = (int) DB::table('order_items')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId)
            ->where('product_id', $coffeeId)
            ->value('id');

        $tickets = [
            [
                'station_id' => $kitchenId,
                'number' => 'BON-2026-00001',
                'status' => 'preparing',
                'received_at' => $stamp,
                'started_at' => $stamp->copy()->addMinute(),
                'ready_at' => null,
                'item_id' => $dishItemId,
                'item_status' => 'preparing',
            ],
            [
                'station_id' => $barId,
                'number' => 'BON-2026-00002',
                'status' => 'ready',
                'received_at' => $stamp,
                'started_at' => $stamp->copy()->addMinutes(2),
                'ready_at' => $stamp->copy()->addMinutes(5),
                'item_id' => $coffeeItemId,
                'item_status' => 'ready',
            ],
        ];

        foreach ($tickets as $ticket) {
            DB::table('station_tickets')->updateOrInsert(
                [
                    'tenant_id' => $tenantId,
                    'station_id' => $ticket['station_id'],
                    'number' => $ticket['number'],
                ],
                [
                    'order_id' => $orderId,
                    'status' => $ticket['status'],
                    'assigned_to' => null,
                    'received_at' => $ticket['received_at'],
                    'started_at' => $ticket['started_at'],
                    'ready_at' => $ticket['ready_at'],
                    'handed_at' => null,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );

            $ticketId = (int) DB::table('station_tickets')
                ->where('tenant_id', $tenantId)
                ->where('station_id', $ticket['station_id'])
                ->where('number', $ticket['number'])
                ->value('id');

            DB::table('station_ticket_items')->updateOrInsert(
                [
                    'tenant_id' => $tenantId,
                    'station_ticket_id' => $ticketId,
                    'order_item_id' => $ticket['item_id'],
                ],
                [
                    'quantity' => 1,
                    'status' => $ticket['item_status'],
                    'notes' => null,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        DB::table('document_sequences')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'type' => 'station_ticket',
                'year' => 2026,
            ],
            [
                'last_number' => 2,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
    }

    /**
     * Jeu de démonstration Phase 9. Toutes les clés sont fixes : une seconde
     * exécution met à jour les mêmes sessions, ventes et documents sans
     * doubler les paiements ni les mouvements de caisse. Les montants sont en
     * unités mineures XOF et le paiement Mobile Money reste volontairement
     * en attente pour montrer qu'il n'est pas compté comme encaissé.
     */
    private function seedPhaseNine(Tenant $tenant, Establishment $establishment, User $cashier): void
    {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $cashierId = (int) $cashier->id;
        $stamp = Carbon::parse('2026-01-07 08:00:00');
        $coffeeId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', 'cafe')->value('id');

        foreach (['cash_session', 'receipt', 'refund'] as $type) {
            DB::table('document_sequences')->updateOrInsert(
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'type' => $type,
                    'year' => 2026,
                ],
                [
                    'last_number' => 1,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        DB::table('cash_sessions')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'reference' => 'CS-2026-00001',
            ],
            [
                'opened_by' => $cashierId,
                'closed_by' => null,
                'opening_balance_minor' => 10000,
                'theoretical_balance_minor' => 10500,
                'counted_balance_minor' => null,
                'difference_minor' => 0,
                'currency_code' => 'XOF',
                'status' => 'open',
                'opened_at' => $stamp,
                'closed_at' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $cashSessionId = (int) DB::table('cash_sessions')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('reference', 'CS-2026-00001')
            ->value('id');

        DB::table('sales')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'number' => 'VTE-DEMO-0001',
            ],
            [
                'establishment_id' => $establishmentId,
                'order_id' => null,
                'status' => 'validated',
                'currency_code' => 'XOF',
                'exchange_rate' => 1,
                'subtotal_minor' => 800,
                'tax_minor' => 0,
                'discount_minor' => 0,
                'total_minor' => 800,
                'idempotency_key' => 'demo:sale:0001',
                'created_by' => $cashierId,
                'validated_at' => $stamp->copy()->addMinutes(5),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $validatedSaleId = (int) DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('number', 'VTE-DEMO-0001')
            ->value('id');
        $this->upsertDemoSaleItem($tenantId, $validatedSaleId, $coffeeId, $stamp);

        DB::table('sales')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'number' => 'VTE-DEMO-0002',
            ],
            [
                'establishment_id' => $establishmentId,
                'order_id' => null,
                'status' => 'draft',
                'currency_code' => 'XOF',
                'exchange_rate' => 1,
                'subtotal_minor' => 800,
                'tax_minor' => 0,
                'discount_minor' => 0,
                'total_minor' => 800,
                'idempotency_key' => 'demo:sale:0002',
                'created_by' => $cashierId,
                'validated_at' => null,
                'created_at' => $stamp->copy()->addMinutes(10),
                'updated_at' => $stamp->copy()->addMinutes(10),
            ],
        );
        $draftSaleId = (int) DB::table('sales')
            ->where('tenant_id', $tenantId)
            ->where('number', 'VTE-DEMO-0002')
            ->value('id');
        $this->upsertDemoSaleItem($tenantId, $draftSaleId, $coffeeId, $stamp->copy()->addMinutes(10));

        $cashPaymentId = (int) DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->where('sale_id', $validatedSaleId)
            ->where('method', 'cash')
            ->value('id');
        $cashPayment = [
            'tenant_id' => $tenantId,
            'sale_id' => $validatedSaleId,
            'method' => 'cash',
            'amount_minor' => 500,
            'currency_code' => 'XOF',
            'exchange_rate' => 1,
            'status' => 'confirmed',
            'provider_reference' => null,
            'confirmed_at' => $stamp->copy()->addMinutes(5),
            'created_at' => $stamp,
            'updated_at' => $stamp,
        ];

        if ($cashPaymentId === 0) {
            $cashPaymentId = (int) DB::table('payments')->insertGetId($cashPayment);
        } else {
            DB::table('payments')->where('id', $cashPaymentId)->update($cashPayment);
        }

        DB::table('payments')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'provider_reference' => 'MM-DEMO-0001',
            ],
            [
                'sale_id' => $validatedSaleId,
                'method' => 'mobile_money',
                'amount_minor' => 300,
                'currency_code' => 'XOF',
                'exchange_rate' => 1,
                'status' => 'pending',
                'confirmed_at' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $mobilePaymentId = (int) DB::table('payments')
            ->where('tenant_id', $tenantId)
            ->where('provider_reference', 'MM-DEMO-0001')
            ->value('id');

        DB::table('mobile_money_payments')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'provider_reference' => 'MM-DEMO-0001',
            ],
            [
                'payment_id' => $mobilePaymentId,
                'provider' => 'mtn',
                'amount_minor' => 300,
                'currency_code' => 'XOF',
                'status' => 'pending',
                'callback_payload' => null,
                'confirmed_at' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );

        foreach ([[$cashPaymentId, 500], [$mobilePaymentId, 300]] as [$paymentId, $amountMinor]) {
            if (! DB::table('payment_allocations')
                ->where('tenant_id', $tenantId)
                ->where('payment_id', $paymentId)
                ->where('allocation_type', 'sale')
                ->exists()) {
                DB::table('payment_allocations')->insert([
                    'tenant_id' => $tenantId,
                    'sale_id' => $validatedSaleId,
                    'payment_id' => $paymentId,
                    'amount_minor' => $amountMinor,
                    'allocation_type' => 'sale',
                    'metadata' => json_encode(['source' => 'demo'], JSON_THROW_ON_ERROR),
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ]);
            }
        }

        if (! DB::table('cash_movements')
            ->where('tenant_id', $tenantId)
            ->where('cash_session_id', $cashSessionId)
            ->where('reason', 'Vente VTE-DEMO-0001')
            ->exists()) {
            DB::table('cash_movements')->insert([
                'tenant_id' => $tenantId,
                'cash_session_id' => $cashSessionId,
                'type' => 'in',
                'amount_minor' => 500,
                'currency_code' => 'XOF',
                'reason' => 'Vente VTE-DEMO-0001',
                'created_by' => $cashierId,
                'created_at' => $stamp->copy()->addMinutes(5),
                'updated_at' => $stamp->copy()->addMinutes(5),
            ]);
        }

        DB::table('documents')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'type' => 'receipt',
                'number' => 'RCP-2026-00001',
            ],
            [
                'establishment_id' => $establishmentId,
                'status' => 'issued',
                'source_type' => 'sale',
                'source_id' => $validatedSaleId,
                'issued_at' => $stamp->copy()->addMinutes(5),
                'created_by' => $cashierId,
                'metadata' => json_encode([
                    'sale_id' => $validatedSaleId,
                    'sale_number' => 'VTE-DEMO-0001',
                    'currency_code' => 'XOF',
                    'subtotal_minor' => 800,
                    'tax_minor' => 0,
                    'discount_minor' => 0,
                    'total_minor' => 800,
                    'confirmed_minor' => 500,
                    'lines' => [
                        [
                            'label' => 'Café',
                            'quantity' => 1,
                            'total_minor' => 800,
                        ],
                    ],
                ], JSON_THROW_ON_ERROR),
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $documentId = (int) DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('type', 'receipt')
            ->where('number', 'RCP-2026-00001')
            ->value('id');

        DB::table('printers')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'name' => 'Caisse 80mm',
            ],
            [
                'station_id' => null,
                'driver' => 'escpos',
                'connection' => null,
                'paper_size' => '80mm',
                'is_active' => true,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $printerId = (int) DB::table('printers')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('name', 'Caisse 80mm')
            ->value('id');

        if (! DB::table('print_jobs')
            ->where('tenant_id', $tenantId)
            ->where('document_id', $documentId)
            ->where('printer_id', $printerId)
            ->exists()) {
            DB::table('print_jobs')->insert([
                'tenant_id' => $tenantId,
                'printer_id' => $printerId,
                'document_id' => $documentId,
                'status' => 'queued',
                'attempts' => 0,
                'error_message' => null,
                'printed_at' => null,
                'created_at' => $stamp->copy()->addMinutes(5),
                'updated_at' => $stamp->copy()->addMinutes(5),
            ]);
        }
    }

    /**
     * Jeu de démonstration Phase 10. Employés, présences et correction sont
     * identifiés par des clés fixes : un second passage ne duplique aucune
     * pièce et ne réouvre aucune session de caisse.
     */
    private function seedPhaseTen(Tenant $tenant, Establishment $establishment, User $manager): void
    {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $managerId = (int) $manager->id;
        $stamp = Carbon::parse('2026-01-07 07:45:00');

        foreach ([
            ['EMP-DEMO-01', 'Yao Kouassi', 'Gérant', 'manager@resto.test', $managerId],
            ['EMP-DEMO-02', 'Fatou Diallo', 'Caissière', 'cashier@resto.test', null],
        ] as [$number, $name, $position, $email, $userId]) {
            DB::table('employees')->updateOrInsert(
                ['tenant_id' => $tenantId, 'employee_number' => $number],
                [
                    'establishment_id' => $establishmentId,
                    'user_id' => $userId,
                    'name' => $name,
                    'position' => $position,
                    'email' => $email,
                    'phone' => null,
                    'hired_at' => '2026-01-01',
                    'left_at' => null,
                    'status' => 'active',
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        $employeeIds = DB::table('employees')
            ->where('tenant_id', $tenantId)
            ->whereIn('employee_number', ['EMP-DEMO-01', 'EMP-DEMO-02'])
            ->pluck('id', 'employee_number');

        DB::table('attendances')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'employee_id' => (int) $employeeIds->get('EMP-DEMO-01'),
                'work_date' => '2026-01-07',
            ],
            [
                'establishment_id' => $establishmentId,
                'checked_in_at' => $stamp,
                'checked_out_at' => $stamp->copy()->addMinutes(495),
                'worked_minutes' => 495,
                'status' => 'present',
                'notes' => null,
                'created_by' => $managerId,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );

        DB::table('attendances')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'employee_id' => (int) $employeeIds->get('EMP-DEMO-02'),
                'work_date' => '2026-01-07',
            ],
            [
                'establishment_id' => $establishmentId,
                'checked_in_at' => null,
                'checked_out_at' => null,
                'worked_minutes' => 0,
                'status' => 'absent',
                'notes' => 'Absence justifiée démonstration',
                'created_by' => $managerId,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );

        $attendanceId = (int) DB::table('attendances')
            ->where('tenant_id', $tenantId)
            ->where('employee_id', (int) $employeeIds->get('EMP-DEMO-01'))
            ->where('work_date', '2026-01-07')
            ->value('id');

        DB::table('attendance_corrections')->updateOrInsert(
            ['tenant_id' => $tenantId, 'idempotency_key' => 'demo:attendance:0001'],
            [
                'attendance_id' => $attendanceId,
                'employee_id' => (int) $employeeIds->get('EMP-DEMO-01'),
                'establishment_id' => $establishmentId,
                'work_date' => '2026-01-07',
                'previous_worked_minutes' => 480,
                'new_worked_minutes' => 495,
                'delta_minutes' => 15,
                'reason' => 'Correction démonstration heure supplémentaire',
                'corrected_by' => $managerId,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );

        $hasReport = DB::table('documents')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('type', 'report')
            ->exists();

        if (! $hasReport) {
            app(ReportService::class)->generate(
                $tenantId,
                $establishmentId,
                'sales',
                '2026-01-07',
                '2026-01-07',
                'XOF',
                $managerId,
            );
        }
    }

    /**
     * Jeu de démonstration Phase 11. Préférences, notifications et événements
     * de synchronisation utilisent des clés fixes : un second passage ne crée
     * aucun doublon.
     */
    private function seedPhaseEleven(
        Tenant $tenant,
        Establishment $establishment,
        User $manager,
        User $cashier,
    ): void {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $stamp = Carbon::parse('2026-01-08 09:15:00');

        foreach ([
            [$manager, null],
            [$cashier, ['stock_out']],
        ] as [$user, $disabledTypes]) {
            foreach (NotificationService::TYPES as $type) {
                DB::table('notification_preferences')->updateOrInsert(
                    [
                        'tenant_id' => $tenantId,
                        'user_id' => (int) $user->id,
                        'type' => $type,
                        'channel' => 'in_app',
                    ],
                    [
                        'enabled' => ! in_array($type, $disabledTypes ?? [], true),
                        'created_at' => $stamp,
                        'updated_at' => $stamp,
                    ],
                );
            }
        }

        foreach ([
            [
                'demo-order-ready:'.$manager->id,
                $manager,
                'order_ready',
                'Commande prête',
                'La commande CMD-DEMO-0011 est prête à être servie.',
                ['order_number' => 'CMD-DEMO-0011'],
                null,
            ],
            [
                'demo-sync-error:'.$cashier->id,
                $cashier,
                'sync_error',
                'Synchronisation en conflit',
                'Le prix reçu ne correspond pas au prix calculé par le serveur.',
                ['idempotency_key' => 'demo-offline-sale-0001'],
                $stamp,
            ],
        ] as [$dedupeKey, $user, $type, $title, $body, $payload, $readAt]) {
            DB::table('notifications')->updateOrInsert(
                ['tenant_id' => $tenantId, 'dedupe_key' => $dedupeKey],
                [
                    'establishment_id' => $establishmentId,
                    'user_id' => (int) $user->id,
                    'type' => $type,
                    'title' => $title,
                    'body' => $body,
                    'payload' => json_encode($payload, JSON_THROW_ON_ERROR),
                    'read_at' => $readAt,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        DB::table('sync_events')->updateOrInsert(
            ['tenant_id' => $tenantId, 'idempotency_key' => 'demo-offline-sale-0001'],
            [
                'uuid' => '3f7c2a90-5e6b-4c18-9a2f-7d0e1b6c4a11',
                'entity_type' => 'sale',
                'entity_id' => null,
                'payload' => json_encode([
                    'source' => 'offline',
                    'note' => 'Rejeu idempotent démonstration sans consommation de stock.',
                ], JSON_THROW_ON_ERROR),
                'status' => 'synced',
                'attempts' => 1,
                'next_attempt_at' => null,
                'last_error' => null,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
    }

    /**
     * Jeu de démonstration Finances. Toutes les clés sont fixes : relancer le
     * seeder ne duplique ni compte, ni dépense, ni écriture de trésorerie.
     */
    private function seedFinance(Tenant $tenant, Establishment $establishment, User $manager): void
    {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $managerId = (int) $manager->id;
        $stamp = now();
        $date = now()->toDateString();

        foreach ([
            [
                'code' => 'CAISSE',
                'name' => 'Caisse du Plateau',
                'establishment_id' => $establishmentId,
                'opening_balance_minor' => 150000,
                'current_balance_minor' => 107000,
            ],
            [
                'code' => 'BANQUE',
                'name' => 'Compte bancaire du tenant',
                'establishment_id' => null,
                'opening_balance_minor' => 800000,
                'current_balance_minor' => 800000,
            ],
        ] as $account) {
            DB::table('treasury_accounts')->updateOrInsert(
                ['tenant_id' => $tenantId, 'code' => $account['code']],
                [
                    'establishment_id' => $account['establishment_id'],
                    'name' => $account['name'],
                    'currency_code' => 'XOF',
                    'opening_balance_minor' => $account['opening_balance_minor'],
                    'current_balance_minor' => $account['current_balance_minor'],
                    'is_active' => true,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        $accountId = (int) DB::table('treasury_accounts')
            ->where('tenant_id', $tenantId)
            ->where('code', 'CAISSE')
            ->value('id');

        foreach ([
            ['fournitures', 'Fournitures'],
            ['electricite', 'Électricité'],
            ['transport', 'Transport'],
        ] as [$slug, $name]) {
            DB::table('expense_categories')->updateOrInsert(
                ['tenant_id' => $tenantId, 'slug' => $slug],
                [
                    'name' => $name,
                    'description' => null,
                    'is_active' => true,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        $categoryIds = DB::table('expense_categories')
            ->where('tenant_id', $tenantId)
            ->whereIn('slug', ['fournitures', 'electricite', 'transport'])
            ->pluck('id', 'slug');

        foreach ([
            ['DEP-DEMO-0001', 'electricite', 'Facture électricité du mois', 45000, 'paid'],
            ['DEP-DEMO-0002', 'transport', 'Carburant livraisons', 18000, 'paid'],
            ['DEP-DEMO-0003', 'fournitures', 'Papier et stylos', 12500, 'pending'],
        ] as [$reference, $slug, $description, $amountMinor, $status]) {
            DB::table('expenses')->updateOrInsert(
                ['tenant_id' => $tenantId, 'reference' => $reference],
                [
                    'expense_category_id' => (int) $categoryIds->get($slug),
                    'establishment_id' => $establishmentId,
                    'supplier_id' => null,
                    'description' => $description,
                    'amount_minor' => $amountMinor,
                    'currency_code' => 'XOF',
                    'status' => $status,
                    'expense_date' => $date,
                    'created_by' => $managerId,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        $paidExpenses = DB::table('expenses')
            ->where('tenant_id', $tenantId)
            ->whereIn('reference', ['DEP-DEMO-0001', 'DEP-DEMO-0002'])
            ->get(['id', 'reference', 'description', 'amount_minor']);

        foreach ($paidExpenses as $expense) {
            DB::table('treasury_transactions')->updateOrInsert(
                [
                    'tenant_id' => $tenantId,
                    'treasury_account_id' => $accountId,
                    'source_type' => 'expense',
                    'source_id' => (int) $expense->id,
                ],
                [
                    'direction' => 'out',
                    'amount_minor' => (int) $expense->amount_minor,
                    'currency_code' => 'XOF',
                    'description' => mb_substr('Règlement '.$expense->reference.' · '.$expense->description, 0, 160),
                    'transaction_date' => $date,
                    'created_by' => $managerId,
                    'created_at' => $stamp,
                    'updated_at' => $stamp,
                ],
            );
        }

        DB::table('treasury_transactions')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'treasury_account_id' => $accountId,
                'source_type' => 'manual',
                'source_id' => 9001,
            ],
            [
                'direction' => 'in',
                'amount_minor' => 20000,
                'currency_code' => 'XOF',
                'description' => 'Apport de démonstration',
                'transaction_date' => $date,
                'created_by' => $managerId,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
    }

    private function upsertDemoSaleItem(int $tenantId, int $saleId, int $productId, Carbon $stamp): void
    {
        DB::table('sale_items')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'sale_id' => $saleId,
                'product_id' => $productId,
            ],
            [
                'order_item_id' => null,
                'recipe_version_id' => null,
                'recipe_snapshot_id' => null,
                'product_name' => 'Café',
                'quantity' => 1,
                'unit_price_minor' => 800,
                'tax_rate' => null,
                'tax_minor' => 0,
                'discount_minor' => 0,
                'total_minor' => 800,
                'currency_code' => 'XOF',
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
    }

    /**
     * Jeu de démonstration Phase 6. Toutes les clés sont fixes : relancer le
     * seeder rejoue les mouvements sans jamais doubler les quantités.
     */
    private function seedPhaseSix(Tenant $tenant, Establishment $establishment, User $manager): void
    {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $managerId = (int) $manager->id;
        $stamp = Carbon::parse('2026-01-05 09:00:00');

        $dishId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', 'attieke-poisson')->value('id');
        $flourId = (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', 'farine')->value('id');

        DB::table('suppliers')->updateOrInsert(
            ['tenant_id' => $tenantId, 'code' => 'FOU-DEMO'],
            [
                'name' => 'Fournisseur Abidjan',
                'contact_name' => 'Aminata Sanogo',
                'email' => 'commandes@fournisseur-demo.test',
                'phone' => '+225 27 20 00 00 00',
                'address' => 'Abidjan — Plateau',
                'is_active' => true,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $supplierId = (int) DB::table('suppliers')->where('tenant_id', $tenantId)->where('code', 'FOU-DEMO')->value('id');

        DB::table('purchase_orders')->updateOrInsert(
            ['tenant_id' => $tenantId, 'reference' => 'BC-DEMO-0001'],
            [
                'supplier_id' => $supplierId,
                'establishment_id' => $establishmentId,
                'status' => 'partially_received',
                'currency_code' => 'XOF',
                'exchange_rate' => 1,
                'created_by' => $managerId,
                'ordered_at' => $stamp,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $orderId = (int) DB::table('purchase_orders')->where('tenant_id', $tenantId)->where('reference', 'BC-DEMO-0001')->value('id');

        DB::table('purchase_order_items')->updateOrInsert(
            ['tenant_id' => $tenantId, 'purchase_order_id' => $orderId, 'product_id' => $flourId],
            [
                'unit_id' => (int) $this->unitId('KG'),
                'quantity' => 5,
                'received_quantity' => 2,
                'unit_price_minor' => 800,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $orderItemId = (int) DB::table('purchase_order_items')
            ->where('tenant_id', $tenantId)
            ->where('purchase_order_id', $orderId)
            ->where('product_id', $flourId)
            ->value('id');

        DB::table('purchase_receipts')->updateOrInsert(
            ['tenant_id' => $tenantId, 'reference' => 'BR-DEMO-0001'],
            [
                'purchase_order_id' => $orderId,
                'establishment_id' => $establishmentId,
                'currency_code' => 'XOF',
                'exchange_rate' => 1,
                'received_by' => $managerId,
                'received_at' => $stamp,
                'notes' => 'Réception partielle de démonstration.',
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
        $receiptId = (int) DB::table('purchase_receipts')->where('tenant_id', $tenantId)->where('reference', 'BR-DEMO-0001')->value('id');

        DB::table('purchase_receipt_items')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'purchase_receipt_id' => $receiptId,
                'purchase_order_item_id' => $orderItemId,
            ],
            [
                'product_id' => $flourId,
                'unit_id' => (int) $this->unitId('KG'),
                'quantity' => 2,
                'unit_price_minor' => 800,
                'expiry_date' => '2027-01-31',
                'lot_number' => 'LOT-DEMO-FARINE',
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );

        /** @var StockMovementService $movements */
        $movements = app(StockMovementService::class);

        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $dishId,
            'unit_id' => (int) $this->unitId('PC'),
            'direction' => 'in',
            'quantity' => 2,
            'type' => 'adjustment_in',
            'source_type' => 'manual',
            'source_id' => $managerId,
            'reference' => 'AJU-DEMO-0001',
            'idempotency_key' => 'demo:stock:attieke:0001',
            'unit_cost_minor' => 1200,
            'lot_number' => 'LOT-DEMO-ATK',
            'user_id' => $managerId,
        ]);

        $movements->record([
            'tenant_id' => $tenantId,
            'establishment_id' => $establishmentId,
            'product_id' => $flourId,
            'unit_id' => (int) $this->unitId('KG'),
            'direction' => 'in',
            'quantity' => 2,
            'type' => 'purchase_receipt',
            'source_type' => 'purchase_receipt',
            'source_id' => $receiptId,
            'reference' => 'BR-DEMO-0001-L'.$orderItemId,
            'idempotency_key' => 'demo:purchase:'.$receiptId.':'.$orderItemId,
            'unit_cost_minor' => 800,
            'lot_number' => 'LOT-DEMO-FARINE',
            'expiry_date' => '2027-01-31',
            'user_id' => $managerId,
        ]);

        $this->restoreDemoStockLevel($tenantId, $establishmentId, $dishId, 'PC', 10, $stamp);
        $this->restoreDemoStockLevel($tenantId, $establishmentId, $flourId, 'KG', 7, $stamp);
        $this->restoreDemoLot($tenantId, $establishmentId, $dishId, 'PC', 'LOT-DEMO-ATK', 2, 1200, $stamp);
        $this->restoreDemoLot($tenantId, $establishmentId, $flourId, 'KG', 'LOT-DEMO-FARINE', 2, 800, $stamp);
    }

    private function restoreDemoStockLevel(
        int $tenantId,
        int $establishmentId,
        int $productId,
        string $unitCode,
        float $quantity,
        Carbon $stamp,
    ): void {
        DB::table('stock_levels')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'unit_id' => (int) $this->unitId($unitCode),
                'variant_key' => '',
            ],
            [
                'variant_id' => null,
                'quantity' => $quantity,
                'reserved_quantity' => 0,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
    }

    private function restoreDemoLot(
        int $tenantId,
        int $establishmentId,
        int $productId,
        string $unitCode,
        string $lotNumber,
        float $quantity,
        int $unitCostMinor,
        Carbon $stamp,
    ): void {
        $levelId = (int) DB::table('stock_levels')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('product_id', $productId)
            ->where('unit_id', $this->unitId($unitCode))
            ->value('id');

        DB::table('stock_lots')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'stock_level_id' => $levelId,
                'lot_number' => $lotNumber,
            ],
            [
                'quantity' => $quantity,
                'expiry_date' => $lotNumber === 'LOT-DEMO-FARINE' ? '2027-01-31' : null,
                'received_at' => $stamp,
                'unit_cost_minor' => $unitCostMinor,
                'created_at' => $stamp,
                'updated_at' => $stamp,
            ],
        );
    }

    private function seedCatalog(Tenant $tenant, Establishment $establishment, User $manager): void
    {
        $tenantId = (int) $tenant->id;
        $establishmentId = (int) $establishment->id;
        $managerId = (int) $manager->id;
        $now = now();

        $this->upsertCategory($tenantId, 'Plats', 'plats', 10);
        $this->upsertCategory($tenantId, 'Boissons', 'boissons', 20);

        $dishesId = $this->upsertProduct($tenantId, 'plats', 'attieke-poisson', 'Attiéké poisson', 'PC', 'PLAT-001');
        $drinksId = $this->upsertProduct($tenantId, 'boissons', 'cafe', 'Café', 'PC', 'BOI-001');
        $flourId = $this->upsertProduct($tenantId, null, 'farine', 'Farine', 'KG', 'ING-001');

        $this->upsertVariant($tenantId, $drinksId, 'Grand', 'BOI-001-G');

        DB::table('preparation_stations')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'code' => 'CUISINE',
            ],
            [
                'name' => 'Cuisine chaude',
                'kind' => 'kitchen',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
        $stationId = (int) DB::table('preparation_stations')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('code', 'CUISINE')
            ->value('id');

        DB::table('product_stations')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'product_id' => $dishesId,
                'station_id' => $stationId,
            ],
            [
                'is_primary' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        $this->upsertPrice($tenantId, $dishesId, null, null, 2200, Carbon::parse('2026-01-01 00:00:00'));
        $this->upsertPrice($tenantId, $dishesId, null, null, 2500, null, 1200);
        $this->upsertPrice($tenantId, $drinksId, null, null, 800, null);
        $this->upsertPrice($tenantId, $flourId, null, null, 1000, null);

        $this->upsertStock($tenantId, $establishmentId, $dishesId, 'PC', 8);
        $this->upsertStock($tenantId, $establishmentId, $flourId, 'KG', 5);

        DB::table('recipes')->updateOrInsert(
            ['tenant_id' => $tenantId, 'slug' => 'attieke-poisson-recette'],
            [
                'product_id' => $dishesId,
                'name' => 'Attiéké poisson',
                'description' => 'Poisson braisé, attiéké et légumes.',
                'is_active' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
        $recipeId = (int) DB::table('recipes')
            ->where('tenant_id', $tenantId)
            ->where('slug', 'attieke-poisson-recette')
            ->value('id');

        DB::table('recipe_versions')->updateOrInsert(
            ['tenant_id' => $tenantId, 'recipe_id' => $recipeId, 'version' => 1],
            [
                'yield_quantity' => 1,
                'yield_unit_id' => (int) $this->unitId('PC'),
                'cost_minor' => null,
                'effective_at' => Carbon::parse('2026-01-01 00:00:00'),
                'is_active' => false,
                'created_by' => $managerId,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );
        $versionId = (int) DB::table('recipe_versions')
            ->where('tenant_id', $tenantId)
            ->where('recipe_id', $recipeId)
            ->where('version', 1)
            ->value('id');

        DB::table('recipe_items')->updateOrInsert(
            ['tenant_id' => $tenantId, 'recipe_version_id' => $versionId, 'product_id' => $flourId],
            [
                'unit_id' => (int) $this->unitId('G'),
                'quantity' => 300,
                'is_optional' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        );

        if (DB::table('recipe_snapshots')->where('tenant_id', $tenantId)->where('recipe_version_id', $versionId)->exists()) {
            DB::table('recipe_versions')->where('tenant_id', $tenantId)->where('id', $versionId)->update([
                'is_active' => true,
                'updated_at' => $now,
            ]);
        } else {
            app(RecipeService::class)->publishVersion(
                $tenantId,
                $versionId,
                Carbon::parse('2026-01-01 00:00:00'),
                'XOF',
                $managerId,
            );
        }
    }

    private function upsertCategory(int $tenantId, string $name, string $slug, int $sortOrder): void
    {
        DB::table('categories')->updateOrInsert(
            ['tenant_id' => $tenantId, 'slug' => $slug],
            [
                'parent_id' => null,
                'name' => $name,
                'description' => null,
                'sort_order' => $sortOrder,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    private function upsertProduct(
        int $tenantId,
        ?string $categorySlug,
        string $slug,
        string $name,
        string $unitCode,
        string $sku,
    ): int {
        $categoryId = $categorySlug === null
            ? null
            : (int) DB::table('categories')->where('tenant_id', $tenantId)->where('slug', $categorySlug)->value('id');

        DB::table('products')->updateOrInsert(
            ['tenant_id' => $tenantId, 'slug' => $slug],
            [
                'category_id' => $categoryId,
                'base_unit_id' => (int) $this->unitId($unitCode),
                'name' => $name,
                'sku' => $sku,
                'description' => null,
                'is_service' => false,
                'track_stock' => true,
                'is_active' => true,
                'deleted_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );

        return (int) DB::table('products')->where('tenant_id', $tenantId)->where('slug', $slug)->value('id');
    }

    private function upsertVariant(int $tenantId, int $productId, string $name, string $sku): void
    {
        DB::table('product_variants')->updateOrInsert(
            ['tenant_id' => $tenantId, 'sku' => $sku],
            [
                'product_id' => $productId,
                'name' => $name,
                'barcode' => null,
                'attributes' => json_encode(['taille' => 'grand'], JSON_THROW_ON_ERROR),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    private function upsertPrice(
        int $tenantId,
        int $productId,
        ?int $variantId,
        ?int $establishmentId,
        int $priceMinor,
        ?Carbon $effectiveAt,
        ?int $costMinor = null,
    ): void {
        $effective = $effectiveAt?->toDateTimeString();

        DB::table('product_prices')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'product_id' => $productId,
                'price_scope_key' => CatalogKeys::priceScopeKey(
                    $variantId,
                    $establishmentId,
                    'XOF',
                    $effective,
                ),
            ],
            [
                'variant_id' => $variantId,
                'establishment_id' => $establishmentId,
                'currency_code' => 'XOF',
                'price_minor' => $priceMinor,
                'cost_minor' => $costMinor,
                'tax_rate_id' => null,
                'effective_at' => $effective,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    private function upsertStock(
        int $tenantId,
        int $establishmentId,
        int $productId,
        string $unitCode,
        float $quantity,
    ): void {
        DB::table('stock_levels')->updateOrInsert(
            [
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'product_id' => $productId,
                'unit_id' => (int) $this->unitId($unitCode),
            ],
            [
                'variant_id' => null,
                'quantity' => $quantity,
                'reserved_quantity' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        );
    }

    private function unitId(string $code): int
    {
        return (int) DB::table('units')->where('code', $code)->value('id');
    }

    private function user(string $name, string $email, string $password): User
    {
        return User::query()->updateOrCreate(
            ['email' => $email],
            [
                'name' => $name,
                'password' => Hash::make($password),
                'status' => UserStatus::Active->value,
                'is_platform_admin' => false,
                'locale' => 'fr',
                'timezone' => 'Africa/Abidjan',
                'email_verified_at' => now(),
            ],
        );
    }

    /**
     * @return array<string, Role>
     */
    private function rolesFor(Tenant $tenant): array
    {
        $roles = [];

        foreach (config('roles', []) as $slug => $definition) {
            $role = Role::query()->updateOrCreate(
                ['tenant_id' => $tenant->id, 'slug' => $slug],
                [
                    'name' => $definition['label'],
                    'description' => $definition['description'],
                    'is_system' => true,
                    'level' => $definition['level'],
                ],
            );

            $permissionSlugs = $definition['permissions'];
            $permissionIds = in_array('*', $permissionSlugs, true)
                ? Permission::query()->pluck('id')->all()
                : Permission::query()->whereIn('slug', $permissionSlugs)->pluck('id')->all();

            $role->permissions()->syncWithPivotValues($permissionIds, ['tenant_id' => $tenant->id]);
            $roles[$slug] = $role;
        }

        return $roles;
    }

    private function membership(Tenant $tenant, User $user, bool $isOwner): void
    {
        TenantUser::query()->updateOrCreate(
            ['tenant_id' => $tenant->id, 'user_id' => $user->id],
            [
                'status' => MembershipStatus::Active->value,
                'is_owner' => $isOwner,
                'joined_at' => now()->subMonths(3),
            ],
        );
    }

    private function assign(Tenant $tenant, User $user, Establishment $establishment, Role $role): void
    {
        UserEstablishmentRole::query()->updateOrCreate(
            [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'establishment_id' => $establishment->id,
                'role_id' => $role->id,
            ],
            [
                'assigned_at' => now(),
            ],
        );
    }
}
