<?php

declare(strict_types=1);

namespace App\Support\Service;

use App\Support\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Plan de salle et affectations de tables.
 *
 * Une table n'appartient qu'à une zone du même établissement et une seule
 * affectation active peut exister par table, garantie par la contrainte DB
 * `table_assignments_active_table_unique`. Les déplacements et regroupements
 * libèrent l'affectation précédente dans la même transaction.
 */
final class TableService
{
    private const STATUSES = ['free', 'awaiting_order', 'preparing', 'awaiting_payment', 'dirty', 'cleaning'];

    /**
     * @var array<string, string>
     */
    private const STATUS_BY_ORDER_STATUS = [
        'pending' => 'awaiting_order',
        'sent' => 'preparing',
        'preparing' => 'preparing',
        'ready' => 'preparing',
        'awaiting_payment' => 'awaiting_payment',
        'served' => 'dirty',
        'cancelled' => 'free',
    ];

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @return array<int, array<string, mixed>>
     */
    public function board(int $tenantId, int $establishmentId): array
    {
        $this->assertEstablishment($tenantId, $establishmentId);

        $zones = DB::table('service_zones')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'sort_order']);

        $tables = DB::table('dining_tables')
            ->join('service_zones', function ($join): void {
                $join->on('service_zones.id', '=', 'dining_tables.zone_id')
                    ->on('service_zones.tenant_id', '=', 'dining_tables.tenant_id')
                    ->on('service_zones.establishment_id', '=', 'dining_tables.establishment_id');
            })
            ->leftJoin('orders', function ($join): void {
                $join->on('orders.id', '=', 'dining_tables.current_order_id')
                    ->on('orders.tenant_id', '=', 'dining_tables.tenant_id');
            })
            ->leftJoin('table_assignments', function ($join): void {
                $join->on('table_assignments.dining_table_id', '=', 'dining_tables.id')
                    ->on('table_assignments.tenant_id', '=', 'dining_tables.tenant_id')
                    ->whereNull('table_assignments.released_at');
            })
            ->leftJoin('table_groups', function ($join): void {
                $join->on('table_groups.id', '=', 'table_assignments.table_group_id')
                    ->on('table_groups.tenant_id', '=', 'dining_tables.tenant_id');
            })
            ->where('dining_tables.tenant_id', $tenantId)
            ->where('dining_tables.establishment_id', $establishmentId)
            ->where('dining_tables.is_active', true)
            ->orderBy('service_zones.sort_order')
            ->orderBy('dining_tables.code')
            ->get([
                'dining_tables.id',
                'dining_tables.zone_id',
                'dining_tables.name',
                'dining_tables.code',
                'dining_tables.capacity',
                'dining_tables.position_x',
                'dining_tables.position_y',
                'dining_tables.shape',
                'dining_tables.status',
                'dining_tables.current_order_id',
                'orders.number as order_number',
                'orders.status as order_status',
                'orders.total_minor as order_total_minor',
                'table_groups.id as group_id',
                'table_groups.name as group_name',
            ]);

        return $zones
            ->map(function ($zone) use ($tables): array {
                $zoneTables = $tables->where('zone_id', $zone->id)->values()->map(fn ($table) => [
                    'id' => (int) $table->id,
                    'name' => (string) $table->name,
                    'code' => (string) $table->code,
                    'capacity' => (int) $table->capacity,
                    'position_x' => $table->position_x === null ? null : (float) $table->position_x,
                    'position_y' => $table->position_y === null ? null : (float) $table->position_y,
                    'shape' => (string) $table->shape,
                    'status' => (string) $table->status,
                    'order_id' => $table->current_order_id === null ? null : (int) $table->current_order_id,
                    'order_number' => $table->order_number,
                    'order_status' => $table->order_status,
                    'order_total_minor' => $table->order_total_minor === null ? null : (int) $table->order_total_minor,
                    'group_id' => $table->group_id === null ? null : (int) $table->group_id,
                    'group_name' => $table->group_name,
                ])->all();

                return [
                    'id' => (int) $zone->id,
                    'name' => (string) $zone->name,
                    'slug' => (string) $zone->slug,
                    'sort_order' => (int) $zone->sort_order,
                    'tables' => $zoneTables,
                ];
            })
            ->all();
    }

    /**
     * @param  array{tenant_id: int, establishment_id: int, name: string, slug?: string|null, sort_order?: int|null, created_by: int}  $payload
     * @return array{zone_id: int, slug: string}
     */
    public function createZone(array $payload): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $name = trim((string) $payload['name']);
        $slug = trim((string) ($payload['slug'] ?? Str::slug($name)));

        if ($name === '' || $slug === '') {
            throw new InvalidArgumentException('Le nom et le slug de zone sont obligatoires.');
        }

        $this->assertEstablishment($tenantId, $establishmentId);

        return DB::transaction(function () use ($tenantId, $establishmentId, $name, $slug, $payload): array {
            $exists = DB::table('service_zones')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('slug', $slug)
                ->exists();

            if ($exists) {
                throw new InvalidArgumentException('Ce slug de zone existe déjà dans cet établissement.');
            }

            $zoneId = (int) DB::table('service_zones')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'name' => mb_substr($name, 0, 120),
                'slug' => mb_substr($slug, 0, 120),
                'sort_order' => (int) ($payload['sort_order'] ?? 0),
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'tables.zone_created',
                null,
                [],
                ['zone_id' => $zoneId, 'name' => $name, 'slug' => $slug],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'zone_id' => $zoneId,
                ],
                sprintf('Zone « %s » créée.', $name),
            );

            return ['zone_id' => $zoneId, 'slug' => $slug];
        });
    }

    /**
     * @param  array{tenant_id: int, establishment_id: int, zone_id: int, name: string, code: string, capacity?: int|null, position_x?: float|null, position_y?: float|null, shape?: string|null, created_by: int}  $payload
     * @return array{table_id: int, code: string}
     */
    public function createTable(array $payload): array
    {
        $tenantId = (int) $payload['tenant_id'];
        $establishmentId = (int) $payload['establishment_id'];
        $zoneId = (int) $payload['zone_id'];
        $name = trim((string) $payload['name']);
        $code = strtoupper(trim((string) $payload['code']));

        if ($name === '' || $code === '') {
            throw new InvalidArgumentException('Le nom et le code de table sont obligatoires.');
        }

        $this->assertZone($tenantId, $establishmentId, $zoneId);

        return DB::transaction(function () use ($tenantId, $establishmentId, $zoneId, $name, $code, $payload): array {
            $exists = DB::table('dining_tables')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('code', $code)
                ->exists();

            if ($exists) {
                throw new InvalidArgumentException('Ce code de table existe déjà dans cet établissement.');
            }

            $capacity = (int) ($payload['capacity'] ?? 1);

            if ($capacity < 0) {
                throw new InvalidArgumentException('La capacité ne peut pas être négative.');
            }

            $tableId = (int) DB::table('dining_tables')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'zone_id' => $zoneId,
                'current_order_id' => null,
                'name' => mb_substr($name, 0, 80),
                'code' => mb_substr($code, 0, 40),
                'public_token' => Str::random(48),
                'capacity' => $capacity,
                'position_x' => $payload['position_x'] ?? null,
                'position_y' => $payload['position_y'] ?? null,
                'shape' => (string) ($payload['shape'] ?? 'rect'),
                'status' => 'free',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'table.created',
                null,
                [],
                ['table_id' => $tableId, 'name' => $name, 'code' => $code],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'table_id' => $tableId,
                ],
                sprintf('Table « %s » créée.', $name),
            );

            return ['table_id' => $tableId, 'code' => $code];
        });
    }

    public function assignOrder(
        int $tenantId,
        int $establishmentId,
        int $tableId,
        int $orderId,
        ?int $userId = null,
        string $reason = 'Affectation de commande.',
    ): void {
        DB::transaction(function () use ($tenantId, $establishmentId, $tableId, $orderId, $userId, $reason): void {
            $table = $this->findForUpdate($tenantId, $establishmentId, $tableId);
            $order = $this->findOrderForUpdate($tenantId, $establishmentId, $orderId);

            $this->assertAssignableTable($table, $order);
            $group = $this->activeGroupId($tenantId, $orderId);
            $this->releaseActiveAssignment($tenantId, $orderId, $userId, 'Remplacement d’affectation.');

            DB::table('table_assignments')->insert([
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                'dining_table_id' => $tableId,
                'table_group_id' => $group,
                'assigned_at' => now(),
                'released_at' => null,
                'moved_by' => $userId,
                'reason' => mb_substr($reason, 0, 160),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('dining_tables')->where('tenant_id', $tenantId)->where('id', $tableId)->update([
                'current_order_id' => $orderId,
                'status' => 'awaiting_order',
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'table.assigned',
                null,
                [],
                ['table_id' => $tableId, 'order_id' => $orderId],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'table_id' => $tableId,
                    'order_id' => $orderId,
                ],
                sprintf('Table %s affectée à la commande %s.', $table->code, $order->number),
            );
        });
    }

    public function moveOrder(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        int $targetTableId,
        ?int $userId = null,
        string $reason = 'Déplacement de table.',
    ): void {
        DB::transaction(function () use ($tenantId, $establishmentId, $orderId, $targetTableId, $userId, $reason): void {
            $order = $this->findOrderForUpdate($tenantId, $establishmentId, $orderId);
            $targetTable = $this->findForUpdate($tenantId, $establishmentId, $targetTableId);

            if (! in_array((string) $order->status, ['pending', 'sent', 'preparing', 'ready', 'awaiting_payment'], true)) {
                throw new RuntimeException('Cette commande ne peut plus être déplacée.');
            }

            $assignment = $this->activeAssignment($tenantId, $orderId);

            if ($assignment === null) {
                throw new RuntimeException('Aucune affectation active pour cette commande.');
            }

            $sourceTableId = (int) $assignment->dining_table_id;
            $group = $assignment->table_group_id === null ? null : (int) $assignment->table_group_id;

            if ($sourceTableId === $targetTableId) {
                return;
            }

            $this->assertAssignableTable($targetTable, $order);
            $this->releaseActiveAssignment($tenantId, $orderId, $userId, $reason);

            DB::table('table_assignments')->insert([
                'tenant_id' => $tenantId,
                'order_id' => $orderId,
                'dining_table_id' => $targetTableId,
                'table_group_id' => $group,
                'assigned_at' => now(),
                'released_at' => null,
                'moved_by' => $userId,
                'reason' => mb_substr($reason, 0, 160),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('dining_tables')->where('tenant_id', $tenantId)->where('id', $targetTableId)->update([
                'current_order_id' => $orderId,
                'status' => $this->tableStatusForOrder((string) $order->status),
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'table.moved',
                null,
                ['table_id' => $sourceTableId],
                ['table_id' => $targetTableId],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'order_id' => $orderId,
                    'from_table_id' => $sourceTableId,
                    'to_table_id' => $targetTableId,
                ],
                sprintf('Commande %s déplacée de la table %s vers %s.', $order->number, $sourceTableId, $targetTable->code),
            );
        });
    }

    /**
     * @param  array{table_ids?: array<int, int|string>, name?: string, created_by?: int|null}  $payload
     * @return array{group_id: int, table_ids: array<int, int>}
     */
    public function groupTables(
        int $tenantId,
        int $establishmentId,
        array $payload = [],
        ?int $userId = null,
    ): array {
        $this->assertEstablishment($tenantId, $establishmentId);

        $name = trim((string) ($payload['name'] ?? 'Groupe '.now()->format('His')));
        $tableIds = array_values(array_unique(array_map('intval', $payload['table_ids'] ?? [])));

        if ($tableIds === []) {
            throw new InvalidArgumentException('Sélectionnez au moins deux tables à regrouper.');
        }

        if (count($tableIds) < 2) {
            throw new InvalidArgumentException('Un regroupement nécessite au moins deux tables.');
        }

        return DB::transaction(function () use ($tenantId, $establishmentId, $name, $tableIds, $payload, $userId): array {
            $exists = DB::table('table_groups')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('name', $name)
                ->exists();

            if ($exists) {
                throw new InvalidArgumentException('Ce nom de groupe existe déjà dans cet établissement.');
            }

            foreach ($tableIds as $tableId) {
                $this->find($tenantId, $establishmentId, $tableId);
            }

            $groupId = (int) DB::table('table_groups')->insertGetId([
                'tenant_id' => $tenantId,
                'establishment_id' => $establishmentId,
                'name' => mb_substr($name, 0, 80),
                'created_by' => (int) ($payload['created_by'] ?? $userId ?? 0),
                'closed_at' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            DB::table('table_assignments')
                ->where('tenant_id', $tenantId)
                ->whereIn('dining_table_id', $tableIds)
                ->whereNull('released_at')
                ->update(['table_group_id' => $groupId, 'updated_at' => now()]);

            $this->audit->log(
                'table.grouped',
                null,
                [],
                ['group_id' => $groupId, 'table_ids' => $tableIds],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'group_id' => $groupId,
                ],
                sprintf('Groupe de tables « %s » créé.', $name),
            );

            return ['group_id' => $groupId, 'table_ids' => $tableIds];
        });
    }

    public function releaseOrder(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        ?int $userId = null,
        string $reason = 'Libération de table.',
    ): void {
        DB::transaction(function () use ($tenantId, $establishmentId, $orderId, $userId, $reason): void {
            $order = $this->findOrderForUpdate($tenantId, $establishmentId, $orderId);
            $assignment = $this->activeAssignment($tenantId, $orderId);

            if ($assignment === null) {
                return;
            }

            $tableId = (int) $assignment->dining_table_id;
            $table = $this->findForUpdate($tenantId, $establishmentId, $tableId);
            $targetStatus = (string) $order->status === 'served' ? 'dirty' : 'free';

            DB::table('table_assignments')->where('tenant_id', $tenantId)->where('id', $assignment->id)->update([
                'released_at' => now(),
                'moved_by' => $userId,
                'reason' => mb_substr($reason, 0, 160),
                'updated_at' => now(),
            ]);

            DB::table('dining_tables')->where('tenant_id', $tenantId)->where('id', $tableId)->update([
                'current_order_id' => null,
                'status' => $targetStatus,
                'updated_at' => now(),
            ]);

            $this->closeEmptyGroups($tenantId, $establishmentId, $assignment->table_group_id);

            $this->audit->log(
                'table.released',
                null,
                ['table_id' => $tableId, 'status' => $table->status],
                ['table_id' => $tableId, 'status' => $targetStatus],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'table_id' => $tableId,
                    'order_id' => $orderId,
                ],
                sprintf('Table %s libérée.', $table->code),
            );
        });
    }

    public function syncOrderStatus(
        int $tenantId,
        int $establishmentId,
        int $orderId,
        string $orderStatus,
        ?int $userId = null,
    ): void {
        $targetStatus = $this->tableStatusForOrder($orderStatus);

        DB::transaction(function () use ($tenantId, $establishmentId, $orderId, $orderStatus, $targetStatus, $userId): void {
            $assignment = $this->activeAssignment($tenantId, $orderId);

            if ($assignment === null) {
                return;
            }

            $tableId = (int) $assignment->dining_table_id;
            $table = $this->findForUpdate($tenantId, $establishmentId, $tableId);

            if (in_array($orderStatus, ['served', 'cancelled'], true)) {
                DB::table('table_assignments')->where('tenant_id', $tenantId)->where('id', $assignment->id)->update([
                    'released_at' => now(),
                    'moved_by' => $userId,
                    'reason' => $orderStatus === 'served' ? 'Commande servie.' : 'Commande annulée.',
                    'updated_at' => now(),
                ]);

                DB::table('dining_tables')->where('tenant_id', $tenantId)->where('id', $tableId)->update([
                    'current_order_id' => null,
                    'status' => $targetStatus,
                    'updated_at' => now(),
                ]);

                $this->closeEmptyGroups($tenantId, $establishmentId, $assignment->table_group_id);

                return;
            }

            if ((string) $table->status === $targetStatus && (int) $table->current_order_id === $orderId) {
                return;
            }

            DB::table('dining_tables')->where('tenant_id', $tenantId)->where('id', $tableId)->update([
                'current_order_id' => $orderId,
                'status' => $targetStatus,
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'table.status_changed',
                null,
                ['status' => $table->status],
                ['status' => $targetStatus],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'table_id' => $tableId,
                    'order_id' => $orderId,
                    'order_status' => $orderStatus,
                ],
                sprintf('Table %s : %s → %s.', $table->code, $table->status, $targetStatus),
            );
        });
    }

    public function startCleaning(int $tenantId, int $establishmentId, int $tableId, ?int $userId = null): void
    {
        $this->changeTableStatus($tenantId, $establishmentId, $tableId, 'cleaning', $userId, 'Début de nettoyage.');
    }

    public function finishCleaning(int $tenantId, int $establishmentId, int $tableId, ?int $userId = null): void
    {
        $this->changeTableStatus($tenantId, $establishmentId, $tableId, 'free', $userId, 'Nettoyage terminé.');
    }

    public function find(int $tenantId, int $establishmentId, int $tableId): object
    {
        $table = DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $tableId)
            ->first();

        if ($table === null) {
            throw new RuntimeException('Table introuvable dans cet établissement.');
        }

        return $table;
    }

    private function changeTableStatus(
        int $tenantId,
        int $establishmentId,
        int $tableId,
        string $targetStatus,
        ?int $userId,
        string $reason,
    ): void {
        if (! in_array($targetStatus, self::STATUSES, true)) {
            throw new InvalidArgumentException('Statut de table invalide.');
        }

        DB::transaction(function () use ($tenantId, $establishmentId, $tableId, $targetStatus, $reason): void {
            $table = $this->findForUpdate($tenantId, $establishmentId, $tableId);

            if ($targetStatus === 'cleaning' && (string) $table->status !== 'dirty') {
                throw new RuntimeException('Seule une table à nettoyer peut entrer en nettoyage.');
            }

            if ($targetStatus === 'free' && (string) $table->status !== 'cleaning') {
                throw new RuntimeException('Seule une table en nettoyage peut être libérée.');
            }

            DB::table('dining_tables')->where('tenant_id', $tenantId)->where('id', $tableId)->update([
                'status' => $targetStatus,
                'current_order_id' => null,
                'updated_at' => now(),
            ]);

            $this->audit->log(
                'table.status_changed',
                null,
                ['status' => $table->status],
                ['status' => $targetStatus],
                [
                    'tenant_id' => $tenantId,
                    'establishment_id' => $establishmentId,
                    'table_id' => $tableId,
                ],
                $reason,
            );
        });
    }

    /**
     * @param  object{status: mixed, current_order_id: mixed}  $table
     * @param  object{status: mixed}  $order
     */
    private function assertAssignableTable(object $table, object $order): void
    {
        if (! (bool) $table->is_active) {
            throw new RuntimeException('Cette table est désactivée.');
        }

        if (! in_array((string) $table->status, ['free', 'cleaning'], true)) {
            throw new RuntimeException('Cette table est déjà occupée.');
        }

        if ($table->current_order_id !== null) {
            throw new RuntimeException('Cette table possède encore une commande active.');
        }

        if (in_array((string) $order->status, ['served', 'cancelled'], true)) {
            throw new RuntimeException('Cette commande est terminée.');
        }
    }

    private function activeAssignment(int $tenantId, int $orderId): ?object
    {
        return DB::table('table_assignments')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId)
            ->whereNull('released_at')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();
    }

    private function releaseActiveAssignment(int $tenantId, int $orderId, ?int $userId, string $reason): void
    {
        $assignment = DB::table('table_assignments')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId)
            ->whereNull('released_at')
            ->lockForUpdate()
            ->get();

        foreach ($assignment as $row) {
            DB::table('table_assignments')->where('tenant_id', $tenantId)->where('id', $row->id)->update([
                'released_at' => now(),
                'moved_by' => $userId,
                'reason' => mb_substr($reason, 0, 160),
                'updated_at' => now(),
            ]);

            DB::table('dining_tables')->where('tenant_id', $tenantId)->where('id', $row->dining_table_id)->update([
                'current_order_id' => null,
                'status' => 'free',
                'updated_at' => now(),
            ]);
        }
    }

    private function activeGroupId(int $tenantId, int $orderId): ?int
    {
        $groupId = DB::table('table_assignments')
            ->where('tenant_id', $tenantId)
            ->where('order_id', $orderId)
            ->whereNull('released_at')
            ->orderByDesc('id')
            ->value('table_group_id');

        return $groupId === null ? null : (int) $groupId;
    }

    private function closeEmptyGroups(int $tenantId, int $establishmentId, mixed $groupId): void
    {
        if ($groupId === null) {
            return;
        }

        $active = DB::table('table_assignments')
            ->where('tenant_id', $tenantId)
            ->where('table_group_id', $groupId)
            ->whereNull('released_at')
            ->exists();

        if (! $active) {
            DB::table('table_groups')
                ->where('tenant_id', $tenantId)
                ->where('establishment_id', $establishmentId)
                ->where('id', $groupId)
                ->update(['closed_at' => now(), 'updated_at' => now()]);
        }
    }

    private function findForUpdate(int $tenantId, int $establishmentId, int $tableId): object
    {
        $table = DB::table('dining_tables')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $tableId)
            ->lockForUpdate()
            ->first();

        if ($table === null) {
            throw new RuntimeException('Table introuvable dans cet établissement.');
        }

        return $table;
    }

    private function findOrderForUpdate(int $tenantId, int $establishmentId, int $orderId): object
    {
        $order = DB::table('orders')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $orderId)
            ->lockForUpdate()
            ->first();

        if ($order === null) {
            throw new RuntimeException('Commande introuvable dans cet établissement.');
        }

        return $order;
    }

    private function assertEstablishment(int $tenantId, int $establishmentId): void
    {
        $exists = DB::table('establishments')
            ->where('tenant_id', $tenantId)
            ->where('id', $establishmentId)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Établissement introuvable pour cette entreprise.');
        }
    }

    private function assertZone(int $tenantId, int $establishmentId, int $zoneId): void
    {
        $exists = DB::table('service_zones')
            ->where('tenant_id', $tenantId)
            ->where('establishment_id', $establishmentId)
            ->where('id', $zoneId)
            ->where('is_active', true)
            ->exists();

        if (! $exists) {
            throw new InvalidArgumentException('Zone de service introuvable dans cet établissement.');
        }
    }

    private function tableStatusForOrder(string $orderStatus): string
    {
        return self::STATUS_BY_ORDER_STATUS[$orderStatus] ?? 'awaiting_order';
    }
}
