<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessMercyPayEvent;
use App\Models\AuditLog;
use App\Models\PaymentWebhookEvent;
use App\Models\SubscriptionOrder;
use App\Support\Payments\MercyPay;
use App\Support\Payments\MercyPayException;
use App\Support\Payments\SettleOrder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Paiements en ligne (Mercy Pay) : commandes, événements reçus, vérification à la demande. */
class OnlinePaymentController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'vue' => ['nullable', Rule::in(['commandes', 'evenements'])],
            'q' => ['nullable', 'string', 'max:100'],
            'statut' => ['nullable', Rule::in(array_keys(SubscriptionOrder::LABELS))],
        ]);
        $view = $filters['vue'] ?? 'commandes';
        $live = SubscriptionOrder::query()->where('livemode', true);

        return Inertia::render('admin/payments/index', [
            'view' => $view,
            'filters' => ['q' => $filters['q'] ?? '', 'statut' => $filters['statut'] ?? null],
            'statuses' => collect(SubscriptionOrder::LABELS)->map(fn ($label, $key) => ['key' => $key, 'label' => $label])->values(),
            'gateway' => ['open' => config('mercypay.enabled') && MercyPay::configured(), 'live' => MercyPay::livemode()],
            'summary' => [
                'paid_month' => (int) (clone $live)->where('status', SubscriptionOrder::PAID)->where('paid_at', '>=', now()->startOfMonth())->sum('amount'),
                'paid_count' => (clone $live)->where('status', SubscriptionOrder::PAID)->count(),
                'pending' => (clone $live)->where('status', SubscriptionOrder::PENDING)->count(),
                'review' => (clone $live)->where('status', SubscriptionOrder::REVIEW)->count(),
                'failed_events' => PaymentWebhookEvent::where('status', 'failed')->count(),
            ],
            'orders' => $view === 'commandes' ? $this->orders($filters) : null,
            'events' => $view === 'evenements' ? $this->events() : null,
        ]);
    }

    /** Relit le paiement chez Mercy Pay ; l'active s'il correspond à la commande. */
    public function verify(SubscriptionOrder $order, SettleOrder $settle): RedirectResponse
    {
        if ($order->livemode !== MercyPay::livemode()) {
            return back()->with('error', 'Cette commande vient d’un autre environnement que la clé actuelle : elle ne peut pas être vérifiée.');
        }

        try {
            $settle->check($order, force: true);
        } catch (MercyPayException $e) {
            report($e);

            return back()->with('error', 'Mercy Pay n’a pas répondu : réessayez dans un instant.');
        }

        $order->refresh();
        AuditLog::record('payment.verified', $order->company, new: ['order' => $order->uuid, 'status' => $order->status]);

        return back()->with('success', 'Vérifié : '.mb_strtolower(SubscriptionOrder::LABELS[$order->status]).'.');
    }

    /** Commande « à vérifier » réglée à la main (remboursement, activation manuelle…). */
    public function resolve(Request $request, SubscriptionOrder $order): RedirectResponse
    {
        $data = $request->validate(['note' => ['required', 'string', 'max:300']], ['note.required' => 'Indiquez ce qui a été fait.']);
        abort_unless($order->status === SubscriptionOrder::REVIEW, 422, 'Seule une commande à vérifier peut être marquée comme traitée.');

        $order->update([
            'status' => SubscriptionOrder::RESOLVED,
            'details' => [...($order->details ?? []), 'resolution' => ['note' => $data['note'], 'by' => $request->user()->name, 'at' => now()->format('d/m/Y H:i')]],
        ]);
        AuditLog::record('payment.resolved', $order->company, new: ['order' => $order->uuid, 'note' => $data['note']]);

        return back()->with('success', 'Commande marquée comme traitée.');
    }

    /** Reprend un événement dont le traitement a échoué. */
    public function replay(PaymentWebhookEvent $event): RedirectResponse
    {
        abort_unless($event->status === 'failed', 422, 'Seul un événement en échec peut être repris.');
        $event->update(['status' => 'received', 'note' => null]);
        ProcessMercyPayEvent::dispatch($event->id);

        return back()->with('success', 'Événement repris.');
    }

    /** @param  array<string, mixed>  $filters */
    private function orders(array $filters)
    {
        return SubscriptionOrder::query()
            ->with(['company:id,uuid,name', 'payment:id,uuid,invoice_number'])
            ->when($filters['q'] ?? null, fn (Builder $q, string $term) => $q->where(fn (Builder $w) => $w
                ->whereLike('payment_reference', "%{$term}%")
                ->orWhereLike('checkout_session', "%{$term}%")
                ->orWhereHas('company', fn (Builder $c) => $c->whereLike('name', "%{$term}%"))))
            ->when($filters['statut'] ?? null, fn (Builder $q, string $status) => $q->where('status', $status))
            ->latest('id')->paginate(25)->withQueryString()
            ->through(fn (SubscriptionOrder $o) => [
                'uuid' => $o->uuid,
                'company' => $o->company?->name,
                'company_uuid' => $o->company?->uuid,
                'plan' => $o->plan->label(),
                'billing' => $o->billing === 'annual' ? '1 an' : '1 mois',
                'amount' => $o->amount,
                'status' => $o->status,
                'status_label' => SubscriptionOrder::LABELS[$o->status] ?? $o->status,
                'live' => $o->livemode,
                'reference' => $o->payment_reference,
                'failure' => $o->status === SubscriptionOrder::PAID ? null : $o->failure_code,
                'provider' => $o->details['charged']['mobile_money_provider'] ?? null,
                'charged' => array_intersect_key($o->details['charged'] ?? [], array_flip(['amount', 'currency'])) ?: null,
                'resolution' => $o->details['resolution'] ?? null,
                'invoice' => $o->payment?->invoice_number,
                'invoice_uuid' => $o->payment?->uuid,
                'created_at' => $o->created_at->format('d/m/Y H:i'),
                'paid_at' => $o->paid_at?->format('d/m/Y H:i'),
                'can_verify' => $o->checkout_session !== null && $o->livemode === MercyPay::livemode()
                    && in_array($o->status, [SubscriptionOrder::PENDING, SubscriptionOrder::EXPIRED, SubscriptionOrder::REVIEW], true),
                'can_resolve' => $o->status === SubscriptionOrder::REVIEW,
            ]);
    }

    /** Sans le contenu : il porte le nom et le numéro du payeur. */
    private function events()
    {
        return PaymentWebhookEvent::query()->latest('id')->paginate(30)->withQueryString()
            ->through(fn (PaymentWebhookEvent $e) => [
                'id' => $e->id,
                'event_id' => $e->event_id,
                'type' => $e->type,
                'live' => $e->livemode,
                'status' => $e->status,
                'note' => $e->note,
                'object' => $e->payload['data']['id'] ?? null,
                'received_at' => $e->created_at->format('d/m/Y H:i:s'),
            ]);
    }
}
