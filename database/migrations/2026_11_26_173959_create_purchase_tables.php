<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('purchase_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('supplier_id');
            $table->unsignedBigInteger('establishment_id');
            $table->string('reference', 80);
            $table->string('status', 20)->default('draft');
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('ordered_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'purchase_orders_tenant_reference_unique');
            $table->unique(['id', 'tenant_id'], 'purchase_orders_id_tenant_unique');
            $table->index(['tenant_id', 'status'], 'purchase_orders_tenant_status_idx');
            $table->foreign(['supplier_id', 'tenant_id'], 'purchase_orders_supplier_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('suppliers')
                ->restrictOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'purchase_orders_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('purchase_order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('quantity', 14, 3)->unsigned();
            $table->decimal('received_quantity', 14, 3)->unsigned()->default(0);
            $table->unsignedBigInteger('unit_price_minor');
            $table->timestamps();

            $table->unique(['tenant_id', 'purchase_order_id', 'product_id'], 'purchase_order_items_scope_unique');
            $table->unique(['id', 'tenant_id'], 'purchase_order_items_id_tenant_unique');
            $table->foreign(['purchase_order_id', 'tenant_id'], 'purchase_order_items_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('purchase_orders')
                ->cascadeOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'purchase_order_items_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
        });

        Schema::create('purchase_receipts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('purchase_order_id');
            $table->unsignedBigInteger('establishment_id');
            $table->string('reference', 80);
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->foreignId('received_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('received_at');
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'purchase_receipts_tenant_reference_unique');
            $table->unique(['id', 'tenant_id'], 'purchase_receipts_id_tenant_unique');
            $table->foreign(['purchase_order_id', 'tenant_id'], 'purchase_receipts_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('purchase_orders')
                ->restrictOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'purchase_receipts_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('purchase_receipt_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('purchase_receipt_id');
            $table->unsignedBigInteger('purchase_order_item_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('quantity', 14, 3)->unsigned();
            $table->unsignedBigInteger('unit_price_minor');
            $table->date('expiry_date')->nullable();
            $table->string('lot_number', 80)->default('');
            $table->timestamps();

            $table->index(['tenant_id', 'purchase_receipt_id'], 'purchase_receipt_items_receipt_idx');
            $table->foreign(['purchase_receipt_id', 'tenant_id'], 'purchase_receipt_items_receipt_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('purchase_receipts')
                ->cascadeOnDelete();
            $table->foreign(['purchase_order_item_id', 'tenant_id'], 'purchase_receipt_items_order_item_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('purchase_order_items')
                ->restrictOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'purchase_receipt_items_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('purchase_receipt_items');
        Schema::dropIfExists('purchase_receipts');
        Schema::dropIfExists('purchase_order_items');
        Schema::dropIfExists('purchase_orders');
    }
};
