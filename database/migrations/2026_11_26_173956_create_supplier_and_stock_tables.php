<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('suppliers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 160);
            $table->string('code', 40)->nullable();
            $table->string('contact_name', 120)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('phone', 30)->nullable();
            $table->text('address')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code'], 'suppliers_tenant_code_unique');
            $table->unique(['id', 'tenant_id'], 'suppliers_id_tenant_unique');
            $table->index(['tenant_id', 'is_active'], 'suppliers_tenant_active_idx');
        });

        Schema::create('stock_levels', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('unit_id');
            $table->decimal('quantity', 14, 3)->unsigned()->default(0);
            $table->decimal('reserved_quantity', 14, 3)->unsigned()->default(0);
            $table->timestamps();

            // Le type UNSIGNED interdit les quantités négatives sur MySQL et SQLite.
            // Le niveau de stock est suivi par produit/établissement/unité ; les variantes
            // sont tracées dans les mouvements, ce qui rend l'unicité portable sur SQLite et MySQL.
            $table->unique(
                ['tenant_id', 'establishment_id', 'product_id', 'unit_id'],
                'stock_levels_scope_unique',
            );
            $table->unique(['id', 'tenant_id'], 'stock_levels_id_tenant_unique');
            $table->index(['tenant_id', 'product_id'], 'stock_levels_tenant_product_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'stock_levels_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->cascadeOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'stock_levels_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->cascadeOnDelete();
            $table->foreign(['variant_id', 'tenant_id'], 'stock_levels_variant_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('product_variants')
                ->cascadeOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
        });

        Schema::create('stock_lots', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('stock_level_id');
            $table->string('lot_number', 80)->default('');
            $table->decimal('quantity', 14, 3)->unsigned()->default(0);
            $table->date('expiry_date')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'stock_level_id', 'lot_number'], 'stock_lots_scope_unique');
            $table->index(['tenant_id', 'expiry_date'], 'stock_lots_expiry_idx');
            $table->foreign(['stock_level_id', 'tenant_id'], 'stock_lots_level_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('stock_levels')
                ->cascadeOnDelete();
        });

        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('unit_id');
            $table->unsignedBigInteger('stock_level_id')->nullable();
            $table->string('type', 40);
            $table->decimal('quantity', 14, 3);
            $table->string('source_type', 80)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('reference', 120)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'created_at'], 'stock_movements_tenant_date_idx');
            $table->index(['tenant_id', 'source_type', 'source_id'], 'stock_movements_source_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'stock_movements_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'stock_movements_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign(['variant_id', 'tenant_id'], 'stock_movements_variant_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('product_variants')
                ->restrictOnDelete();
            $table->foreign(['stock_level_id', 'tenant_id'], 'stock_movements_level_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('stock_levels')
                ->restrictOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('stock_lots');
        Schema::dropIfExists('stock_levels');
        Schema::dropIfExists('suppliers');
    }
};
