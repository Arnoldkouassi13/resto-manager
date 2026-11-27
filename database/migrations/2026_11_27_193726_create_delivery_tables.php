<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Les contraintes de checkout sont reconstruites hors transaction sur SQLite.
     */
    public $withinTransaction = false;

    /**
     * @var array<int, array{table: string, name: string, expression: string}>
     */
    private const CHECKS = [
        [
            'table' => 'deliveries',
            'name' => 'deliveries_status_valid',
            'expression' => "status IN ('to_assign', 'assigned', 'picked_up', 'on_the_way', 'delivered', 'cancelled')",
        ],
        [
            'table' => 'deliveries',
            'name' => 'deliveries_amounts_nonnegative',
            'expression' => 'total_minor >= 0 AND amount_to_remit_minor >= 0',
        ],
        [
            'table' => 'deliveries',
            'name' => 'deliveries_timestamps_coherent',
            'expression' => 'assigned_at IS NULL OR picked_up_at IS NULL OR picked_up_at >= assigned_at',
        ],
        [
            'table' => 'delivery_status_history',
            'name' => 'delivery_status_history_to_status_valid',
            'expression' => "to_status IN ('to_assign', 'assigned', 'picked_up', 'on_the_way', 'delivered', 'cancelled')",
        ],
        [
            'table' => 'delivery_status_history',
            'name' => 'delivery_status_history_from_status_valid',
            'expression' => "from_status IS NULL OR from_status IN ('to_assign', 'assigned', 'picked_up', 'on_the_way', 'delivered', 'cancelled')",
        ],
    ];

    public function up(): void
    {
        Schema::create('deliveries', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('order_id');
            $table->string('number', 40);
            $table->string('status', 20)->default('to_assign');
            $table->unsignedBigInteger('zone_id')->nullable();
            $table->unsignedBigInteger('driver_employee_id')->nullable();
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->text('address');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->unsignedBigInteger('amount_to_remit_minor')->default(0);
            $table->char('currency_code', 3);
            $table->timestamp('expected_at')->nullable();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamp('picked_up_at')->nullable();
            $table->timestamp('on_the_way_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'number'], 'deliveries_scope_number_unique');
            $table->unique(['order_id', 'tenant_id'], 'deliveries_order_tenant_unique');
            $table->unique(['id', 'tenant_id'], 'deliveries_id_tenant_unique');
            $table->index(['tenant_id', 'establishment_id', 'status', 'created_at'], 'deliveries_queue_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'deliveries_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['order_id', 'tenant_id'], 'deliveries_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
            $table->foreign(['zone_id', 'tenant_id'], 'deliveries_zone_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('service_zones')
                ->restrictOnDelete();
            $table->foreign(['driver_employee_id', 'tenant_id'], 'deliveries_driver_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('employees')
                ->restrictOnDelete();
        });

        Schema::create('delivery_status_history', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('delivery_id');
            $table->string('from_status', 20)->nullable();
            $table->string('to_status', 20);
            $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at');
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'delivery_status_history_id_tenant_unique');
            $table->index(['tenant_id', 'delivery_id', 'changed_at'], 'delivery_status_history_lookup_idx');
            $table->foreign(['delivery_id', 'tenant_id'], 'delivery_status_history_delivery_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('deliveries')
                ->restrictOnDelete();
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
        $dropCheck = DB::connection()->getDriverName() === 'sqlite'
            ? 'ALTER TABLE %s DROP CONSTRAINT %s'
            : 'ALTER TABLE %s DROP CHECK %s';

        foreach (array_reverse(self::CHECKS) as $check) {
            DB::statement(sprintf($dropCheck, $check['table'], $check['name']));
        }

        Schema::dropIfExists('delivery_status_history');
        Schema::dropIfExists('deliveries');
    }
};
