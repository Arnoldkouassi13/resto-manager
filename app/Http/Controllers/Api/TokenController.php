<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Permission;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use App\Support\MfaService;
use App\Support\Tenancy\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

class TokenController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $tokens = $request->user()->tokens()
            ->orderByDesc('id')
            ->get(['id', 'name', 'abilities', 'created_at', 'last_used_at', 'expires_at'])
            ->map(fn (PersonalAccessToken $token): array => [
                'id' => $token->getKey(),
                'name' => $token->name,
                'abilities' => $token->abilities,
                'created_at' => $token->created_at?->toIso8601String(),
                'last_used_at' => $token->last_used_at?->toIso8601String(),
                'expires_at' => $token->expires_at?->toIso8601String(),
            ])
            ->all();

        return response()->json(['data' => $tokens]);
    }

    public function store(Request $request, AuditLogger $audit): JsonResponse
    {
        $payload = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'abilities' => ['sometimes', 'array', 'max:46'],
            'abilities.*' => ['string', 'max:80'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $allowed = $this->allowedAbilities($user);
        $abilities = array_values(array_unique((array) ($payload['abilities'] ?? [])));

        foreach ($abilities as $ability) {
            if (! in_array($ability, $allowed, true)) {
                throw ValidationException::withMessages([
                    'abilities' => 'Une ou plusieurs permissions demandées ne sont pas attribuées à cet utilisateur.',
                ]);
            }
        }

        $abilities[] = MfaService::TOKEN_VERIFIED_ABILITY;
        $expiresAt = now()->addDays((int) config('resto.security.token_expiration_days', 30));
        $newToken = $user->createToken((string) $payload['name'], $abilities, $expiresAt);

        $audit->log(
            action: 'token.created',
            metadata: [
                'token_id' => $newToken->accessToken->getKey(),
                'abilities' => $abilities,
            ],
            description: 'Jeton API créé.',
        );

        return response()->json([
            'data' => [
                'id' => $newToken->accessToken->getKey(),
                'name' => $newToken->accessToken->name,
                'abilities' => $newToken->accessToken->abilities,
                'expires_at' => $expiresAt->toIso8601String(),
                'token' => $newToken->plainTextToken,
            ],
        ], 201);
    }

    public function destroy(Request $request, int $token, AuditLogger $audit): JsonResponse
    {
        /** @var PersonalAccessToken|null $token */
        $token = $request->user()->tokens()->where('id', $token)->first();

        if ($token === null) {
            abort(404, 'Jeton introuvable.');
        }

        $tokenId = (int) $token->getKey();
        $token->delete();

        $audit->log(
            action: 'token.revoked',
            metadata: ['token_id' => $tokenId],
            description: 'Jeton API révoqué.',
        );

        return response()->json(['message' => 'Jeton révoqué.']);
    }

    /**
     * @return array<int, string>
     */
    private function allowedAbilities(User $user): array
    {
        if ($user->isPlatformAdmin()) {
            return ['*'];
        }

        return app(TenantContext::class)->bypass(function () use ($user): array {
            $isOwner = $user->tenantMemberships()
                ->where('status', 'active')
                ->where('is_owner', true)
                ->exists();

            if ($isOwner) {
                return Permission::query()->orderBy('slug')->pluck('slug')->all();
            }

            return $user->establishmentRoles()
                ->with('role.permissions:id,slug')
                ->get()
                ->flatMap(fn ($assignment) => $assignment->role?->permissions->pluck('slug') ?? [])
                ->unique()
                ->sort()
                ->values()
                ->all();
        });
    }
}
