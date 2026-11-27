<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * La reconstruction SQLite des tables de service doit pouvoir désactiver
     * les clés étrangères hors transaction.
     */
    public $withinTransaction = false;

    private const ORDER_STATUSES = "'pending', 'sent', 'preparing', 'ready', 'awaiting_payment', 'served', 'cancelled'";

    private const ITEM_STATUSES = "'pending', 'sent', 'preparing', 'ready', 'served', 'cancelled'";

    private const TABLE_STATUSES = "'free', 'awaiting_order', 'preparing', 'awaiting_payment', 'dirty', 'cleaning'";

    private const TICKET_STATUSES = "'pending', 'preparing', 'ready', 'cancelled'";

    /**
     * @var array<int, array{table: string, name: string, expression: string}>
     */
    private const CHECKS = [
        ['table' => 'orders', 'name' => 'orders_status_valid', 'expression' => 'status IN ('.self::ORDER_STATUSES.')'],
        ['table' => 'orders', 'name' => 'orders_channel_valid', 'expression' => "channel IN ('dine_in', 'takeaway', 'delivery')"],
        ['table' => 'order_items', 'name' => 'order_items_status_valid', 'expression' => 'status IN ('.self::ITEM_STATUSES.')'],
        ['table' => 'order_items', 'name' => 'order_items_quantity_positive', 'expression' => 'quantity > 0'],
        ['table' => 'order_items', 'name' => 'order_items_amounts_nonnegative', 'expression' => 'unit_price_minor >= 0 AND total_minor >= 0'],
        ['table' => 'dining_tables', 'name' => 'dining_tables_status_valid', 'expression' => 'status IN ('.self::TABLE_STATUSES.')'],
        ['table' => 'kitchen_tickets', 'name' => 'kitchen_tickets_status_valid', 'expression' => 'status IN ('.self::TICKET_STATUSES.')'],
        ['table' => 'table_assignments', 'name' => 'table_assignments_release_order_valid', 'expression' => 'released_at IS NULL OR assigned_at IS NULL OR released_at >= assigned_at'],
        ['table' => 'order_status_history', 'name' => 'order_status_history_to_status_valid', 'expression' => 'to_status IN ('.self::ORDER_STATUSES.')'],
        ['table' => 'order_status_history', 'name' => 'order_status_history_from_status_valid', 'expression' => 'from_status IS NULL OR from_status IN ('.self::ORDER_STATUSES.')'],
    ];

    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->foreignId('assigned_server_id')->nullable()->after('customer_name')
                ->constrained('users')->nullOnDelete();
            $table->timestamp('stock_reserved_at')->nullable()->after('served_at');
            $table->json('stock_reservation_details')->nullable()->after('stock_reserved_at');
            $table->index(
                ['tenant_id', 'establishment_id', 'assigned_server_id', 'status'],
                'orders_tenant_server_status_idx',
            );
        });

        Schema::table('order_items', function (Blueprint $table): void {
            $table->foreignId('unit_id')->nullable()->after('variant_id')
                ->constrained('units')->restrictOnDelete();
            $table->unsignedBigInteger('recipe_version_id')->nullable()->after('unit_id');
            $table->unsignedBigInteger('recipe_snapshot_id')->nullable()->after('recipe_version_id');
            $table->foreign(['recipe_version_id', 'tenant_id'], 'order_items_recipe_version_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipe_versions')
                ->restrictOnDelete();
            $table->foreign(['recipe_snapshot_id', 'tenant_id'], 'order_items_recipe_snapshot_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipe_snapshots')
                ->restrictOnDelete();
        });

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_item_id')->nullable()->after('recipe_snapshot_id');
            $table->index(['tenant_id', 'order_item_id'], 'sale_items_tenant_order_item_idx');
            $table->foreign(['order_item_id', 'tenant_id'], 'sale_items_order_item_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('order_items')
                ->restrictOnDelete();
        });

        Schema::table('kitchen_tickets', function (Blueprint $table): void {
            $table->unique(['id', 'tenant_id'], 'kitchen_tickets_id_tenant_unique');
        });

        Schema::table('service_zones', function (Blueprint $table): void {
            $table->unique(
                ['id', 'establishment_id', 'tenant_id'],
                'service_zones_id_establishment_tenant_unique',
            );
        });

        $this->swapDiningTableZoneForeignKey(true);
        $this->addActiveAssignmentKey();

        foreach (self::CHECKS as $check) {
            DB::statement(sprintf(
                'ALTER TABLE %s ADD CONSTRAINT %s CHECK (%s)',
                $check['table'],
                $check['name'],
                $check['expression'],
            ));
        }
    }

    public function down(): void
    {
        $dropCheck = DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE %s DROP CONSTRAINT %s'
            : 'ALTER TABLE %s DROP CHECK %s';

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($dropCheck, $check['table'], $check['name']));
        }

        $this->dropActiveAssignmentKey();
        $this->swapDiningTableZoneForeignKey(false);

        Schema::table('service_zones', function (Blueprint $table): void {
            $table->dropUnique('service_zones_id_establishment_tenant_unique');
        });

        Schema::table('kitchen_tickets', function (Blueprint $table): void {
            $table->dropUnique('kitchen_tickets_id_tenant_unique');
        });

        $this->dropForeignKey('sale_items', 'sale_items_order_item_tenant_fk', ['order_item_id', 'tenant_id']);

        Schema::table('sale_items', function (Blueprint $table): void {
            $table->dropIndex('sale_items_tenant_order_item_idx');
            $table->dropColumn('order_item_id');
        });

        $this->dropForeignKey('order_items', 'order_items_unit_id_foreign', ['unit_id']);
        $this->dropForeignKey('order_items', 'order_items_recipe_version_tenant_fk', ['recipe_version_id', 'tenant_id']);
        $this->dropForeignKey('order_items', 'order_items_recipe_snapshot_tenant_fk', ['recipe_snapshot_id', 'tenant_id']);

        Schema::table('order_items', function (Blueprint $table): void {
            $table->dropColumn('unit_id', 'recipe_version_id', 'recipe_snapshot_id');
        });

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex('orders_tenant_server_status_idx');
        });

        $this->dropForeignKey('orders', 'orders_assigned_server_id_foreign', ['assigned_server_id']);

        Schema::table('orders', function (Blueprint $table): void {
            $table->dropColumn('assigned_server_id', 'stock_reserved_at', 'stock_reservation_details');
        });
    }

    /**
     * @param  array<int, string>  $columns
     */
    private function dropForeignKey(string $tableName, string $foreignName, array $columns): void
    {
        Schema::table($tableName, function (Blueprint $table) use ($foreignName, $columns): void {
            if (DB::connection()->getDriverName() === 'sqlite') {
                $table->dropForeign($columns);

                return;
            }

            $table->dropForeign($foreignName);
        });
    }

    private function addActiveAssignmentKey(): void
    {
        $definition = DB::connection()->getDriverName() === 'sqlite'
            ? 'active_table_key BIGINT GENERATED ALWAYS AS (CASE WHEN released_at IS NULL THEN dining_table_id ELSE NULL END) VIRTUAL'
            : 'active_table_key BIGINT UNSIGNED GENERATED ALWAYS AS (CASE WHEN released_at IS NULL THEN dining_table_id ELSE NULL END) STORED';

        DB::statement(sprintf('ALTER TABLE table_assignments ADD COLUMN %s', $definition));

        Schema::table('table_assignments', function (Blueprint $table): void {
            $table->unique(['tenant_id', 'active_table_key'], 'table_assignments_active_table_unique');
        });
    }

    private function dropActiveAssignmentKey(): void
    {
        Schema::table('table_assignments', function (Blueprint $table): void {
            $table->dropUnique('table_assignments_active_table_unique');
        });

        DB::statement('ALTER TABLE table_assignments DROP COLUMN active_table_key');
    }

    private function swapDiningTableZoneForeignKey(bool $composite): void
    {
        if (DB::connection()->getDriverName() === 'sqlite') {
            $this->rebuildDiningTables($composite);

            return;
        }

        Schema::table('dining_tables', function (Blueprint $table) use ($composite): void {
            $table->dropForeign($composite ? 'dining_tables_zone_tenant_fk' : 'dining_tables_zone_scope_fk');

            if ($composite) {
                $table->foreign(['zone_id', 'establishment_id', 'tenant_id'], 'dining_tables_zone_scope_fk')
                    ->references(['id', 'establishment_id', 'tenant_id'])
                    ->on('service_zones')
                    ->restrictOnDelete();

                return;
            }

            $table->foreign(['zone_id', 'tenant_id'], 'dining_tables_zone_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('service_zones')
                ->restrictOnDelete();
        });
    }

    /**
     * SQLite ne permet pas de remplacer une clé étrangère sur une table
     * existante : la table est reconstruite sous un nom temporaire, puis renommée.
     */
    private function rebuildDiningTables(bool $composite): void
    {
        Schema::disableForeignKeyConstraints();

        try {
            Schema::create('dining_tables_phase7', function (Blueprint $table) use ($composite): void {
                $table->id();
                $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
                $table->unsignedBigInteger('establishment_id');
                $table->unsignedBigInteger('zone_id');
                $table->unsignedBigInteger('current_order_id')->nullable();
                $table->string('name', 80);
                $table->string('code', 40);
                $table->unsignedSmallInteger('capacity')->default(1);
                $table->decimal('position_x', 8, 2)->nullable();
                $table->decimal('position_y', 8, 2)->nullable();
                $table->string('shape', 20)->default('rect');
                $table->string('status', 24)->default('free');
                $table->boolean('is_active')->default(true);
                $table->timestamps();

                $table->foreign(['establishment_id', 'tenant_id'], 'dining_tables_establishment_tenant_fk')
                    ->references(['id', 'tenant_id'])
                    ->on('establishments')
                    ->restrictOnDelete();

                if ($composite) {
                    $table->foreign(['zone_id', 'establishment_id', 'tenant_id'], 'dining_tables_zone_scope_fk')
                        ->references(['id', 'establishment_id', 'tenant_id'])
                        ->on('service_zones')
                        ->restrictOnDelete();
                } else {
                    $table->foreign(['zone_id', 'tenant_id'], 'dining_tables_zone_tenant_fk')
                        ->references(['id', 'tenant_id'])
                        ->on('service_zones')
                        ->restrictOnDelete();
                }

                $table->foreign(['current_order_id', 'tenant_id'], 'dining_tables_order_tenant_fk')
                    ->references(['id', 'tenant_id'])
                    ->on('orders')
                    ->restrictOnDelete();
            });

            DB::statement('ALTER TABLE dining_tables_phase7 ADD CONSTRAINT dining_tables_capacity_nonnegative CHECK (capacity >= 0)');

            DB::table('dining_tables_phase7')->insert(
                DB::table('dining_tables')
                    ->orderBy('id')
                    ->get([
                        'id', 'tenant_id', 'establishment_id', 'zone_id', 'current_order_id',
                        'name', 'code', 'capacity', 'position_x', 'position_y', 'shape',
                        'status', 'is_active', 'created_at', 'updated_at',
                    ])
                    ->map(fn ($table) => [
                        'id' => (int) $table->id,
                        'tenant_id' => (int) $table->tenant_id,
                        'establishment_id' => (int) $table->establishment_id,
                        'zone_id' => (int) $table->zone_id,
                        'current_order_id' => $table->current_order_id === null ? null : (int) $table->current_order_id,
                        'name' => (string) $table->name,
                        'code' => (string) $table->code,
                        'capacity' => (int) $table->capacity,
                        'position_x' => $table->position_x,
                        'position_y' => $table->position_y,
                        'shape' => (string) $table->shape,
                        'status' => (string) $table->status,
                        'is_active' => (bool) $table->is_active,
                        'created_at' => $table->created_at,
                        'updated_at' => $table->updated_at,
                    ])
                    ->all(),
            );

            Schema::drop('dining_tables');
            Schema::rename('dining_tables_phase7', 'dining_tables');

            DB::statement('CREATE UNIQUE INDEX dining_tables_scope_code_unique ON dining_tables (tenant_id, establishment_id, code)');
            DB::statement('CREATE UNIQUE INDEX dining_tables_id_tenant_unique ON dining_tables (id, tenant_id)');
            DB::statement('CREATE INDEX dining_tables_status_idx ON dining_tables (tenant_id, establishment_id, status)');
        } finally {
            Schema::enableForeignKeyConstraints();
        }
    }
};
