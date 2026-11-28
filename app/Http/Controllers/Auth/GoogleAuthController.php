<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\UserStatus;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\MfaService;
use App\Support\Tenancy\TenantRegistrationService;
use App\Support\Trials\TrialDraft;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class GoogleAuthController extends Controller
{
    private const OAUTH_SESSION_KEY = 'google_oauth';

    private const IDENTITY_SESSION_KEY = 'google_identity';

    public static function isEnabled(): bool
    {
        return filled(config('services.google.client_id')) && filled(config('services.google.client_secret'));
    }

    public function redirect(Request $request): RedirectResponse
    {
        if (! self::isEnabled()) {
            return redirect()->route('login')->with('error', 'La connexion Google n’est pas encore configurée.');
        }

        $state = Str::random(40);
        $verifier = Str::random(64);

        $request->session()->put(self::OAUTH_SESSION_KEY, [
            'state' => $state,
            'code_verifier' => $verifier,
        ]);

        $query = http_build_query([
            'client_id' => (string) config('services.google.client_id'),
            'redirect_uri' => $this->redirectUri(),
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
            'access_type' => 'online',
        ], '', '&', PHP_QUERY_RFC3986);

        return redirect()->away('https://accounts.google.com/o/oauth2/v2/auth?'.$query);
    }

    public function callback(
        Request $request,
        TenantRegistrationService $registration,
        MfaService $mfa,
    ): RedirectResponse {
        if (! self::isEnabled()) {
            return redirect()->route('login')->with('error', 'La connexion Google n’est pas encore configurée.');
        }

        $oauth = $request->session()->pull(self::OAUTH_SESSION_KEY);

        if (! is_array($oauth)
            || ! is_string($oauth['state'] ?? null)
            || ! is_string($oauth['code_verifier'] ?? null)
            || ! hash_equals($oauth['state'], (string) $request->query('state', ''))
            || ! $request->filled('code')) {
            return redirect()->route('login')->with('error', 'La demande de connexion Google est invalide. Réessayez.');
        }

        $tokenResponse = Http::timeout(15)->asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => (string) $request->query('code'),
            'client_id' => (string) config('services.google.client_id'),
            'client_secret' => (string) config('services.google.client_secret'),
            'redirect_uri' => $this->redirectUri(),
            'grant_type' => 'authorization_code',
            'code_verifier' => $oauth['code_verifier'],
        ]);

        $accessToken = $tokenResponse->json('access_token');

        if ($tokenResponse->failed() || ! is_string($accessToken) || $accessToken === '') {
            return redirect()->route('login')->with('error', 'Google n’a pas pu confirmer la connexion. Réessayez.');
        }

        $profileResponse = Http::timeout(15)->withToken($accessToken)->get('https://www.googleapis.com/oauth2/v3/userinfo');

        $email = Str::lower(trim((string) $profileResponse->json('email', '')));

        if ($profileResponse->failed()
            || $email === ''
            || $profileResponse->json('email_verified') !== true
            || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return redirect()->route('login')->with('error', 'Cette adresse Google ne peut pas être utilisée.');
        }

        $identity = [
            'email' => $email,
            'name' => trim((string) $profileResponse->json('name', '')) ?: $email,
        ];

        $existing = User::query()->where('email', $email)->first();

        if ($existing !== null) {
            return $this->loginExisting($request, $existing, $mfa);
        }

        /** @var array<string, mixed> $draft */
        $draft = $request->session()->get(TrialDraft::SESSION_KEY, []);
        $normalized = TrialDraft::normalize($draft);

        if ($normalized['company_name'] === '') {
            $request->session()->put(self::IDENTITY_SESSION_KEY, $identity);

            return redirect()->route('google.complete');
        }

        return $this->createAccount($request, $registration, $mfa, $identity, $normalized);
    }

    public function completionForm(Request $request): RedirectResponse|Response
    {
        $identity = $request->session()->get(self::IDENTITY_SESSION_KEY);

        if (! is_array($identity) || ! is_string($identity['email'] ?? null)) {
            return redirect()->route('login')->with('error', 'La demande Google a expiré. Recommencez.');
        }

        return Inertia::render('Auth/GoogleComplete', [
            'email' => (string) $identity['email'],
            'name' => (string) ($identity['name'] ?? ''),
        ]);
    }

    public function complete(
        Request $request,
        TenantRegistrationService $registration,
        MfaService $mfa,
    ): RedirectResponse {
        $identity = $request->session()->get(self::IDENTITY_SESSION_KEY);

        if (! is_array($identity) || ! is_string($identity['email'] ?? null)) {
            return redirect()->route('login')->with('error', 'La demande Google a expiré. Recommencez.');
        }

        $validated = Validator::make($request->all(), [
            'name' => ['required', 'string', 'max:120'],
            'company_name' => ['required', 'string', 'max:120'],
        ], [
            'name.required' => 'Le nom complet est obligatoire.',
            'company_name.required' => 'Le nom de l’entreprise est obligatoire.',
        ])->validate();

        /** @var array<string, mixed> $draft */
        $draft = $request->session()->get(TrialDraft::SESSION_KEY, []);
        $normalized = TrialDraft::normalize($draft);
        $normalized['company_name'] = (string) $validated['company_name'];

        $identity['name'] = (string) $validated['name'];
        $request->session()->forget(self::IDENTITY_SESSION_KEY);

        return $this->createAccount($request, $registration, $mfa, $identity, $normalized);
    }

    /**
     * @param  array{email: string, name: string}  $identity
     * @param  array<string, mixed>  $draft
     */
    private function createAccount(
        Request $request,
        TenantRegistrationService $registration,
        MfaService $mfa,
        array $identity,
        array $draft,
    ): RedirectResponse {
        $registered = $registration->register([
            'name' => $identity['name'],
            'company_name' => (string) $draft['company_name'],
            'email' => $identity['email'],
            'password' => Str::password(32),
            'draft' => $draft,
        ]);

        $request->session()->forget(TrialDraft::SESSION_KEY);
        $request->session()->put([
            'tenant_id' => $registered['tenant']->getKey(),
            'establishment_id' => $registered['establishment']->getKey(),
        ]);

        Auth::login($registered['user']);
        $request->session()->regenerate();

        $success = 'Votre espace est créé. Vos premiers éléments ont été enregistrés.';

        if ($mfa->isRequiredFor($registered['user']) && ! $mfa->isVerified($request, $registered['user'])) {
            return redirect()->route($registered['user']->hasMfaEnabled() ? 'mfa.challenge' : 'mfa.setup')
                ->with('success', $success);
        }

        return redirect()->route('dashboard')->with('success', $success);
    }

    private function loginExisting(Request $request, User $user, MfaService $mfa): RedirectResponse
    {
        if (! $user->isActive() || $user->status !== UserStatus::Active) {
            return redirect()->route('login')->with('error', 'Ce compte ne peut pas se connecter.');
        }

        $request->session()->forget([TrialDraft::SESSION_KEY, self::IDENTITY_SESSION_KEY]);

        Auth::login($user);
        $request->session()->regenerate();

        if ($mfa->isRequiredFor($user) && ! $mfa->isVerified($request, $user)) {
            return redirect()->route($user->hasMfaEnabled() ? 'mfa.challenge' : 'mfa.setup')
                ->with('info', 'Votre compte Google a été reconnu.');
        }

        return redirect()->route('dashboard')->with('info', 'Votre compte Google a été reconnu.');
    }

    private function redirectUri(): string
    {
        return (string) (config('services.google.redirect_uri') ?: route('google.callback'));
    }
}
