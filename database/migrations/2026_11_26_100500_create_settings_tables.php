<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('key', 80);
            $table->json('value')->nullable();
            $table->string('value_type', 20)->default('string');
            $table->string('group_name', 40)->default('general');
            $table->timestamps();

            $table->unique(['tenant_id', 'key'], 'tenant_settings_tenant_key_unique');
        });

        Schema::create('establishment_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->string('key', 80);
            $table->json('value')->nullable();
            $table->string('value_type', 20)->default('string');
            $table->string('group_name', 40)->default('general');
            $table->timestamps();

            $table->unique(['establishment_id', 'key'], 'establishment_settings_est_key_unique');
            $table->foreign(['establishment_id', 'tenant_id'], 'est_settings_est_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('establishment_settings');
        Schema::dropIfExists('tenant_settings');
    }
};
