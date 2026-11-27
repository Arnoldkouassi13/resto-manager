<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->foreignId('opened_by')->constrained('users')->restrictOnDelete();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('reference', 80);
            $table->unsignedBigInteger('opening_balance_minor')->default(0);
            $table->unsignedBigInteger('theoretical_balance_minor')->default(0);
            $table->unsignedBigInteger('counted_balance_minor')->nullable();
            $table->bigInteger('difference_minor')->default(0);
            $table->char('currency_code', 3);
            $table->string('status', 20)->default('open');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
            $table->timestamps();

            $table->unique(['tenant_id', 'reference'], 'cash_sessions_tenant_reference_unique');
            $table->unique(['tenant_id', 'establishment_id', 'opened_by', 'opened_at'], 'cash_sessions_opening_unique');
            $table->unique(['id', 'tenant_id'], 'cash_sessions_id_tenant_unique');
            $table->index(['tenant_id', 'status'], 'cash_sessions_tenant_status_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'cash_sessions_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('cash_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('cash_session_id');
            $table->string('type', 20);
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency_code', 3);
            $table->string('reason', 120);
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->index(['tenant_id', 'cash_session_id', 'created_at'], 'cash_movements_session_idx');
            $table->foreign(['cash_session_id', 'tenant_id'], 'cash_movements_session_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('cash_sessions')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cash_movements');
        Schema::dropIfExists('cash_sessions');
    }
};
