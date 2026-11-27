<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\TransientToken;
use RuntimeException;

final class MfaService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    private const ENROLLMENT_SESSION_KEY = 'mfa.enrollment_secret';

    private const VERIFIED_USER_KEY = 'mfa.verified_user_id';

    private const VERIFIED_AT_KEY = 'mfa.verified_at';

    public const TOKEN_VERIFIED_ABILITY = 'mfa-verified';

    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * Un utilisateur inscrit ne peut jamais revenir en arrière sans désactivation
     * explicite. Lorsque RESTO_ENFORCE_MFA est activé, les rôles sensibles doivent
     * s’inscrire avant d’accéder au tableau de bord, dans tous les environnements.
     */
    public function isRequiredFor(User $user): bool
    {
        if ($user->hasMfaEnabled()) {
            return true;
        }

        if (! (bool) config('resto.security.enforce_mfa', false)) {
            return false;
        }

        if ($user->isPlatformAdmin()) {
            return true;
        }

        return app(TenantContext::class)->bypass(
            fn (): bool => $user->tenantMemberships()
                ->where('status', 'active')
                ->where('is_owner', true)
                ->exists()
                || $user->establishmentRoles()
                    ->whereHas('role', fn ($query) => $query->whereIn('slug', $this->requiredRoles()))
                    ->exists(),
        );
    }

    public function isVerified(Request $request, User $user): bool
    {
        if ($request->hasSession()) {
            $verifiedUserId = (int) $request->session()->get(self::VERIFIED_USER_KEY, 0);
            $verifiedAt = (int) $request->session()->get(self::VERIFIED_AT_KEY, 0);

            if ($verifiedUserId === (int) $user->getKey() && $verifiedAt > 0) {
                $idleSeconds = (int) config('resto.security.session_idle_minutes', 120) * 60;

                if (time() - $verifiedAt <= $idleSeconds) {
                    return true;
                }
            }
        }

        $accessToken = $user->currentAccessToken();

        if ($accessToken instanceof TransientToken) {
            return false;
        }

        return $accessToken !== null && $accessToken->can(self::TOKEN_VERIFIED_ABILITY);
    }

    public function clearVerification(Request $request): void
    {
        $request->session()->forget([
            self::VERIFIED_USER_KEY,
            self::VERIFIED_AT_KEY,
            self::ENROLLMENT_SESSION_KEY,
        ]);
    }

    /**
     * @return array{secret: string, uri: string}
     */
    public function enrollment(Request $request, User $user): array
    {
        $encrypted = $request->session()->get(self::ENROLLMENT_SESSION_KEY);

        if (is_string($encrypted)) {
            $secret = Crypt::decryptString($encrypted);

            return [
                'secret' => $secret,
                'uri' => $this->provisioningUri($user, $secret),
            ];
        }

        return $this->beginEnrollment($request, $user);
    }

    /**
     * @return array{secret: string, uri: string}
     */
    public function beginEnrollment(Request $request, User $user): array
    {
        $secret = $this->generateSecret();
        $request->session()->put(self::ENROLLMENT_SESSION_KEY, Crypt::encryptString($secret));

        return [
            'secret' => $secret,
            'uri' => $this->provisioningUri($user, $secret),
        ];
    }

    /**
     * @return array<int, string> les codes en clair, présentés une seule fois
     */
    public function confirmEnrollment(Request $request, User $user, string $code): array
    {
        $encrypted = $request->session()->get(self::ENROLLMENT_SESSION_KEY);

        if (! is_string($encrypted)) {
            throw new RuntimeException('Aucune inscription MFA n’est en cours.');
        }

        $secret = Crypt::decryptString($encrypted);

        if (! $this->verifyTotp($code, $secret)) {
            throw new RuntimeException('Le code TOTP est invalide.');
        }

        $recoveryCodes = $this->generateRecoveryCodes();

        $user->forceFill([
            'mfa_secret' => Crypt::encryptString($secret),
            'mfa_enabled_at' => now(),
            'mfa_last_used_at' => now(),
        ])->save();

        $this->storeRecoveryCodes($user, $recoveryCodes);
        $user->tokens()->delete();
        $request->session()->forget(self::ENROLLMENT_SESSION_KEY);
        $this->markVerified($request, $user);
        $this->audit->log(
            action: 'auth.mfa_enabled',
            subject: $user,
            description: 'Authentification à deux facteurs activée.',
        );

        return $recoveryCodes;
    }

    public function verify(Request $request, User $user, string $code): bool
    {
        if (! $this->checkCurrentCode($user, $code)) {
            $this->audit->log(
                action: 'auth.mfa_failed',
                subject: $user,
                description: 'Code ou code de récupération MFA refusé.',
            );

            return false;
        }

        $usedRecoveryCode = ! $this->verifyTotp($code, $this->decryptSecret($user));
        $this->markVerified($request, $user);
        $this->audit->log(
            action: $usedRecoveryCode ? 'auth.mfa_recovery_used' : 'auth.mfa_verified',
            subject: $user,
            description: $usedRecoveryCode
                ? 'Connexion validée avec un code de récupération MFA.'
                : 'Connexion validée avec un code TOTP.',
        );

        return true;
    }

    public function checkCurrentCode(User $user, string $code): bool
    {
        if (! $user->hasMfaEnabled()) {
            return false;
        }

        if ($this->verifyTotp($code, $this->decryptSecret($user))) {
            return true;
        }

        return $this->consumeRecoveryCode($user, $code);
    }

    public function checkCurrentTotp(User $user, string $code): bool
    {
        return $user->hasMfaEnabled() && $this->verifyTotp($code, $this->decryptSecret($user));
    }

    /**
     * @return array<int, string>
     */
    public function regenerateRecoveryCodes(User $user): array
    {
        $codes = $this->generateRecoveryCodes();
        $this->storeRecoveryCodes($user, $codes);
        $this->audit->log(
            action: 'auth.mfa_recovery_regenerated',
            subject: $user,
            description: 'Codes de récupération MFA régénérés.',
        );

        return $codes;
    }

    public function recoveryCodesRemaining(User $user): int
    {
        return (int) DB::table('mfa_recovery_codes')
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->count();
    }

    public function disable(Request $request, User $user): void
    {
        DB::table('mfa_recovery_codes')->where('user_id', $user->getKey())->delete();
        $user->tokens()->delete();

        $user->forceFill([
            'mfa_secret' => null,
            'mfa_enabled_at' => null,
            'mfa_last_used_at' => null,
        ])->save();

        $this->clearVerification($request);
        $this->audit->log(
            action: 'auth.mfa_disabled',
            subject: $user,
            description: 'Authentification à deux facteurs désactivée.',
        );
    }

    /**
     * @return array<int, string>
     */
    private function requiredRoles(): array
    {
        $roles = config('resto.security.require_mfa_for_roles', ['owner']);

        return is_array($roles) ? array_values(array_filter($roles, 'is_string')) : ['owner'];
    }

    private function decryptSecret(User $user): string
    {
        $encrypted = $user->mfa_secret;

        if (! is_string($encrypted) || $encrypted === '') {
            throw new RuntimeException('Aucun secret MFA actif.');
        }

        return Crypt::decryptString($encrypted);
    }

    private function markVerified(Request $request, User $user): void
    {
        $request->session()->put(self::VERIFIED_USER_KEY, (int) $user->getKey());
        $request->session()->put(self::VERIFIED_AT_KEY, time());

        $user->forceFill(['mfa_last_used_at' => now()])->save();
    }

    public function generateSecret(int $bytes = 20): string
    {
        return $this->base32Encode(random_bytes($bytes));
    }

    public function provisioningUri(User $user, string $secret): string
    {
        $issuer = (string) config('resto.security.mfa_issuer', 'Resto Manager');
        $label = rawurlencode($issuer.':'.$user->email);

        return 'otpauth://totp/'.$label.'?'.http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => 6,
            'period' => (int) config('resto.security.mfa_step_seconds', 30),
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function verifyTotp(string $code, string $secret): bool
    {
        $code = trim($code);

        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return false;
        }

        $key = $this->base32Decode($secret);

        if ($key === '') {
            return false;
        }

        $step = max(1, (int) config('resto.security.mfa_step_seconds', 30));
        $window = max(0, (int) config('resto.security.mfa_window', 1));
        $counter = intdiv(time(), $step);

        for ($offset = -$window; $offset <= $window; $offset++) {
            $candidate = $counter + $offset;

            if ($candidate < 0) {
                continue;
            }

            $message = pack('N2', intdiv($candidate, 4294967296), $candidate % 4294967296);
            $hmac = hash_hmac('sha1', $message, $key, true);
            $index = ord($hmac[19]) & 0x0F;
            $binary = unpack('N', substr($hmac, $index, 4));

            if ($binary === false) {
                continue;
            }

            $otp = ($binary[1] & 0x7FFFFFFF) % 1000000;

            if (hash_equals($code, str_pad((string) $otp, 6, '0', STR_PAD_LEFT))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<int, string>
     */
    private function generateRecoveryCodes(): array
    {
        $count = max(1, (int) config('resto.security.mfa_recovery_codes', 8));
        $codes = [];

        for ($index = 0; $index < $count; $index++) {
            $raw = strtoupper(bin2hex(random_bytes(5)));
            $codes[] = substr($raw, 0, 5).'-'.substr($raw, 5, 5);
        }

        return $codes;
    }

    /**
     * @param  array<int, string>  $codes
     */
    private function storeRecoveryCodes(User $user, array $codes): void
    {
        DB::table('mfa_recovery_codes')->where('user_id', $user->getKey())->delete();

        $now = now();
        $rows = array_map(
            fn (string $code): array => [
                'user_id' => $user->getKey(),
                'code_hash' => Hash::make($this->normalizeRecoveryCode($code)),
                'used_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            $codes,
        );

        DB::table('mfa_recovery_codes')->insert($rows);
    }

    private function normalizeRecoveryCode(string $code): string
    {
        return strtoupper(str_replace([' ', '-'], '', trim($code)));
    }

    private function consumeRecoveryCode(User $user, string $code): bool
    {
        $normalized = $this->normalizeRecoveryCode($code);

        if (preg_match('/^[A-F0-9]{10}$/', $normalized) !== 1) {
            return false;
        }

        $candidates = DB::table('mfa_recovery_codes')
            ->where('user_id', $user->getKey())
            ->whereNull('used_at')
            ->get(['id', 'code_hash']);

        foreach ($candidates as $candidate) {
            if (! Hash::check($normalized, (string) $candidate->code_hash)) {
                continue;
            }

            return DB::table('mfa_recovery_codes')
                ->where('id', $candidate->id)
                ->whereNull('used_at')
                ->update(['used_at' => now()]) === 1;
        }

        return false;
    }

    private function base32Encode(string $binary): string
    {
        $encoded = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($binary) as $byte) {
            $buffer = ($buffer << 8) | ord($byte);
            $bits += 8;

            while ($bits >= 5) {
                $encoded .= self::BASE32_ALPHABET[($buffer >> ($bits - 5)) & 31];
                $bits -= 5;
            }
        }

        if ($bits > 0) {
            $encoded .= self::BASE32_ALPHABET[($buffer << (5 - $bits)) & 31];
        }

        return $encoded;
    }

    private function base32Decode(string $secret): string
    {
        $normalized = strtoupper(str_replace([' ', '-'], '', $secret));

        if ($normalized === '' || preg_match('/^[A-Z2-7]+$/', $normalized) !== 1) {
            return '';
        }

        $decoded = '';
        $buffer = 0;
        $bits = 0;

        foreach (str_split($normalized) as $character) {
            $value = strpos(self::BASE32_ALPHABET, $character);

            if ($value === false) {
                return '';
            }

            $buffer = ($buffer << 5) | $value;
            $bits += 5;

            if ($bits >= 8) {
                $decoded .= chr(($buffer >> ($bits - 8)) & 0xFF);
                $bits -= 8;
            }
        }

        return $decoded;
    }
}
