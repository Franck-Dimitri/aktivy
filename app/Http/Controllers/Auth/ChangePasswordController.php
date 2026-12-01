<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\PasswordValidationRules;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ChangePasswordController extends Controller
{
    use PasswordValidationRules;

    /**
     * Show the page asking the user to replace their temporary password.
     */
    public function edit(Request $request): Response|RedirectResponse
    {
        if (! $request->user()->must_change_password) {
            return redirect($request->user()->homeUrl());
        }

        return Inertia::render('auth/change-password', [
            'passwordRules' => $request->user()->passwordRule()->toPasswordRulesString(),
            // Hôtesse : une seule saisie, affichée en clair, sans confirmation
            'simple' => $request->user()->hasRole(Role::FieldAgent),
        ]);
    }

    /**
     * Replace the user's temporary password.
     */
    public function update(Request $request): RedirectResponse
    {
        $user = $request->user();

        $validated = $request->validate([
            'password' => $this->passwordRules($user, confirmed: ! $user->hasRole(Role::FieldAgent)),
        ]);

        if (Hash::check($validated['password'], $user->password)) {
            throw ValidationException::withMessages([
                'password' => __('Choisissez un mot de passe différent du mot de passe provisoire.'),
            ]);
        }

        $user->forceFill([
            'password' => $validated['password'],
            'must_change_password' => false,
        ])->save();

        AuditLog::record('user.password_changed', $user);

        return redirect($user->homeUrl());
    }
}
