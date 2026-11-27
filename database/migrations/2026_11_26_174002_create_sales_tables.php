<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sales', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('order_id')->nullable();
            $table->string('number', 40);
            $table->string('status', 20)->default('draft');
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->unsignedBigInteger('subtotal_minor')->default(0);
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->string('idempotency_key', 80);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('validated_at')->nullable();
            $table->timestamps();

            // Une vente validée n'est jamais supprimée : aucun softDeletes ici.
            $table->unique(['tenant_id', 'number'], 'sales_tenant_number_unique');
            $table->unique(['tenant_id', 'idempotency_key'], 'sales_tenant_idempotency_unique');
            $table->unique(['id', 'tenant_id'], 'sales_id_tenant_unique');
            $table->index(['tenant_id', 'created_at'], 'sales_tenant_created_idx');
            $table->index(['tenant_id', 'validated_at'], 'sales_tenant_date_idx');
            $table->index(['tenant_id', 'status'], 'sales_tenant_status_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'sales_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['order_id', 'tenant_id'], 'sales_order_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('orders')
                ->restrictOnDelete();
        });

        Schema::create('sale_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sale_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('recipe_version_id')->nullable();
            $table->unsignedBigInteger('recipe_snapshot_id')->nullable();
            $table->string('product_name', 160);
            $table->decimal('quantity', 12, 3)->unsigned();
            $table->unsignedBigInteger('unit_price_minor');
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->unsignedBigInteger('tax_minor')->default(0);
            $table->unsignedBigInteger('discount_minor')->default(0);
            $table->unsignedBigInteger('total_minor');
            $table->char('currency_code', 3);
            $table->timestamps();

            $table->index(['tenant_id', 'sale_id'], 'sale_items_tenant_sale_idx');
            $table->foreign(['sale_id', 'tenant_id'], 'sale_items_sale_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('sales')
                ->restrictOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'sale_items_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign(['recipe_version_id', 'tenant_id'], 'sale_items_recipe_version_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipe_versions')
                ->restrictOnDelete();
        });

        Schema::create('payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sale_id');
            $table->string('method', 40);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->string('status', 20)->default('pending');
            $table->string('provider_reference', 120)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'payments_id_tenant_unique');
            $table->unique(['tenant_id', 'provider_reference'], 'payments_tenant_provider_reference_unique');
            $table->index(['tenant_id', 'created_at'], 'payments_tenant_created_idx');
            $table->index(['tenant_id', 'status', 'created_at'], 'payments_tenant_status_idx');
            $table->foreign(['sale_id', 'tenant_id'], 'payments_sale_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('sales')
                ->restrictOnDelete();
        });

        Schema::create('refunds', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sale_id');
            $table->unsignedBigInteger('payment_id')->nullable();
            $table->string('number', 40);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->string('reason', 120);
            $table->string('status', 20)->default('pending');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number'], 'refunds_tenant_number_unique');
            $table->index(['tenant_id', 'sale_id'], 'refunds_tenant_sale_idx');
            $table->foreign(['sale_id', 'tenant_id'], 'refunds_sale_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('sales')
                ->restrictOnDelete();
            $table->foreign(['payment_id', 'tenant_id'], 'refunds_payment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payments')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('sale_items');
        Schema::dropIfExists('sales');
    }
};
