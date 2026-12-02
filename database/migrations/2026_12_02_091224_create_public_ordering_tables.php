<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('establishment_order_settings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->boolean('is_enabled')->default(false);
            $table->boolean('table_ordering_enabled')->default(true);
            $table->boolean('counter_ordering_enabled')->default(true);
            $table->boolean('takeaway_ordering_enabled')->default(true);
            $table->boolean('online_payment_enabled')->default(false);
            $table->string('notice', 500)->nullable();
            $table->timestamps();

            $table->unique(
                ['tenant_id', 'establishment_id'],
                'establishment_order_settings_scope_unique',
            );
            $table->foreign(
                ['establishment_id', 'tenant_id'],
                'establishment_order_settings_establishment_tenant_fk',
            )
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('order_requests', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('public_token', 64)->unique();
            $table->string('idempotency_key', 64)->nullable();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('dining_table_id')->nullable();
            $table->string('channel', 20);
            $table->string('source', 20);
            $table->string('status', 20)->default('pending');
            $table->string('customer_name', 120)->nullable();
            $table->string('customer_phone', 30)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('total_minor')->default(0);
            $table->char('currency_code', 3);
            $table->string('payment_method', 20)->default('counter');
            $table->string('payment_status', 20)->default('unpaid');
            $table->string('payment_reference', 120)->nullable();
            $table->unsignedBigInteger('accepted_order_id')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->string('rejection_reason', 240)->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'order_requests_id_tenant_unique');
            $table->unique(
                ['tenant_id', 'establishment_id', 'idempotency_key'],
                'order_requests_idempotency_unique',
            );
            $table->index(
                ['tenant_id', 'establishment_id', 'status', 'created_at'],
                'order_requests_queue_idx',
            );
            $table->index(['tenant_id', 'dining_table_id'], 'order_requests_table_idx');
            $table->foreign(
                ['establishment_id', 'tenant_id'],
                'order_requests_establishment_tenant_fk',
            )
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
            $table->foreign(
                ['dining_table_id', 'tenant_id'],
                'order_requests_table_tenant_fk',
            )
                ->references(['id', 'tenant_id'])
                ->on('dining_tables')
                ->restrictOnDelete();
        });

        Schema::create('order_request_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('order_request_id');
            $table->unsignedBigInteger('product_id');
            $table->unsignedBigInteger('variant_id')->nullable();
            $table->unsignedBigInteger('unit_id')->nullable();
            $table->string('product_name', 160);
            $table->string('variant_name', 120)->nullable();
            $table->decimal('quantity', 15, 3);
            $table->unsignedBigInteger('unit_price_minor');
            $table->unsignedBigInteger('total_minor');
            $table->string('notes', 1000)->nullable();
            $table->timestamps();

            $table->index(
                ['tenant_id', 'order_request_id'],
                'order_request_items_request_idx',
            );
            $table->foreign(
                ['order_request_id', 'tenant_id'],
                'order_request_items_request_tenant_fk',
            )
                ->references(['id', 'tenant_id'])
                ->on('order_requests')
                ->cascadeOnDelete();
            $table->foreign(
                ['product_id', 'tenant_id'],
                'order_request_items_product_tenant_fk',
            )
                ->references(['id', 'tenant_id'])
                ->on('products')
                ->restrictOnDelete();
        });

        Schema::table('dining_tables', function (Blueprint $table): void {
            $table->string('public_token', 64)->nullable()->after('code');
            $table->unique('public_token', 'dining_tables_public_token_unique');
        });

        DB::table('dining_tables')
            ->whereNull('public_token')
            ->orderBy('id')
            ->select('id')
            ->chunkById(200, function ($tables): void {
                foreach ($tables as $table) {
                    DB::table('dining_tables')
                        ->where('id', $table->id)
                        ->update(['public_token' => Str::random(48)]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table): void {
            $table->dropUnique('dining_tables_public_token_unique');
            $table->dropColumn('public_token');
        });

        Schema::dropIfExists('order_request_items');
        Schema::dropIfExists('order_requests');
        Schema::dropIfExists('establishment_order_settings');
    }
};
