<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employees', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('establishment_id');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('employee_number', 40);
            $table->string('name', 120);
            $table->string('position', 120)->nullable();
            $table->string('email', 160)->nullable();
            $table->string('phone', 30)->nullable();
            $table->date('hired_at')->nullable();
            $table->date('left_at')->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamps();

            $table->unique(['tenant_id', 'employee_number'], 'employees_tenant_number_unique');
            $table->unique(['id', 'tenant_id'], 'employees_id_tenant_unique');
            $table->index(['tenant_id', 'status'], 'employees_tenant_status_idx');
            $table->foreign(['establishment_id', 'tenant_id'], 'employees_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });

        Schema::create('attendances', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('tenant_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('employee_id');
            $table->unsignedBigInteger('establishment_id');
            $table->date('work_date');
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->decimal('worked_minutes', 8, 2)->unsigned()->default(0);
            $table->string('status', 20)->default('present');
            $table->text('notes')->nullable();
            $table->foreignId('created_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['tenant_id', 'employee_id', 'work_date'], 'attendances_tenant_employee_date_unique');
            $table->index(['tenant_id', 'work_date'], 'attendances_tenant_date_idx');
            $table->foreign(['employee_id', 'tenant_id'], 'attendances_employee_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('employees')
                ->restrictOnDelete();
            $table->foreign(['establishment_id', 'tenant_id'], 'attendances_establishment_tenant_fk')
                ->references(['id', 'tenant_id'])
                ->on('establishments')
                ->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attendances');
        Schema::dropIfExists('employees');
    }
};
