<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Enums\UserStatus;
use App\Models\User;
use App\Support\Audit\AuditLogger;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string'],
            'remember' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @throws ValidationException
     */
    public function authenticate(AuditLogger $audit): void
    {
        $this->ensureIsNotRateLimited();

        $credentials = [
            'email' => Str::lower((string) $this->string('email')),
            'password' => (string) $this->string('password'),
            'status' => UserStatus::Active->value,
        ];

        if (! Auth::attempt($credentials, $this->boolean('remember'))) {
            RateLimiter::hit($this->throttleKey(), (int) config('resto.security.login_decay_seconds', 60));

            $candidate = User::query()->where('email', $credentials['email'])->first();
            $audit->log(
                action: 'auth.login_failed',
                subject: $candidate,
                metadata: ['email' => $credentials['email'], 'ip' => $this->ip()],
                description: 'Échec de connexion : identifiants incorrects ou compte inactif.',
            );

            throw ValidationException::withMessages([
                'email' => 'Identifiants incorrects ou compte inactif.',
            ]);
        }

        RateLimiter::clear($this->throttleKey());
        $this->session()->regenerate();

        $user = $this->user();
        $user?->forceFill(['last_login_at' => now()])->save();

        $audit->log(
            action: 'auth.login',
            subject: $user,
            metadata: ['ip' => $this->ip()],
            description: 'Connexion réussie.',
        );
    }

    /**
     * @throws ValidationException
     */
    private function ensureIsNotRateLimited(): void
    {
        $max = (int) config('resto.security.login_max_attempts', 5);

        if (! RateLimiter::tooManyAttempts($this->throttleKey(), $max)) {
            return;
        }

        $seconds = RateLimiter::availableIn($this->throttleKey());

        throw ValidationException::withMessages([
            'email' => "Trop de tentatives. Réessayez dans {$seconds} seconde(s).",
        ])->status(429);
    }

    private function throttleKey(): string
    {
        return Str::transliterate(Str::lower((string) $this->string('email')).'|'.$this->ip());
    }
}
