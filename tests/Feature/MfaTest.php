<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Support\MfaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Concerns\BuildsTenantScenario;
use Tests\TestCase;

final class MfaTest extends TestCase
{
    use BuildsTenantScenario;
    use RefreshDatabase;

    public function test_owner_can_enroll_and_verify_with_a_totp_code(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);

        $secret = $this->readEnrollmentSecret();

        $this->post('/mfa/enable', ['code' => $this->totp($secret), 'password' => 'Demo1234!'])
            ->assertRedirect('/mfa/challenge')
            ->assertSessionHas('success');

        $this->assertNotNull($scenario['owner']->fresh()->mfa_enabled_at);
        $this->assertSame(8, DB::table('mfa_recovery_codes')
            ->where('user_id', $scenario['owner']->id)
            ->whereNull('used_at')
            ->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_enabled']);

        $this->post('/mfa/verify', ['code' => $this->totp($secret)])
            ->assertRedirect('/dashboard');

        $this->get('/dashboard')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_verified']);
    }

    public function test_recovery_code_works_once_and_is_audited(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);

        $this->post('/mfa/enable', ['code' => $this->totp($this->readEnrollmentSecret()), 'password' => 'Demo1234!'])
            ->assertRedirect('/mfa/challenge');

        /** @var array<int, string> $codes */
        $codes = session('mfa.recovery_codes', []);
        $this->assertCount(8, $codes);

        app(MfaService::class)->clearVerification(request());

        $this->get('/dashboard')->assertRedirect('/mfa/challenge');

        $this->post('/mfa/verify', ['code' => $codes[0]])
            ->assertRedirect('/dashboard');

        $this->assertNotNull(DB::table('mfa_recovery_codes')
            ->where('user_id', $scenario['owner']->id)
            ->whereNotNull('used_at')
            ->first());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_recovery_used']);

        app(MfaService::class)->clearVerification(request());

        $this->from('/mfa/challenge')
            ->post('/mfa/verify', ['code' => $codes[0]])
            ->assertRedirect('/mfa/challenge')
            ->assertSessionHasErrors('code');

        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_failed']);
    }

    public function test_enforcement_redirects_owner_to_setup_and_blocks_json_requests(): void
    {
        config(['resto.security.enforce_mfa' => true]);

        $scenario = $this->buildRestaurantScenario();

        $this->post('/login', [
            'email' => $scenario['owner']->email,
            'password' => 'Demo1234!',
        ])->assertRedirect('/mfa/setup');

        $this->get('/dashboard')->assertRedirect('/mfa/setup');

        $this->getJson('/dashboard')
            ->assertForbidden()
            ->assertJsonPath('mfa_required', true);
    }

    public function test_unverified_enrolled_user_is_sent_to_challenge(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);

        $this->post('/mfa/enable', ['code' => $this->totp($this->readEnrollmentSecret()), 'password' => 'Demo1234!'])
            ->assertRedirect('/mfa/challenge');

        app(MfaService::class)->clearVerification(request());

        $this->get('/dashboard')->assertRedirect('/mfa/challenge');
        $this->getJson('/dashboard')
            ->assertForbidden()
            ->assertJsonPath('mfa_required', true);
    }

    public function test_wrong_totp_is_rejected_during_enrollment(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);
        $secret = $this->readEnrollmentSecret();

        $invalid = $this->totp($secret) === '123456' ? '654321' : '123456';

        $this->from('/mfa/setup')
            ->post('/mfa/enable', ['code' => $invalid, 'password' => 'Demo1234!'])
            ->assertRedirect('/mfa/setup')
            ->assertSessionHasErrors('code');

        $this->assertNull($scenario['owner']->fresh()->mfa_enabled_at);
    }

    public function test_mfa_attempts_are_rate_limited(): void
    {
        config(['resto.security.mfa_max_attempts' => 2]);

        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);

        $this->post('/mfa/enable', ['code' => $this->totp($this->readEnrollmentSecret()), 'password' => 'Demo1234!'])
            ->assertRedirect('/mfa/challenge');

        app(MfaService::class)->clearVerification(request());

        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->post('/mfa/verify', ['code' => '000000']);
        }

        $this->post('/mfa/verify', ['code' => '000000'])->assertStatus(429);
    }

    public function test_recovery_codes_can_be_regenerated_and_mfa_disabled(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $user = $scenario['owner'];
        $this->actingAs($user);
        $secret = $this->readEnrollmentSecret();

        $this->post('/mfa/enable', ['code' => $this->totp($secret), 'password' => 'Demo1234!'])
            ->assertRedirect('/mfa/challenge');

        $this->post('/mfa/recovery/regenerate', [
            'code' => $this->totp($secret),
            'password' => 'Demo1234!',
        ])->assertRedirect('/mfa/challenge');

        $this->assertCount(8, session('mfa.recovery_codes', []));
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_recovery_regenerated']);

        $this->post('/mfa/disable', [
            'code' => $this->totp($secret),
            'password' => 'Demo1234!',
        ])->assertRedirect('/dashboard');

        $this->assertNull($user->fresh()->mfa_enabled_at);
        $this->assertSame(0, DB::table('mfa_recovery_codes')->where('user_id', $user->id)->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'auth.mfa_disabled']);
    }

    public function test_enrollment_requires_the_current_password(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);
        $secret = $this->readEnrollmentSecret();

        $this->from('/mfa/setup')
            ->post('/mfa/enable', ['code' => $this->totp($secret), 'password' => 'mot-de-passe-errone'])
            ->assertRedirect('/mfa/setup')
            ->assertSessionHasErrors('password');

        $this->assertNull($scenario['owner']->fresh()->mfa_enabled_at);
    }

    public function test_enabling_mfa_revokes_existing_api_tokens(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);
        $scenario['owner']->createToken('Ancien jeton', ['sales.create']);

        $this->post('/mfa/enable', [
            'code' => $this->totp($this->readEnrollmentSecret()),
            'password' => 'Demo1234!',
        ])->assertRedirect('/mfa/challenge');

        $this->assertSame(0, DB::table('personal_access_tokens')
            ->where('tokenable_id', $scenario['owner']->id)
            ->count());
    }

    public function test_mfa_enforcement_also_protects_api_token_management(): void
    {
        config(['resto.security.enforce_mfa' => true]);

        $scenario = $this->buildRestaurantScenario();

        $this->post('/login', [
            'email' => $scenario['owner']->email,
            'password' => 'Demo1234!',
        ])->assertRedirect('/mfa/setup');

        $this->postJson('/api/v1/tokens', ['name' => 'Élévation API'])
            ->assertForbidden()
            ->assertJsonPath('mfa_required', true);

        $this->assertSame(0, DB::table('personal_access_tokens')->count());
    }

    public function test_a_recovery_code_cannot_regenerate_recovery_codes(): void
    {
        $scenario = $this->buildRestaurantScenario();
        $this->actingAs($scenario['owner']);
        $secret = $this->readEnrollmentSecret();

        $this->post('/mfa/enable', [
            'code' => $this->totp($secret),
            'password' => 'Demo1234!',
        ])->assertRedirect('/mfa/challenge');

        /** @var array<int, string> $codes */
        $codes = session('mfa.recovery_codes', []);

        $this->from('/mfa/challenge')
            ->post('/mfa/recovery/regenerate', [
                'code' => $codes[0],
                'password' => 'Demo1234!',
            ])
            ->assertRedirect('/mfa/challenge')
            ->assertSessionHasErrors('code');
    }

    private function readEnrollmentSecret(): string
    {
        $secret = '';

        $this->get('/mfa/setup')->assertInertia(function (Assert $page) use (&$secret): void {
            $page->component('Mfa/Setup')
                ->where('enrollment.secret', function (string $value) use (&$secret): bool {
                    $secret = $value;

                    return true;
                });
        });

        $this->assertNotSame('', $secret);

        return $secret;
    }

    /**
     * Calcul TOTP indépendant de l’implémentation de l’application (RFC 6238).
     */
    private function totp(string $secret, ?int $timestamp = null): string
    {
        $alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';
        $normalized = strtoupper(str_replace([' ', '-'], '', $secret));
        $binary = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($normalized) as $character) {
            $value = strpos($alphabet, $character);

            if ($value === false) {
                continue;
            }

            $buffer = ($buffer << 5) | $value;
            $bits += 5;

            if ($bits >= 8) {
                $binary .= chr(($buffer >> ($bits - 8)) & 0xFF);
                $bits -= 8;
            }
        }

        $counter = intdiv($timestamp ?? time(), 30);
        $message = pack('N2', intdiv($counter, 4294967296), $counter % 4294967296);
        $hmac = hash_hmac('sha1', $message, $binary, true);
        $offset = ord($hmac[19]) & 0x0F;
        /** @var array{1: int} $unpacked */
        $unpacked = unpack('N', substr($hmac, $offset, 4));
        $otp = ($unpacked[1] & 0x7FFFFFFF) % 1000000;

        return str_pad((string) $otp, 6, '0', STR_PAD_LEFT);
    }
}
