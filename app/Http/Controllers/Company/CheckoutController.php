<?php

namespace App\Http\Controllers\Company;

use App\Enums\Plan;
use App\Http\Controllers\Controller;
use App\Models\SubscriptionOrder;
use App\Support\Payments\MercyPay;
use App\Support\Payments\MercyPayException;
use App\Support\Payments\SettleOrder;
use App\Support\Payments\SubscriptionQuote;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** Paiement de l'abonnement par Mobile Money : récapitulatif, redirection, retour. Réservé au gérant. */
class CheckoutController extends Controller
{
    public function create(Request $request): Response
    {
        $company = $request->user()->company;
        $plan = Plan::tryFrom((string) $request->query('forfait')) ?? Plan::Business;
        $plan = $plan === Plan::Starter ? Plan::Business : $plan;

        return Inertia::render('company/checkout', [
            'available' => MercyPay::available($company),
            'sandbox' => ! MercyPay::livemode(),
            'quotes' => [
                'monthly' => SubscriptionQuote::for($company, $plan, 'monthly'),
                'annual' => SubscriptionQuote::for($company, $plan, 'annual'),
            ],
            'initial' => $request->query('periode') === 'annuel' ? 'annual' : 'monthly',
            'annual_months' => (int) config('plans.annual_months'),
        ]);
    }

    public function store(Request $request, MercyPay $mercyPay): HttpResponse
    {
        $data = $request->validate([
            'plan' => ['required', Rule::enum(Plan::class)],
            'billing' => ['required', Rule::in(['monthly', 'annual'])],
        ]);
        $company = $request->user()->company;

        if (! MercyPay::available($company)) {
            return back()->with('error', 'Le paiement en ligne n’est pas disponible pour le moment : écrivez-nous.');
        }

        // Double clic : une seule commande à la fois par entreprise
        $lock = Cache::lock("checkout:{$company->id}", 30);
        if (! $lock->get()) {
            return back()->with('error', 'Un paiement est déjà en préparation : patientez quelques secondes.');
        }

        try {
            $quote = SubscriptionQuote::for($company, Plan::from($data['plan']), $data['billing']);
            if ($quote['refusal']) {
                return back()->with('error', $quote['refusal']);
            }

            $order = $this->reusable($company->id, $quote) ?? $this->open($request, $mercyPay, $quote);
        } catch (MercyPayException $e) {
            report($e);

            return back()->with('error', 'Le paiement n’a pas pu démarrer. Rien n’a été prélevé : réessayez dans un instant.');
        } finally {
            $lock->release();
        }

        return Inertia::location($order->checkout_url);
    }

    public function show(SubscriptionOrder $order): Response
    {
        return Inertia::render('company/payment-status', [
            'order' => [
                'uuid' => $order->uuid,
                'status' => $order->status,
                'label' => $order->plan->label(),
                'plan' => $order->plan->value,
                'amount' => $order->amount,
                'failure_code' => $order->failure_code,
                // Page Mercy Pay encore ouverte : le client peut reprendre
                'resume_url' => $order->status === SubscriptionOrder::PENDING && $order->expires_at?->isFuture() ? $order->checkout_url : null,
                'period_start' => $order->payment?->period_start?->format('d/m/Y'),
                'scheduled' => ($order->details['kind'] ?? null) === 'downgrade',
                'period_end' => $order->payment?->period_end?->format('d/m/Y'),
                'invoice' => $order->payment?->uuid,
            ],
            'canceled' => request()->boolean('annule'),
        ]);
    }

    /** « Vérifier maintenant » : relit le paiement sans attendre le webhook. */
    public function verify(SubscriptionOrder $order, SettleOrder $settle): RedirectResponse
    {
        try {
            $settle->check($order);
        } catch (MercyPayException $e) {
            report($e);

            return back()->with('error', 'La vérification n’a pas abouti : réessayez dans un instant.');
        }

        return back();
    }

    /** @param  array<string, mixed>  $quote */
    private function reusable(int $companyId, array $quote): ?SubscriptionOrder
    {
        return SubscriptionOrder::where('company_id', $companyId)
            ->where('status', SubscriptionOrder::PENDING)
            ->where('livemode', MercyPay::livemode())
            ->where('plan', $quote['plan'])->where('billing', $quote['billing'])->where('amount', $quote['amount'])
            ->where('expires_at', '>', now()->addMinutes(5))
            ->whereNotNull('checkout_url')
            ->latest('id')->first();
    }

    /** @param  array<string, mixed>  $quote */
    private function open(Request $request, MercyPay $mercyPay, array $quote): SubscriptionOrder
    {
        $order = SubscriptionOrder::create([
            'company_id' => $request->user()->company_id,
            'user_id' => $request->user()->id,
            'plan' => $quote['plan'],
            'billing' => $quote['billing'],
            'extra_packs' => $quote['extra_packs'],
            'supervisor_packs' => $quote['supervisor_packs'],
            'commercial_packs' => $quote['commercial_packs'],
            'amount' => $quote['amount'],
            'currency' => 'XAF',
            'details' => ['kind' => $quote['kind'], 'lines' => $quote['lines'], 'credit' => $quote['credit']],
            'livemode' => MercyPay::livemode(),
        ]);

        try {
            $url = route('company.checkout.show', $order);
            $session = $mercyPay->createSession($order, $url, $url.'?annule=1', $request->user()->name);
            MercyPay::assertCheckoutUrl($session['checkout_url'] ?? null);
        } catch (MercyPayException $e) {
            $order->update(['status' => SubscriptionOrder::FAILED, 'failure_code' => mb_substr($e->errorCode, 0, 60)]);
            throw $e;
        }

        $order->update([
            'checkout_session' => $session['id'],
            'checkout_url' => $session['checkout_url'],
            'expires_at' => isset($session['expires_at']) ? Carbon::parse($session['expires_at'])->setTimezone(config('app.timezone')) : now()->addMinutes(30),
        ]);

        return $order;
    }
}
