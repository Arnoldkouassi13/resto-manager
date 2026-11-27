<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Tenancy\TenantContext;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class EnsurePermission
{
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        $user = $request->user();
        $establishment = app(TenantContext::class)->establishment();

        if ($user !== null && $user->hasPermission($permission, $establishment)) {
            return $next($request);
        }

        return Inertia::render('Errors/Error', [
            'status' => 403,
            'title' => 'Accès refusé',
            'message' => 'Vous n’avez pas la permission requise pour cette page.',
        ])->toResponse($request)->setStatusCode(403);
    }
}
