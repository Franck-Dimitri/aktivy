<?php

use App\Enums\Role;
use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\CompanyController as AdminCompanyController;
use App\Http\Controllers\Admin\CompanyDocumentController as AdminCompanyDocumentController;
use App\Http\Controllers\Admin\CompanyManagerController;
use App\Http\Controllers\Admin\CompanyPlanController;
use App\Http\Controllers\Admin\CompanyReminderController;
use App\Http\Controllers\Admin\CompanyRequestController;
use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\DocumentController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\InvoiceController as AdminInvoiceController;
use App\Http\Controllers\Admin\OnlinePaymentController;
use App\Http\Controllers\Admin\SubscriptionController as AdminSubscriptionController;
use App\Http\Controllers\Admin\SupportController;
use App\Http\Controllers\Admin\TrafficController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\AppLaunchController;
use App\Http\Controllers\Auth\ChangePasswordController;
use App\Http\Controllers\Auth\InvitationController;
use App\Http\Controllers\Auth\PhonePasswordHelpController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\HealthController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\OnboardingController;
use App\Http\Controllers\PurchaseOrderPhotoController;
use App\Http\Controllers\PushSubscriptionController;
use App\Http\Controllers\ReportPhotoController;
use App\Http\Controllers\SitemapController;
use App\Http\Controllers\TelegramWebhookController;
use App\Http\Controllers\Webhooks\MercyPayWebhookController;
use App\Http\Middleware\EnsureUserHasRole;
use App\Http\Middleware\VerifyMercyPaySignature;
use App\Models\User;
use App\Support\Payments\MercyPay;
use App\Support\Plans\PlanPresenter;
use App\Support\Seo\PublicPages;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\PasswordResetLinkController;
use Laravel\Fortify\Http\Controllers\RegisteredUserController;

// Opérateurs Mobile Money acceptés : pied de page de toutes les pages publiques
$paymentLogos = fn (): array => config('plans.operators');

// Formulaires publics de Fortify qui envoient un e-mail ou créent un compte : mêmes adresses et mêmes noms
// que Fortify (ces déclarations le remplacent), avec une limite d'envois par adresse IP en plus
Route::post('forgot-password', [PasswordResetLinkController::class, 'store'])
    ->middleware(['guest:'.config('fortify.guard'), 'throttle:public-forms'])
    ->name('password.email');
// Mot de passe oublié par numéro : le responsable est prévenu (Auth\PhonePasswordHelpController)
Route::post('mot-de-passe-oublie/numero', [PhonePasswordHelpController::class, 'store'])
    ->middleware(['guest:'.config('fortify.guard'), 'throttle:public-forms'])
    ->name('password.phone');
Route::post('register', [RegisteredUserController::class, 'store'])
    ->middleware(['guest:'.config('fortify.guard'), 'throttle:public-forms', 'throttle:register'])
    ->name('register.store');

// Santé réelle (base, file d'attente, planificateur, stockage) pour la surveillance externe
Route::get('sante', HealthController::class)->middleware('throttle:60,1')->name('health');

// Violations de la politique de contenu (CSP) envoyées par le navigateur : journalisées
Route::post('csp-rapport', CspReportController::class)->middleware('throttle:30,1')->name('csp.report');

// Ouverture de l'application installée (start_url du manifeste) et raccourcis de son icône (?ouvrir=)
Route::get('/app', AppLaunchController::class)->name('app');

// Landing page (pages publiques : balises de référencement dans PublicPages)
// Gérant connecté qui peut payer en ligne : les boutons des forfaits mènent au paiement
$payable = fn (?User $user): bool => (bool) ($user?->hasRole(Role::CompanyAdmin) && $user->company && MercyPay::available($user->company));

Route::get('/', function (Request $request) use ($paymentLogos, $payable) {
    // Sur téléphone, un utilisateur connecté va directement dans son espace ; les visiteurs voient la landing
    if ($request->user() && preg_match('/Android|iPhone|iPad|iPod|Mobile/i', (string) $request->userAgent())) {
        return redirect($request->user()->homeUrl());
    }

    return PublicPages::render('landing', [
        'paymentLogos' => $paymentLogos(),
        'pricing' => PlanPresenter::pricing(),
        'payable' => $payable($request->user()),
    ]);
})->name('home');

// GET uniquement : Route::redirect accepte toutes les méthodes (dont QUERY), que Wayfinder ne sait pas typer
Route::get('/accueil', fn () => redirect('/', 301))->name('landing');

// Page Tarifs
Route::get('/tarifs', fn () => PublicPages::render('pricing', [
    'paymentLogos' => config('plans.operators'),
    'pricing' => PlanPresenter::pricing(),
    // Gérant connecté qui peut payer en ligne : les boutons mènent au paiement
    'payable' => $payable(request()->user()),
]))->name('pricing');

// Plan du site pour les moteurs de recherche (pages publiques, généré à la volée)
Route::get('/sitemap.xml', SitemapController::class)->name('sitemap');

// Pages légales (accessibles sans connexion)
Route::get('/conditions', function () use ($paymentLogos) {
    return PublicPages::render('conditions', [
        'paymentLogos' => $paymentLogos(),
    ]);
})->name('conditions');

Route::get('/confidentialite', function () use ($paymentLogos) {
    return PublicPages::render('confidentialite', [
        'paymentLogos' => $paymentLogos(),
    ]);
})->name('confidentialite');

// Page "Nous contacter"
// Invitation d'un gérant dont l'entreprise a été créée par le super administrateur (lien signé, 7 jours)
Route::get('/invitation/{user}', [InvitationController::class, 'accept'])
    ->middleware(['signed', 'throttle:10,1'])
    ->name('invitation.accept');

Route::get('/contact', [ContactController::class, 'show'])->name('contact');
Route::post('/contact', [ContactController::class, 'send'])
    ->middleware('throttle:5,1')
    ->name('contact.send');

Route::middleware('auth')->group(function () {
    Route::get('password/change', [ChangePasswordController::class, 'edit'])->name('password.change');
    Route::put('password/change', [ChangePasswordController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('password.change.update');
});

// Onboarding entreprise (accessible aux comptes pending/rejected) : e-mail confirmé d'abord,
// puis le gérant présente ses documents
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/onboarding', [OnboardingController::class, 'show'])->name('onboarding.show');
    Route::post('/onboarding', [OnboardingController::class, 'store'])->name('onboarding.store');
});

Route::middleware(['auth', 'verified'])->group(function () {
    // Centre d'aide, pour tous les rôles
    Route::get('aide', [HelpController::class, 'index'])->name('help');
    Route::post('aide/support', [HelpController::class, 'support'])->middleware('throttle:5,1')->name('help.support');

    // Notifications push : appareils de l'utilisateur
    Route::post('push/abonnement', [PushSubscriptionController::class, 'store'])->middleware('throttle:20,1')->name('push.subscribe');
    Route::delete('push/abonnement', [PushSubscriptionController::class, 'destroy'])->name('push.unsubscribe');

    // Notifications (cloche), pour tous les rôles
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    // Aperçu de la cloche (JSON) : déclaré avant {notification} pour ne pas être pris pour un identifiant
    Route::get('notifications/apercu', [NotificationController::class, 'recent'])->name('notifications.recent');
    // Pouls (JSON) : l'écran se met à jour tout seul quand une notification arrive
    Route::get('notifications/pouls', [NotificationController::class, 'pulse'])->name('notifications.pulse');
    Route::get('notifications/{notification}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('notifications/tout-lu', [NotificationController::class, 'readAll'])->name('notifications.read-all');

    // Fin d'une connexion « en tant que » : retour au compte du super administrateur
    Route::post('connexion-en-tant-que/quitter', [ImpersonationController::class, 'stop'])->name('impersonation.stop');

    // Photos des rapports journaliers (fichiers privés, accès contrôlé)
    Route::get('bons-de-commande/photos/{photo}', PurchaseOrderPhotoController::class)->name('purchase-order-photos.show');
    Route::get('rapports/photos/{photo}', [ReportPhotoController::class, 'show'])->name('report-photos.show');

    Route::middleware(EnsureUserHasRole::using(Role::SuperAdmin))
        ->prefix('admin')
        ->name('admin.')
        ->group(function () {
            Route::get('/', AdminDashboardController::class)->name('dashboard');

            // Entreprises clientes
            Route::get('entreprises', [AdminCompanyController::class, 'index'])->name('companies.index');
            Route::get('entreprises/creer', [AdminCompanyController::class, 'create'])->name('companies.create');
            Route::post('entreprises', [AdminCompanyController::class, 'store'])->name('companies.store');
            Route::get('entreprises/{company}', [AdminCompanyController::class, 'show'])->name('companies.show');
            Route::put('entreprises/{company}', [AdminCompanyController::class, 'update'])->name('companies.update');
            Route::post('entreprises/{company}/gerants/{user}/confirmation', [CompanyManagerController::class, 'resendVerification'])->name('companies.managers.verification');
            Route::post('entreprises/{company}/gerants/{user}/invitation', [CompanyManagerController::class, 'resendInvitation'])->name('companies.managers.invitation');
            Route::post('entreprises/{company}/gerants/{user}/mot-de-passe', [CompanyManagerController::class, 'sendPasswordReset'])->name('companies.managers.password');
            Route::post('entreprises/{company}/gerants/{user}/connexion', [ImpersonationController::class, 'start'])->name('companies.managers.impersonate');
            Route::put('entreprises/{company}/gerants/{user}', [CompanyManagerController::class, 'update'])->name('companies.managers.update');
            Route::post('entreprises/{company}/documents/{type}', [AdminCompanyDocumentController::class, 'store'])->name('companies.documents.store');

            // Tous les comptes des entreprises clientes
            Route::get('utilisateurs', [AdminUserController::class, 'index'])->name('users.index');
            Route::put('utilisateurs/{user}', [AdminUserController::class, 'update'])->name('users.update');
            Route::post('utilisateurs/{user}/suspendre', [AdminUserController::class, 'suspend'])->name('users.suspend');
            Route::post('utilisateurs/{user}/reactiver', [AdminUserController::class, 'reactivate'])->name('users.reactivate');
            Route::delete('utilisateurs/{user}', [AdminUserController::class, 'destroy'])->name('users.destroy');
            // Compte supprimé : pas de liaison implicite (elle ignore les comptes supprimés), l'UUID est cherché à la main
            Route::post('utilisateurs/{user}/restaurer', [AdminUserController::class, 'restore'])->whereUuid('user')->name('users.restore');
            Route::post('utilisateurs/{user}/confirmation', [AdminUserController::class, 'resendVerification'])->name('users.verification');
            Route::post('utilisateurs/{user}/mot-de-passe', [AdminUserController::class, 'sendPasswordReset'])->name('users.password');

            // Abonnements : échéances, paiements reçus, factures, relances
            Route::get('abonnements', [AdminSubscriptionController::class, 'index'])->name('subscriptions.index');
            Route::post('entreprises/{company}/paiements', [AdminSubscriptionController::class, 'store'])->name('subscriptions.payments.store');
            Route::post('entreprises/{company}/relance', [AdminSubscriptionController::class, 'remind'])->name('subscriptions.remind');
            Route::post('entreprises/{company}/rappel', [CompanyReminderController::class, 'store'])->middleware('throttle:20,1')->name('companies.reminder');
            Route::get('factures/{payment}', [AdminSubscriptionController::class, 'invoice'])->name('subscriptions.invoice');

            // Paiements en ligne (Mercy Pay) : commandes, événements, vérification
            Route::get('paiements', [OnlinePaymentController::class, 'index'])->name('payments.index');
            Route::post('paiements/{order}/verifier', [OnlinePaymentController::class, 'verify'])->middleware('throttle:20,1')->name('payments.verify');
            Route::post('paiements/{order}/traite', [OnlinePaymentController::class, 'resolve'])->name('payments.resolve');
            Route::post('paiements/evenements/{event}/reprendre', [OnlinePaymentController::class, 'replay'])->name('payments.replay');

            // Toutes les factures émises par Motriks, et leur aperçu (PDF affiché dans l'application)
            Route::get('factures', [AdminInvoiceController::class, 'index'])->name('invoices.index');
            Route::get('factures/{payment}/apercu', [AdminInvoiceController::class, 'preview'])->name('invoices.preview');

            // Journal d'audit de la plateforme
            Route::get('journal', [AuditLogController::class, 'index'])->name('audit.index');
            // Volet « Trafic du site » : audience des pages publiques, sans cookie
            Route::get('journal/trafic', TrafficController::class)->name('traffic.index');

            // Boîte de support
            Route::get('support', [SupportController::class, 'index'])->name('support.index');
            Route::get('support/{supportRequest}', [SupportController::class, 'show'])->name('support.show');
            Route::post('support/{supportRequest}/reponse', [SupportController::class, 'reply'])->name('support.reply');
            Route::put('support/{supportRequest}/statut', [SupportController::class, 'updateStatus'])->name('support.status');
            Route::post('entreprises/{company}/suspendre', [AdminCompanyController::class, 'suspend'])->name('companies.suspend');
            Route::post('entreprises/{company}/reactiver', [AdminCompanyController::class, 'reactivate'])->name('companies.reactivate');
            Route::get('entreprises/{company}/forfait', [CompanyPlanController::class, 'edit'])->name('companies.plan');
            Route::put('entreprises/{company}/forfait', [CompanyPlanController::class, 'update'])->name('companies.plan.update');

            // Demandes d'inscription entreprises
            Route::prefix('onboarding')->name('onboarding.')->group(function () {
                Route::get('/', [CompanyRequestController::class, 'index'])->name('index');
                Route::get('/{company}', [CompanyRequestController::class, 'show'])->name('show');
                Route::post('/{company}/approve', [CompanyRequestController::class, 'approve'])->name('approve');
                Route::post('/{company}/reject', [CompanyRequestController::class, 'reject'])->name('reject');
                Route::get('/{company}/document/{type}', [DocumentController::class, 'show'])->name('document');
            });
        });

});

require __DIR__.'/terrain.php';
require __DIR__.'/commercial.php';
require __DIR__.'/company.php';
require __DIR__.'/settings.php';

// Paiements Mercy Pay (signature vérifiée, hors CSRF : bootstrap/app.php)
Route::post('webhooks/mercy-pay', MercyPayWebhookController::class)
    ->middleware(VerifyMercyPaySignature::class)
    ->name('webhooks.mercy-pay');

// Telegram bot webhook (CSRF exempt — voir bootstrap/app.php)
Route::post('telegram/webhook', [TelegramWebhookController::class, 'handle'])
    ->name('telegram.webhook');
