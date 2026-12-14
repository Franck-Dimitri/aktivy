<?php

namespace App\Providers;

/* @chisel-registration */

use App\Actions\Fortify\CreateNewUser;
/* @end-chisel-registration */
use App\Actions\Fortify\ResetUserPassword;
use App\Enums\AccountStatus;
use App\Http\Responses\AccountResponses;
use App\Http\Responses\LoginResponse;
use App\Http\Responses\PasskeyLoginResponse;
use App\Models\AuditLog;
use App\Models\User;
use App\Rules\Turnstile;
use App\Support\Demo\DemoAccounts;
use App\Support\PhoneNumber;
use App\Support\Seo\PublicPages;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password as PasswordBroker;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\FailedPasswordResetLinkRequestResponse as FailedPasswordResetLinkRequestResponseContract;
use Laravel\Fortify\Contracts\LoginResponse as LoginResponseContract;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Contracts\TwoFactorLoginResponse as TwoFactorLoginResponseContract;
use Laravel\Fortify\Contracts\VerifyEmailResponse as VerifyEmailResponseContract;
use Laravel\Fortify\Features;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\Http\Responses\FailedPasswordResetLinkRequestResponse;
use Laravel\Fortify\Http\Responses\SuccessfulPasswordResetLinkRequestResponse;
use Laravel\Passkeys\Contracts\PasskeyLoginResponse as PasskeyLoginResponseContract;

class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(LoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(TwoFactorLoginResponseContract::class, LoginResponse::class);
        $this->app->singleton(PasskeyLoginResponseContract::class, PasskeyLoginResponse::class);
        // Déconnexion, inscription, e-mail confirmé : même redirection, avec un toast
        $this->app->singleton(LogoutResponseContract::class, fn () => new AccountResponses('logout'));
        $this->app->singleton(RegisterResponseContract::class, fn () => new AccountResponses('register'));
        $this->app->singleton(VerifyEmailResponseContract::class, fn () => new AccountResponses('verified'));

        // « Mot de passe oublié » : même réponse que le compte existe ou non (et même s'il vient de
        // demander un lien), sinon le formulaire sert à savoir quelles adresses ont un compte
        $this->app->bind(FailedPasswordResetLinkRequestResponseContract::class, fn ($app, array $parameters) => in_array($parameters['status'] ?? null, [PasswordBroker::INVALID_USER, PasswordBroker::RESET_THROTTLED], true)
            ? new SuccessfulPasswordResetLinkRequestResponse(PasswordBroker::RESET_LINK_SENT)
            : new FailedPasswordResetLinkRequestResponse((string) ($parameters['status'] ?? '')));
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        $this->configureActions();
        $this->configureAuthentication();
        $this->configureViews();
        $this->configureRateLimiting();
    }

    /**
     * Configure Fortify actions.
     */
    private function configureActions(): void
    {
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);
        /* @chisel-registration */
        Fortify::createUsersUsing(CreateNewUser::class);
        /* @end-chisel-registration */
    }

    /**
     * Let users log in with either their email address or their phone number.
     */
    private function configureAuthentication(): void
    {
        // Par défaut, Fortify relit l'identifiant dans la colonne « login », qui n'existe pas
        // (on se connecte par e-mail ou téléphone) : la confirmation échouait toujours.
        Fortify::confirmPasswordsUsing(
            fn (User $user, ?string $password): bool => $password !== null && Hash::check($password, $user->password),
        );

        Fortify::authenticateUsing(function (Request $request) {
            $user = $this->findUserByLogin((string) $request->input(Fortify::username()));

            if (! $user || ! Hash::check((string) $request->input('password'), $user->password)) {
                if ($user) {
                    AuditLog::record('auth.login_failed', $user);
                }

                return null;
            }

            // Une entreprise en attente ou rejetée peut se connecter : le middleware
            // EnsureAccountIsActive la renvoie vers l'onboarding pour (re)déposer son dossier.
            $companyAwaitingReview = $user->status === AccountStatus::Active
                && ($user->company?->isPending() || $user->company?->isRejected());

            if (! $user->isActive() && ! $companyAwaitingReview) {
                throw ValidationException::withMessages([
                    Fortify::username() => __('Ce compte est suspendu. Contactez votre administrateur.'),
                ]);
            }

            return $user;
        });
    }

    /**
     * Identifiant de connexion ramené à une seule écriture (numéro au format international, e-mail en minuscules).
     */
    public static function loginKey(string $login): string
    {
        $login = trim($login);

        if (PhoneNumber::looksLikePhone($login)) {
            return PhoneNumber::normalize($login) ?? preg_replace('/\D/', '', $login);
        }

        return Str::transliterate(Str::lower($login));
    }

    /**
     * Find the user matching an email address or a phone number.
     */
    private function findUserByLogin(string $login): ?User
    {
        if (PhoneNumber::looksLikePhone($login)) {
            $phone = PhoneNumber::normalize($login);

            return $phone === null ? null : User::where('phone', $phone)->first();
        }

        return User::where('email', Str::lower($login))->first();
    }

    /**
     * Configure Fortify views.
     */
    private function configureViews(): void
    {
        Fortify::loginView(fn (Request $request) => Inertia::render('auth/login', [
            'canResetPassword' => Features::enabled(Features::resetPasswords()),
            'status' => $request->session()->get('status'),
            // Comptes de démo proposés en local uniquement ; en production, rien n'est envoyé au navigateur
            'devAccounts' => app()->environment('local', 'testing') ? DemoAccounts::forLoginPage() : [],
        ]));

        Fortify::resetPasswordView(fn (Request $request) => Inertia::render('auth/reset-password', [
            'email' => $request->email,
            'token' => $request->route('token'),
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
        ]));

        Fortify::requestPasswordResetLinkView(fn (Request $request) => Inertia::render('auth/forgot-password', [
            'status' => $request->session()->get('status'),
        ]));

        /* @chisel-email-verification */
        Fortify::verifyEmailView(fn (Request $request) => Inertia::render('auth/verify-email', [
            'status' => $request->session()->get('status'),
        ]));
        /* @end-chisel-email-verification */

        /* @chisel-registration */
        // Page publique indexable : balises de référencement dans PublicPages
        Fortify::registerView(fn () => PublicPages::render('register', [
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            // Case Cloudflare Turnstile : seulement si les clés sont configurées
            'turnstileSiteKey' => Turnstile::enabled() ? config('services.turnstile.site_key') : null,
        ]));
        /* @end-chisel-registration */

        /* @chisel-2fa */
        Fortify::twoFactorChallengeView(fn () => Inertia::render('auth/two-factor-challenge'));
        /* @end-chisel-2fa */

        /* @chisel-password-confirmation */
        Fortify::confirmPasswordView(fn () => Inertia::render('auth/confirm-password'));
        /* @end-chisel-password-confirmation */
    }

    /**
     * Configure rate limiting.
     */
    private function configureRateLimiting(): void
    {
        /* @chisel-2fa */
        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });
        /* @end-chisel-2fa */

        // Clé sur l'identifiant normalisé : « 690 000 001 », « +237690000001 » et « (690)000001 » sont le même
        // compte et partagent leurs essais (sinon chaque écriture du numéro donnait 5 essais de plus).
        // Deux limites : par compte et adresse IP (5 par minute), et par compte toutes adresses confondues
        // (20 par heure), contre les essais répartis sur plusieurs adresses.
        RateLimiter::for('login', function (Request $request) {
            $account = self::loginKey((string) $request->input(Fortify::username()));

            return [
                Limit::perMinute(5)->by($account.'|'.$request->ip()),
                Limit::perHour(20)->by('compte|'.$account),
            ];
        });

        // Formulaires publics qui envoient un e-mail ou créent un compte : pas d'envois en masse
        RateLimiter::for('public-forms', fn (Request $request) => Limit::perMinute(5)->by($request->ip()));

        // Création d'un compte entreprise : quelques essais par adresse IP, et un plafond pour tout le site
        // (les robots changent d'adresse IP à chaque envoi)
        RateLimiter::for('register', fn (Request $request) => [
            Limit::perHour(10)->by('register|'.$request->ip()),
            Limit::perHour(60)->by('register|all'),
        ]);

        /* @chisel-passkeys */
        RateLimiter::for('passkeys', function (Request $request) {
            return Limit::perMinute(10)->by(
                ($request->input('credential.id') ?: $request->session()->getId()).'|'.$request->ip(),
            );
        });
        /* @end-chisel-passkeys */
    }
}
