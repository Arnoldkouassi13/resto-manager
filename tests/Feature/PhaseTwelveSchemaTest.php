<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Support\MfaService;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

final class PhaseTwelveSchemaTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
    }

    public function test_mfa_columns_and_recovery_table_exist(): void
    {
        foreach (['mfa_secret', 'mfa_enabled_at', 'mfa_last_used_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('users', $column), "La colonne users.{$column} est absente.");
        }

        $this->assertTrue(Schema::hasTable('mfa_recovery_codes'));

        foreach (['user_id', 'code_hash', 'used_at'] as $column) {
            $this->assertTrue(Schema::hasColumn('mfa_recovery_codes', $column));
        }
    }

    public function test_recovery_code_hashes_are_unique_per_user(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $userId = (int) $scenario['manager']->id;
        $now = now();
        $row = [
            'user_id' => $userId,
            'code_hash' => 'hash-unique',
            'created_at' => $now,
            'updated_at' => $now,
        ];

        DB::table('mfa_recovery_codes')->insert($row);

        try {
            DB::table('mfa_recovery_codes')->insert($row);
            $this->fail('Le doublon de code de récupération aurait dû être refusé.');
        } catch (QueryException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_mfa_secret_is_never_serialized(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $user = $scenario['owner'];
        $user->forceFill(['mfa_secret' => 'secret-chiffré'])->save();

        $this->assertArrayNotHasKey('mfa_secret', $user->toArray());
        $this->assertArrayNotHasKey('mfa_secret', $user->attributesToArray());
    }

    public function test_permissions_and_roles_remain_frozen_after_phase_twelve(): void
    {
        $scenario = $this->buildRestaurantScenario();

        $this->assertSame(46, Permission::query()->count());
        $this->assertSame(9, $this->tenantBypass(fn (): int => Role::query()
            ->where('tenant_id', $scenario['tenant']->id)
            ->count()));
        $this->assertSame(0, Permission::query()->where('slug', 'like', 'mfa.%')->count());
        $this->assertSame(0, Permission::query()->where('slug', 'like', 'token.%')->count());
    }

    public function test_security_defaults_are_safe(): void
    {
        $this->assertFalse((bool) config('resto.security.enforce_mfa'));
        $this->assertSame(['owner'], config('resto.security.require_mfa_for_roles'));
        $this->assertSame(43200, (int) config('sanctum.expiration'));
        $this->assertStringStartsWith('resto_', (string) config('sanctum.token_prefix'));
        $this->assertSame([], config('resto.security.trusted_proxies'));
    }

    public function test_users_without_mfa_are_not_forced_by_default(): void
    {
        /** @var User $user */
        $user = User::factory()->create(['email' => 'plain-user@resto.test']);

        $this->assertFalse($user->hasMfaEnabled());
        $this->assertFalse(app(MfaService::class)->isRequiredFor($user));
    }
}
