<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('number', 40);
            $table->string('channel', 20)->default('dine_in');
            $table->string('status', 20)->default('pending');
            $table->string('customer_name', 120)->nullable();
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->char('currency_code', 3);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('placed_at')->nullable();
            $table->timestamp('served_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'establishment_id', 'number'], 'orders_scope_number_unique');
            $table->unique(['id', 'tenant_id'], 'orders_id_tenant_unique');
            $table->index(['tenant_id', 'created_at'], 'orders_tenant_date_idx');
            $table->index(['tenant_id', 'status'], 'orders_tenant_status_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'orders_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->string('product_name', 160);
            $table->decimal('quantity', 12, 3)->unsigned();
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('total_minor');
            $table->text('notes')->nullable();
            $table->string('status', 20)->default('pending');
            $table->timestamps();

            $table->index(['tenant_id', 'order_id'], 'order_items_tenant_order_idx');
            $table->foreign(['order_id', 'tenant_id'], 'order_items_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->cascadeOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'order_items_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign(['variant_id', 'tenant_id'], 'order_items_variant_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('product_variants')
                ->restrictOnDelete();
        });

        Schema::create('kitchen_tickets', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_id');
            $table->string('station', 60)->nullable();
            $table->string('status', 20)->default('pending');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamps();

            $table->index(['tenant_id', 'status', 'created_at'], 'kitchen_tickets_queue_idx');
            $table->foreign(['order_id', 'tenant_id'], 'kitchen_tickets_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('kitchen_tickets');
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
