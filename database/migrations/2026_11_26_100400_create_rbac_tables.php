<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('slug', 80);
            $table->string('description')->nullable();
            $table->boolean('is_system')->default(false);
            $table->unsignedSmallInteger('level')->default(10);
            $table->timestamps();

            $table->unique(['tenant_id', 'slug'], 'roles_tenant_slug_unique');
            $table->unique(['id', 'tenant_id'], 'roles_id_tenant_unique');
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 120)->unique();
            $table->string('module', 40)->index();
            $table->string('description')->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('role_id');
            $table->foreignId('permission_id')->constrained()->cascadeOnDelete();

            $table->primary(['role_id', 'permission_id'], 'role_permissions_primary');
            $table->unique(['tenant_id', 'role_id', 'permission_id'], 'role_permissions_tenant_unique');
            $table->foreign(['role_id', 'tenant_id'], 'role_permissions_role_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('roles')
                ->cascadeOnDelete();
        });

        Schema::create('user_establishment_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('establishment_id');
            $table->unsignedBigInteger('role_id');
            $table->foreignId('assigned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('assigned_at')->nullable();
            $table->timestamps();

            $table->unique(
                ['user_id', 'establishment_id', 'role_id'],
                'uer_user_est_role_unique',
            );
            $table->index(['tenant_id', 'user_id'], 'uer_tenant_user_idx');
            $table->index(['tenant_id', 'establishment_id'], 'uer_tenant_est_idx');

            // FK composites : impossible d'affecter un rôle ou un établissement
            // appartenant à une autre entreprise, même via un insert SQL direct.
            $table->foreign(['user_id', 'tenant_id'], 'uer_user_tenant_fk')
                ->references(['user_id', 'tenant_id'])
                ->on('tenant_users')
                ->cascadeOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'uer_est_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->cascadeOnDelete();
            $table->foreign(['role_id', 'tenant_id'], 'uer_role_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('roles')
                ->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('user_establishment_roles');
        Schema::dropIfExists('role_permissions');
        Schema::dropIfExists('permissions');
        Schema::dropIfExists('roles');
    }
};
