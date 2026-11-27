<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

final class TokenApiTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    public function test_token_routes_require_authentication(): void
    {
        $this->getJson('/api/v1/tokens')->assertUnauthorized();
        $this->postJson('/api/v1/tokens', ['name' => 'Test'])->assertUnauthorized();
        $this->deleteJson('/api/v1/tokens/1')->assertUnauthorized();
    }

    public function test_user_can_create_list_and_revoke_a_scoped_token(): void
    {
        $scenario = $this->buildRestaurantScenario();
        Sanctum::actingAs($scenario['manager']);

        $created = $this->postJson('/api/v1/tokens', [
            'name' => 'Tablette cuisine',
            'abilities' => ['sales.create'],
        ])->assertCreated()->json('data');

        $this->assertStringContainsString('resto_', $created['token']);
        $this->assertSame(['sales.create', 'mfa-verified'], $created['abilities']);
        $this->assertNotNull($created['expires_at']);

        $tokenId = (int) $created['id'];
        $this->assertDatabaseHas('personal_access_tokens', [
            'id' => $tokenId,
            'tokenable_id' => $scenario['manager']->id,
            'name' => 'Tablette cuisine',
        ]);

        $this->getJson('/api/v1/tokens')
            ->assertOk()
            ->assertJsonPath('data.0.id', $tokenId)
            ->assertJsonMissingPath('data.0.token');

        $this->deleteJson('/api/v1/tokens/'.$tokenId)->assertOk();
        $this->assertDatabaseMissing('personal_access_tokens', ['id' => $tokenId]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'token.created']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'token.revoked']);
    }

    public function test_token_cannot_grant_permissions_the_user_does_not_have(): void
    {
        $scenario = $this->buildRestaurantScenario();
        Sanctum::actingAs($scenario['cashier']);

        $this->postJson('/api/v1/tokens', [
            'name' => 'Élévation',
            'abilities' => ['users.manage'],
        ])->assertUnprocessable()->assertJsonValidationErrors('abilities');

        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_id', $scenario['cashier']->id)
            ->count());
    }

    public function test_a_created_bearer_token_authenticates_the_api(): void
    {
        $scenario = $this->buildRestaurantScenario();
        /** @var User $user */
        $user = $scenario['manager'];
        $plain = $user->createToken('Lecteur', ['sales.create'], now()->addDays(30))->plainTextToken;

        $this->withToken($plain)
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('data.user.email', $user->email);
    }

    public function test_an_unknown_bearer_token_is_rejected(): void
    {
        $this->withToken('resto_token_inexistant')
            ->getJson('/api/v1/tokens')
            ->assertUnauthorized();
    }

    public function test_a_bearer_token_cannot_manage_tokens(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $plain = $scenario['manager']->createToken('Tablette', ['sales.create'])->plainTextToken;
        $tokenId = (int) DB::table('personal_access_tokens')->value('id');

        $this->withToken($plain)->getJson('/api/v1/tokens')->assertForbidden();
        $this->withToken($plain)->postJson('/api/v1/tokens', ['name' => 'Élévation'])->assertForbidden();
        $this->withToken($plain)->deleteJson('/api/v1/tokens/'.$tokenId)->assertForbidden();

        $this->assertSame(1, DB::table('personal_access_tokens')->count());
    }

    public function test_a_bearer_token_without_sales_create_cannot_sync_a_sale(): void
    {
        $scenario = $this->buildRestaurantScenario();
        /** @var User $user */
        $user = $scenario['manager'];
        $plain = $user->createToken('Lecteur seul', [])->plainTextToken;

        $headers = [
            'X-Tenant-Id' => (int) $scenario['tenant']->id,
            'X-Establishment-Id' => (int) $scenario['plateau']->id,
        ];
        $payload = [
            'uuid' => '1c9e3d5a-7c0f-4c2a-9a6e-0d4f2e6a8b11',
            'idempotency_key' => 'token-ability-key',
            'client_created_at' => now()->toIso8601String(),
            'lines' => [['product_id' => 1, 'quantity' => 1]],
        ];

        $this->withToken($plain)
            ->withHeaders($headers)
            ->postJson('/api/v1/sync/sales', $payload)
            ->assertForbidden();
    }
}
