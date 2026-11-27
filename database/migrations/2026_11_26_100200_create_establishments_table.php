<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('establishments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('slug', 80);
            $table->string('code', 20);
            $table->string('type', 20)->default('restaurant');
            $table->string('address')->nullable();
            $table->string('city', 80)->nullable();
            $table->char('country_code', 2)->default('CI');
            $table->string('phone', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('timezone', 64)->nullable();
            $table->char('currency', 3)->nullable();
            $table->boolean('is_active')->default(true)->index();
            $table->timestamp('opened_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['tenant_id', 'slug'], 'establishments_tenant_slug_unique');
            $table->unique(['tenant_id', 'code'], 'establishments_tenant_code_unique');
            // Clé nécessaire aux FK composites qui garantissent la cohérence tenant.
            $table->unique(['id', 'tenant_id'], 'est_id_tenant_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('establishments');
    }
};
