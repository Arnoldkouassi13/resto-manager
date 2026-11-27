<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\MfaService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureMfaVerified
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null) {
            return $next($request);
        }

        /** @var MfaService $mfa */
        $mfa = app(MfaService::class);

        if (! $mfa->isRequiredFor($user) || $mfa->isVerified($request, $user)) {
            return $next($request);
        }

        $redirect = $user->hasMfaEnabled()
            ? route('mfa.challenge')
            : route('mfa.setup');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'La vérification en deux étapes est requise.',
                'mfa_required' => true,
                'redirect' => $redirect,
            ], 403);
        }

        if ($request->isMethod('GET')) {
            $uri = $request->getRequestUri();

            if (str_starts_with($uri, '/') && ! str_starts_with($uri, '//')) {
                $request->session()->put('url.intended', $uri);
            }
        }

        return redirect()->to($redirect)
            ->with('info', 'Validez la vérification en deux étapes pour continuer.');
    }
}
