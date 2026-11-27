<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Support\MfaService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;

class MfaController extends Controller
{
    public function setup(Request $request, MfaService $mfa): Response|RedirectResponse
    {
        $user = $request->user();

        if ($user->hasMfaEnabled()) {
            return redirect()->route('mfa.challenge');
        }

        return Inertia::render('Mfa/Setup', [
            'enrollment' => $mfa->enrollment($request, $user),
            'required' => $mfa->isRequiredFor($user),
            'recoveryCodes' => $request->session()->pull('mfa.recovery_codes', []),
        ]);
    }

    public function enable(Request $request, MfaService $mfa): RedirectResponse
    {
        $payload = $request->validate([
            'code' => ['required', 'string', 'size:6', 'regex:/^\d{6}$/'],
            'password' => ['required', 'string'],
        ], [
            'code.regex' => 'Le code doit contenir six chiffres.',
        ]);

        if (! Hash::check((string) $payload['password'], (string) $request->user()->password)) {
            throw ValidationException::withMessages(['password' => 'Mot de passe incorrect.']);
        }

        try {
            $recoveryCodes = $mfa->confirmEnrollment($request, $request->user(), (string) $payload['code']);
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['code' => $exception->getMessage()]);
        }

        $request->session()->flash('mfa.recovery_codes', $recoveryCodes);

        return redirect()->route('mfa.challenge')
            ->with('success', 'Vérification en deux étapes activée. Conservez vos codes de récupération.');
    }

    public function challenge(Request $request, MfaService $mfa): Response|RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasMfaEnabled()) {
            return redirect()->route('mfa.setup');
        }

        return Inertia::render('Mfa/Challenge', [
            'required' => $mfa->isRequiredFor($user),
            'remaining' => $mfa->recoveryCodesRemaining($user),
            'recoveryCodes' => $request->session()->pull('mfa.recovery_codes', []),
        ]);
    }

    public function verify(Request $request, MfaService $mfa): RedirectResponse
    {
        $payload = $request->validate([
            'code' => ['required', 'string', 'max:20'],
        ]);

        if (! $mfa->verify($request, $request->user(), (string) $payload['code'])) {
            throw ValidationException::withMessages([
                'code' => 'Code invalide ou code de récupération déjà utilisé.',
            ]);
        }

        return redirect()->intended(route('dashboard'))
            ->with('success', 'Vérification en deux étapes confirmée.');
    }

    public function disable(Request $request, MfaService $mfa): RedirectResponse
    {
        $payload = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check((string) $payload['password'], (string) $user->password)) {
            throw ValidationException::withMessages(['password' => 'Mot de passe incorrect.']);
        }

        if (! $mfa->checkCurrentCode($user, (string) $payload['code'])) {
            throw ValidationException::withMessages(['code' => 'Code MFA invalide.']);
        }

        $mfa->disable($request, $user);
        $target = $mfa->isRequiredFor($user) ? route('mfa.setup') : route('dashboard');

        return redirect()->to($target)->with('success', 'Vérification en deux étapes désactivée.');
    }

    public function regenerate(Request $request, MfaService $mfa): RedirectResponse
    {
        $payload = $request->validate([
            'code' => ['required', 'string', 'max:20'],
            'password' => ['required', 'string'],
        ]);

        $user = $request->user();

        if (! Hash::check((string) $payload['password'], (string) $user->password)) {
            throw ValidationException::withMessages(['password' => 'Mot de passe incorrect.']);
        }

        if (! $mfa->checkCurrentTotp($user, (string) $payload['code'])) {
            throw ValidationException::withMessages(['code' => 'Un code TOTP actuel est requis (pas un code de récupération).']);
        }

        $request->session()->flash('mfa.recovery_codes', $mfa->regenerateRecoveryCodes($user));

        return redirect()->route('mfa.challenge')
            ->with('success', 'Nouveaux codes de récupération générés.');
    }
}
