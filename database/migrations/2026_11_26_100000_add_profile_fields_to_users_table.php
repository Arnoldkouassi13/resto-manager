<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->uuid('uuid')->nullable()->unique()->after('id');
            $table->string('phone', 30)->nullable()->after('email');
            $table->string('status', 20)->default('active')->index()->after('password');
            $table->boolean('is_platform_admin')->default(false)->index()->after('status');
            $table->string('locale', 5)->default('fr')->after('is_platform_admin');
            $table->string('timezone', 64)->nullable()->after('locale');
            $table->string('avatar_path')->nullable()->after('timezone');
            $table->timestamp('last_login_at')->nullable()->after('avatar_path');
            $table->timestamp('password_changed_at')->nullable()->after('last_login_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropUnique('users_uuid_unique');
            $table->dropIndex(['status']);
            $table->dropIndex(['is_platform_admin']);
            $table->dropColumn([
                'uuid',
                'phone',
                'status',
                'is_platform_admin',
                'locale',
                'timezone',
                'avatar_path',
                'last_login_at',
                'password_changed_at',
            ]);
        });
    }
};
