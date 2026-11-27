<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscription_invoices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->string('number', 40);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->date('period_start');
            $table->date('period_end');
            $table->string('status', 20)->default('pending');
            $table->timestamp('paid_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'number'], 'subscription_invoices_tenant_number_unique');
            $table->index(['tenant_id', 'period_end'], 'subscription_invoices_period_idx');
        });

        Schema::create('devices', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('establishment_id');
            $table->uuid('uuid')->unique('devices_uuid_unique');
            $table->string('name', 120)->nullable();
            $table->string('platform', 40)->nullable();
            $table->string('app_version', 40)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->unique(['id', 'tenant_id'], 'devices_id_tenant_unique');
            $table->index(['tenant_id', 'revoked_at'], 'devices_tenant_revoked_idx');
            $table->foreign(['user_id', 'tenant_id'], 'devices_user_tenant_fk')
                ->references(['user_id', 'tenant_id'])
                ->on('tenant_users')
                ->restrictOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'devices_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('sync_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('device_id')->nullable();
            $table->uuid('uuid')->unique('sync_events_uuid_unique');
            $table->string('entity_type', 80);
            $table->unsignedBigInteger('entity_id')->nullable();
            $table->string('idempotency_key', 120);
            $table->json('payload')->nullable();
            $table->string('status', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'idempotency_key'], 'sync_events_tenant_idempotency_unique');
            $table->unique(['id', 'tenant_id'], 'sync_events_id_tenant_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'sync_events_queue_idx');
            $table->foreign(['device_id', 'tenant_id'], 'sync_events_device_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('devices')
                ->restrictOnDelete();
        });

        Schema::create('mobile_money_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('payment_id');
            $table->string('provider', 40);
            $table->string('provider_reference', 120)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('status', 20)->default('pending');
            $table->json('callback_payload')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'provider_reference'], 'mobile_money_provider_reference_unique');
            $table->index(['tenant_id', 'status', 'created_at'], 'mobile_money_status_idx');
            $table->foreign(['payment_id', 'tenant_id'], 'mobile_money_payment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('payments')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mobile_money_payments');
        Schema::dropIfExists('sync_events');
        Schema::dropIfExists('devices');
        Schema::dropIfExists('subscription_invoices');
    }
};
