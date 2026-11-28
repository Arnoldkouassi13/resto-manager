<?php

declare(strict_types=1);

namespace App\Http\Requests\Auth;

use App\Support\Trials\TrialDraft;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class RegisterRequest extends FormRequest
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
            'name' => ['required', 'string', 'max:120'],
            'company_name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'min:8', 'max:255', 'confirmed'],
            'password_confirmation' => ['required', 'string'],
            'draft' => ['nullable', 'array'],
            ...TrialDraft::rules(),
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'name.required' => 'Le nom complet est obligatoire.',
            'company_name.required' => 'Le nom de l’entreprise est obligatoire.',
            'email.required' => 'L’adresse e-mail est obligatoire.',
            'email.email' => 'L’adresse e-mail est invalide.',
            'email.unique' => 'Cette adresse e-mail est déjà utilisée.',
            'password.required' => 'Le mot de passe est obligatoire.',
            'password.min' => 'Le mot de passe doit contenir au moins 8 caractères.',
            'password.confirmed' => 'La confirmation du mot de passe ne correspond pas.',
            'password_confirmation.required' => 'Confirmez le mot de passe.',
        ];
    }

    /**
     * @return array{name: string, company_name: string, email: string, password: string, draft?: array<string, mixed>}
     */
    public function registrationData(): array
    {
        $validated = $this->validated();

        /** @var array<string, mixed> $draft */
        $draft = $this->input('draft', []);

        return [
            'name' => (string) $validated['name'],
            'company_name' => (string) $validated['company_name'],
            'email' => (string) $validated['email'],
            'password' => (string) $validated['password'],
            ...(is_array($draft) && $draft !== [] ? ['draft' => TrialDraft::normalize($draft)] : []),
        ];
    }

    protected function prepareForValidation(): void
    {
        $email = trim($this->string('email')->toString());

        if ($email !== '') {
            $this->merge(['email' => Str::lower($email)]);
        }
    }
}
