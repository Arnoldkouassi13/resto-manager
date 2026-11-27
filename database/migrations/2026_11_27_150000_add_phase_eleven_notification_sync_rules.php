<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * @var array<int, array{table: string, name: string, expression: string}>
     */
    private const CHECKS = [
        [
            'table' => 'notifications',
            'name' => 'notifications_type_valid',
            'expression' => "type IN ('order_ready', 'order_late', 'stock_low', 'stock_out', 'cash_close', 'sync_error')",
        ],
        [
            'table' => 'notification_preferences',
            'name' => 'notification_preferences_type_valid',
            'expression' => "type IN ('order_ready', 'order_late', 'stock_low', 'stock_out', 'cash_close', 'sync_error')",
        ],
        [
            'table' => 'notification_preferences',
            'name' => 'notification_preferences_channel_valid',
            'expression' => "channel = 'in_app'",
        ],
        [
            'table' => 'sync_events',
            'name' => 'sync_events_status_valid',
            'expression' => "status IN ('pending', 'synced', 'conflict', 'failed')",
        ],
        [
            'table' => 'sales',
            'name' => 'sales_source_valid',
            'expression' => "source IN ('pos', 'offline')",
        ],
    ];

    public function up(): void
    {
        Schema::table('notifications', function (Blueprint $table): void {
            $table->string('dedupe_key', 120)->nullable();
            $table->unique(['tenant_id', 'dedupe_key'], 'notifications_dedupe_unique');
            $table->index(['tenant_id', 'type', 'created_at'], 'notifications_tenant_type_date_idx');
        });

        Schema::table('notification_preferences', function (Blueprint $table): void {
            $table->index(['tenant_id', 'type', 'enabled'], 'notification_preferences_lookup_idx');
        });

        Schema::table('sync_events', function (Blueprint $table): void {
            $table->index(['tenant_id', 'entity_type', 'status'], 'sync_events_entity_status_idx');
        });

        Schema::table('sales', function (Blueprint $table): void {
            $table->string('source', 20)->default('pos');
            $table->timestamp('client_created_at')->nullable();
            $table->index(['tenant_id', 'source', 'created_at'], 'sales_tenant_source_date_idx');
        });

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
        $dropCheck = $this->dropCheckStatement();

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($dropCheck, $check['table'], $check['name']));
        }

        Schema::table('sales', function (Blueprint $table): void {
            $table->dropIndex('sales_tenant_source_date_idx');
            $table->dropColumn(['source', 'client_created_at']);
        });
        Schema::table('sync_events', function (Blueprint $table): void {
            $table->dropIndex('sync_events_entity_status_idx');
        });
        Schema::table('notification_preferences', function (Blueprint $table): void {
            $table->dropIndex('notification_preferences_lookup_idx');
        });
        Schema::table('notifications', function (Blueprint $table): void {
            $table->dropIndex('notifications_tenant_type_date_idx');
            $table->dropUnique('notifications_dedupe_unique');
            $table->dropColumn('dedupe_key');
        });
    }

    private function dropCheckStatement(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE %s DROP CONSTRAINT %s'
            : 'ALTER TABLE %s DROP CHECK %s';
    }
};
