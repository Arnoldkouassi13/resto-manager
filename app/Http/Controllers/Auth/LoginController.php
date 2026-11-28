<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Support\Audit\AuditLogger;
use App\Support\MfaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Auth/Login', [
            'demoAccounts' => $this->demoAccounts(),
            'canResetPassword' => false,
            'googleEnabled' => GoogleAuthController::isEnabled(),
            'googleUrl' => route('google.redirect'),
        ]);
    }

    public function store(LoginRequest $request, AuditLogger $audit, MfaService $mfa): RedirectResponse
    {
        $request->authenticate($audit);

        $user = $request->user();

        if ($mfa->isRequiredFor($user) && ! $mfa->isVerified($request, $user)) {
            $intended = $request->session()->get('url.intended');

            if (! is_string($intended) || ! str_starts_with($intended, '/') || str_starts_with($intended, '//')) {
                $intended = route('dashboard');
            }

            $request->session()->put('url.intended', $intended);

            return redirect()->route($user->hasMfaEnabled() ? 'mfa.challenge' : 'mfa.setup');
        }

        return redirect()->intended(route('dashboard'));
    }

    public function destroy(Request $request, AuditLogger $audit): RedirectResponse
    {
        $audit->log(
            action: 'auth.logout',
            subject: $request->user(),
            description: 'Déconnexion.',
        );

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('success', 'Vous êtes déconnecté.');
    }

    /**
     * @return array<int, array{name: string, email: string, role: string, password: string}>
     */
    private function demoAccounts(): array
    {
        if (! app()->environment(['local', 'testing']) || ! config('resto.demo.enabled')) {
            return [];
        }

        $password = (string) (config('resto.demo.password') ?: 'Demo1234!');

        return [
            ['name' => 'Awa Koné', 'email' => 'owner@resto.test', 'role' => 'Propriétaire', 'password' => $password],
            ['name' => 'Yao Kouassi', 'email' => 'manager@resto.test', 'role' => 'Gérant', 'password' => $password],
            ['name' => 'Fatou Diallo', 'email' => 'cashier@resto.test', 'role' => 'Caissier', 'password' => $password],
        ];
    }
}
