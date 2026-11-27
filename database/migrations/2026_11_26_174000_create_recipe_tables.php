<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recipes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('product_id');
            $table->string('name', 160);
            $table->string('slug', 160);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'slug'], 'recipes_tenant_slug_unique');
            $table->unique(['id', 'tenant_id'], 'recipes_id_tenant_unique');
            $table->foreign(['product_id', 'tenant_id'], 'recipes_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
        });

        Schema::create('recipe_versions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('recipe_id');
            $table->unsignedInteger('version');
            $table->decimal('yield_quantity', 14, 3)->unsigned()->default(1);
            $table->unsignedBigInteger('yield_unit_id');
            $table->unsignedBigInteger('cost_minor')->nullable();
            $table->timestamp('effective_at')->nullable();
            $table->boolean('is_active')->default(false);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'recipe_id', 'version'], 'recipe_versions_scope_unique');
            $table->unique(['id', 'tenant_id'], 'recipe_versions_id_tenant_unique');
            $table->index(['tenant_id', 'is_active', 'effective_at'], 'recipe_versions_active_idx');
            $table->foreign(['recipe_id', 'tenant_id'], 'recipe_versions_recipe_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipes')
                ->cascadeOnDelete();
            $table->foreign('yield_unit_id')->references('id')->on('units')->restrictOnDelete();
        });

        Schema::create('recipe_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('recipe_version_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('quantity', 14, 3)->unsigned();
            $table->boolean('is_optional')->default(false);
            $table->timestamps();

            $table->unique(['tenant_id', 'recipe_version_id', 'product_id'], 'recipe_items_scope_unique');
            $table->foreign(['recipe_version_id', 'tenant_id'], 'recipe_items_version_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipe_versions')
                ->cascadeOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'recipe_items_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
        });

        Schema::create('production_orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('recipe_version_id');
            $table->string('reference', 80);
            $table->decimal('planned_quantity', 14, 3)->unsigned();
            $table->decimal('produced_quantity', 14, 3)->unsigned()->default(0);
            $table->string('status', 20)->default('planned');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'production_orders_tenant_reference_unique');
            $table->index(['tenant_id', 'status'], 'production_orders_tenant_status_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'production_orders_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['recipe_version_id', 'tenant_id'], 'production_orders_version_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('recipe_versions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_orders');
        Schema::dropIfExists('recipe_items');
        Schema::dropIfExists('recipe_versions');
        Schema::dropIfExists('recipes');
    }
};
