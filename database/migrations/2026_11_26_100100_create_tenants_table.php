<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenants', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 120);
            $table->string('slug', 80)->unique();
            $table->string('legal_name')->nullable();
            $table->string('email')->nullable();
            $table->string('phone', 30)->nullable();
            $table->char('country_code', 2)->default('CI');
            $table->char('currency', 3)->default('XOF');
            $table->string('timezone', 64)->default('Africa/Abidjan');
            $table->string('locale', 5)->default('fr');
            $table->string('status', 20)->default('trial')->index();
            $table->string('plan_code', 30)->default('starter')->index();
            $table->timestamp('trial_ends_at')->nullable();
            $table->timestamp('subscription_ends_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['status', 'created_at'], 'tenants_status_created_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenants');
    }
};
