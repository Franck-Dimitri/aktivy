<?php

namespace App\Concerns;

use App\Enums\Role;
use App\Models\User;
use App\Support\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Validation\Rules\Password;

trait PasswordValidationRules
{
    /**
     * Get the validation rules used to validate passwords.
     *
     * Hôtesse : règles allégées (User::passwordRule()), mais jamais son propre numéro de téléphone.
     *
     * @return array<int, Password|ValidationRule|Closure|array<mixed>|string>
     */
    protected function passwordRules(?User $user = null, bool $confirmed = true): array
    {
        return [
            'required',
            'string',
            $user?->passwordRule() ?? Password::default(),
            ...($confirmed ? ['confirmed'] : []),
            ...($user?->hasRole(Role::FieldAgent) ? [$this->notTheirPhoneNumber($user)] : []),
        ];
    }

    private function notTheirPhoneNumber(User $user): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($user): void {
            if ($user->phone !== null && PhoneNumber::looksLikePhone((string) $value) && PhoneNumber::normalize((string) $value) === PhoneNumber::normalize($user->phone)) {
                $fail('Choisissez un mot de passe différent de votre numéro de téléphone.');
            }
        };
    }

    /**
     * Get the validation rules used to validate the current password.
     *
     * @return array<int, Password|ValidationRule|array<mixed>|string>
     */
    protected function currentPasswordRules(): array
    {
        return ['required', 'string', 'current_password'];
    }
}
