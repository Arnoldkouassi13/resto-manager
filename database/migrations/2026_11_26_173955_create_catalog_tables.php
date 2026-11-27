<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('parent_id')->nullable();
            $table->string('name', 120);
            $table->string('slug', 120);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'slug'], 'categories_tenant_slug_unique');
            $table->unique(['id', 'tenant_id'], 'categories_id_tenant_unique');
            $table->index(['tenant_id', 'parent_id'], 'categories_tenant_parent_idx');
            $table->foreign(['parent_id', 'tenant_id'], 'categories_parent_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('categories')
                ->cascadeOnDelete();
        });

        Schema::create('products', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedBigInteger('base_unit_id');
            $table->string('name', 160);
            $table->string('slug', 160);
            $table->string('sku', 80)->nullable();
            $table->text('description')->nullable();
            $table->boolean('is_service')->default(false);
            $table->boolean('track_stock')->default(true);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'slug'], 'products_tenant_slug_unique');
            $table->unique(['tenant_id', 'sku'], 'products_tenant_sku_unique');
            $table->unique(['id', 'tenant_id'], 'products_id_tenant_unique');
            $table->index(['tenant_id', 'category_id'], 'products_tenant_category_idx');
            $table->foreign(['category_id', 'tenant_id'], 'products_category_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('categories')
                ->restrictOnDelete();
            $table->foreign('base_unit_id')->references('id')->on('units')->restrictOnDelete();
        });

        Schema::create('product_variants', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('name', 120);
            $table->string('sku', 80)->nullable();
            $table->string('barcode', 64)->nullable();
            $table->json('attributes')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'sku'], 'variants_tenant_sku_unique');
            $table->unique(['tenant_id', 'barcode'], 'variants_tenant_barcode_unique');
            $table->unique(['id', 'tenant_id'], 'variants_id_tenant_unique');
            $table->index(['tenant_id', 'product_id'], 'variants_tenant_product_idx');
            $table->foreign(['product_id', 'tenant_id'], 'variants_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->cascadeOnDelete();
        });

        Schema::create('product_prices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('establishment_id')->nullable();
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('price_minor');
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->foreignId('tax_rate_id')->nullable()->constrained('tax_rates')->nullOnDelete();
            $table->timestamp('effective_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['tenant_id', 'product_id', 'effective_at'], 'product_prices_lookup_idx');
            $table->foreign(['product_id', 'tenant_id'], 'product_prices_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->cascadeOnDelete();
            $table->foreign(['variant_id', 'tenant_id'], 'product_prices_variant_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('product_variants')
                ->cascadeOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'product_prices_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_prices');
        Schema::dropIfExists('product_variants');
        Schema::dropIfExists('products');
        Schema::dropIfExists('categories');
    }
};
