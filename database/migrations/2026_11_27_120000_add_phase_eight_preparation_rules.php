<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const TICKET_STATUSES = "'new', 'pending', 'preparing', 'ready', 'handed', 'cancelled'";

    /**
     * @var array<int, array{name: string, expression: string}>
     */
    private const CHECKS = [
        [
            'name' => 'station_tickets_status_valid',
            'expression' => 'status IN ('.self::TICKET_STATUSES.')',
        ],
        [
            'name' => 'station_tickets_started_after_received',
            'expression' => 'started_at IS NULL OR received_at IS NULL OR started_at >= received_at',
        ],
        [
            'name' => 'station_tickets_ready_after_started',
            'expression' => 'ready_at IS NULL OR started_at IS NULL OR ready_at >= started_at',
        ],
        [
            'name' => 'station_tickets_handed_after_ready',
            'expression' => 'handed_at IS NULL OR ready_at IS NULL OR handed_at >= ready_at',
        ],
    ];

    public function up(): void
    {
        Schema::table('station_tickets', function (Blueprint $table): void {
            $table->index(['tenant_id', 'order_id'], 'station_tickets_tenant_order_idx');
        });

        foreach (self::CHECKS as $check) {
            DB::statement(sprintf(
                'ALTER TABLE station_tickets ADD CONSTRAINT %s CHECK (%s)',
                $check['name'],
                $check['expression'],
            ));
        }
    }

    public function down(): void
    {
        $dropCheck = DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE station_tickets DROP CONSTRAINT %s'
            : 'ALTER TABLE station_tickets DROP CHECK %s';

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($dropCheck, $check['name']));
        }

        Schema::table('station_tickets', function (Blueprint $table): void {
            $table->dropIndex('station_tickets_tenant_order_idx');
        });
    }
};
