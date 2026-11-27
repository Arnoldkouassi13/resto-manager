<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\MfaService;
use Closure;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Response;

/**
 * La gestion des jetons est réservée à une session web de première partie :
 * un bearer token ne peut ni s'étendre ni révoquer d'autres jetons.
 */
final class EnsureFirstPartySession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return response()->json(['message' => 'Non authentifié.'], 401);
        }

        $accessToken = $user->currentAccessToken();

        if ($accessToken instanceof PersonalAccessToken && $accessToken->exists) {
            return response()->json([
                'message' => 'La gestion des jetons nécessite une session web vérifiée.',
            ], 403);
        }

        /** @var MfaService $mfa */
        $mfa = app(MfaService::class);

        if ($mfa->isRequiredFor($user) && ! $mfa->isVerified($request, $user)) {
            return response()->json([
                'message' => 'La vérification en deux étapes est requise.',
                'mfa_required' => true,
            ], 403);
        }

        return $next($request);
    }
}
