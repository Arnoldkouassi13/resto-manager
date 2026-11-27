<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('reference', 80);
            $table->string('status', 20)->default('open');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'inventory_sessions_tenant_reference_unique');
            $table->unique(['id', 'tenant_id'], 'inventory_sessions_id_tenant_unique');
            $table->index(['tenant_id', 'status'], 'inventory_sessions_tenant_status_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'inventory_sessions_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('inventory_counts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('inventory_session_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('theoretical_quantity', 14, 3)->unsigned()->default(0);
            $table->decimal('counted_quantity', 14, 3)->unsigned();
            $table->decimal('difference_quantity', 14, 3)->default(0);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'inventory_session_id', 'product_id'], 'inventory_counts_scope_unique');
            $table->foreign(['inventory_session_id', 'tenant_id'], 'inventory_counts_session_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('inventory_sessions')
                ->cascadeOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'inventory_counts_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
        });

        Schema::create('transfers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('from_establishment_id');
            $table->unsignedBigInteger('to_establishment_id');
            $table->string('reference', 80);
            $table->string('status', 20)->default('draft');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('shipped_at')->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'transfers_tenant_reference_unique');
            $table->unique(['id', 'tenant_id'], 'transfers_id_tenant_unique');
            $table->index(['tenant_id', 'status'], 'transfers_tenant_status_idx');
            $table->foreign(['from_establishment_id', 'tenant_id'], 'transfers_from_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['to_establishment_id', 'tenant_id'], 'transfers_to_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('transfer_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('transfer_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('unit_id');
            $table->decimal('quantity', 14, 3)->unsigned();
            $table->decimal('received_quantity', 14, 3)->unsigned()->default(0);
            $table->timestamps();

            $table->unique(['tenant_id', 'transfer_id', 'product_id'], 'transfer_items_scope_unique');
            $table->foreign(['transfer_id', 'tenant_id'], 'transfer_items_transfer_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('transfers')
                ->cascadeOnDelete();
            $table->foreign(['product_id', 'tenant_id'], 'transfer_items_product_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
            $table->foreign('unit_id')->references('id')->on('units')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('transfer_items');
        Schema::dropIfExists('transfers');
        Schema::dropIfExists('inventory_counts');
        Schema::dropIfExists('inventory_sessions');
    }
};
