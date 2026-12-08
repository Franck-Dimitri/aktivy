<?php

namespace App\Http\Controllers\Auth;

use App\Enums\AccountStatus;
use App\Enums\Role;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\LiveNotification;
use App\Support\Notifications\Notify;
use App\Support\PhoneNumber;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Mot de passe oublié, par numéro (hôtesses et membres sans e-mail) : le responsable est prévenu et remet
 * le mot de passe par défaut d'un geste. Personne ne remet un mot de passe seul avec un numéro, connu de tous.
 */
class PhonePasswordHelpController extends Controller
{
    /** Une demande par heure et par compte suffit : le responsable a déjà été prévenu. */
    private const REPEAT_MINUTES = 60;

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate(['phone' => ['required', 'string', 'max:25']], ['phone.required' => 'Indiquez votre numéro de téléphone.']);
        $phone = PhoneNumber::normalize($data['phone']);

        $user = $phone ? User::where('phone', $phone)->where('status', AccountStatus::Active)->whereNotNull('company_id')
            ->whereNotIn('role', [Role::CompanyAdmin, Role::SuperAdmin])->first() : null;

        if ($user && ($user->password_help_requested_at === null || $user->password_help_requested_at->lt(now()->subMinutes(self::REPEAT_MINUTES)))) {
            $user->forceFill(['password_help_requested_at' => now()])->save();
            $managers = ($user->hasRole(Role::FieldAgent) ? Notify::managersOf($user) : Notify::siteManagers($user->company_id, []))
                ->filter(fn (User $m) => $user->isManageableBy($m));
            Notify::send($managers, LiveNotification::passwordHelp($user));
        }

        // Même réponse que le numéro soit connu ou non : la page ne dit pas qui a un compte
        return back()->with('status', 'Votre responsable est prévenu. Il remettra votre mot de passe par défaut : les 6 derniers chiffres de votre numéro. Connectez-vous ensuite avec, puis choisissez-en un nouveau.');
    }
}
