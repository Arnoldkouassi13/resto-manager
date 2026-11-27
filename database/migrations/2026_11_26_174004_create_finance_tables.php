<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('expense_categories', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('slug', 120);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'slug'], 'expense_categories_tenant_slug_unique');
            $table->unique(['id', 'tenant_id'], 'expense_categories_id_tenant_unique');
        });

        Schema::create('treasury_accounts', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id')->nullable();
            $table->string('name', 120);
            $table->string('code', 40);
            $table->char('currency_code', 3);
            $table->unsignedBigInteger('opening_balance_minor')->default(0);
            $table->unsignedBigInteger('current_balance_minor')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['tenant_id', 'code'], 'treasury_accounts_tenant_code_unique');
            $table->unique(['id', 'tenant_id'], 'treasury_accounts_id_tenant_unique');
            $table->foreign(['establishment_id', 'tenant_id'], 'treasury_accounts_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('expenses', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('expense_category_id');
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->string('reference', 80);
            $table->string('description', 160);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->decimal('exchange_rate', 20, 8)->default(1);
            $table->string('status', 20)->default('pending');
            $table->date('expense_date');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'expenses_tenant_reference_unique');
            $table->index(['tenant_id', 'expense_date'], 'expenses_tenant_date_idx');
            $table->foreign(['expense_category_id', 'tenant_id'], 'expenses_category_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('expense_categories')
                ->restrictOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'expenses_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(['supplier_id', 'tenant_id'], 'expenses_supplier_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('suppliers')
                ->restrictOnDelete();
        });

        Schema::create('treasury_transactions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('treasury_account_id');
            $table->string('direction', 10);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('source_type', 80)->nullable();
            $table->unsignedBigInteger('source_id')->nullable();
            $table->string('description', 160);
            $table->date('transaction_date');
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'transaction_date'], 'treasury_transactions_tenant_date_idx');
            $table->index(['tenant_id', 'source_type', 'source_id'], 'treasury_transactions_source_idx');
            $table->foreign(['treasury_account_id', 'tenant_id'], 'treasury_transactions_account_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('treasury_accounts')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('treasury_transactions');
        Schema::dropIfExists('expenses');
        Schema::dropIfExists('treasury_accounts');
        Schema::dropIfExists('expense_categories');
    }
};
