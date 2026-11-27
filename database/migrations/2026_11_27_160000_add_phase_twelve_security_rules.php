<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->text('mfa_secret')->nullable()->after('password_changed_at');
            $table->timestamp('mfa_enabled_at')->nullable()->after('mfa_secret');
            $table->timestamp('mfa_last_used_at')->nullable()->after('mfa_enabled_at');
        });

        Schema::create('mfa_recovery_codes', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('code_hash', 255);
            $table->timestamp('used_at')->nullable();
            $table->timestamps();

            $table->unique(['user_id', 'code_hash'], 'mfa_recovery_user_code_unique');
            $table->index(['user_id', 'used_at'], 'mfa_recovery_user_used_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mfa_recovery_codes');

        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['mfa_secret', 'mfa_enabled_at', 'mfa_last_used_at']);
        });
    }
};
