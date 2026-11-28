<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\RegisterRequest;
use App\Support\MfaService;
use App\Support\Tenancy\TenantRegistrationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;

class RegisterController extends Controller
{
    public function create(Request $request): Response|RedirectResponse
    {
        if ($request->user() !== null) {
            return redirect()->route('dashboard');
        }

        return Inertia::render('Auth/Register', [
            'googleEnabled' => GoogleAuthController::isEnabled(),
            'googleUrl' => route('google.redirect'),
        ]);
    }

    public function store(
        RegisterRequest $request,
        TenantRegistrationService $registration,
        MfaService $mfa,
    ): RedirectResponse {
        $registered = $registration->register($request->registrationData());

        $request->session()->put([
            'tenant_id' => $registered['tenant']->getKey(),
            'establishment_id' => $registered['establishment']->getKey(),
        ]);

        Auth::login($registered['user']);
        $request->session()->regenerate();

        $success = 'Votre entreprise et votre compte propriétaire sont créés.';

        if ($mfa->isRequiredFor($registered['user']) && ! $mfa->isVerified($request, $registered['user'])) {
            return redirect()->route($registered['user']->hasMfaEnabled() ? 'mfa.challenge' : 'mfa.setup')
                ->with('success', $success);
        }

        return redirect()->route('dashboard')->with('success', $success);
    }
}
