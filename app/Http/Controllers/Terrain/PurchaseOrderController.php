<?php

namespace App\Http\Controllers\Terrain;

use App\Http\Controllers\Controller;
use App\Models\Affectation;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderPhoto;
use App\Models\Site;
use App\Models\SiteProduct;
use App\Support\Orders\PurchaseOrderPdf;
use App\Support\Orders\PurchaseOrders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Collection;
use Inertia\Inertia;
use Inertia\Response;

/**
 * L'hôtesse fait le bon de commande de ses points de vente : une quantité par produit, déjà proposée.
 */
class PurchaseOrderController extends Controller
{
    public function index(Request $request): Response
    {
        $sites = Site::whereIn('id', $this->siteIds($request))->orderBy('name')->get();

        return Inertia::render('terrain/commandes', [
            'sites' => $sites->map(function (Site $site) {
                $orders = PurchaseOrder::where('site_id', $site->id)->open()->with('lines')->get();
                $pending = $orders->firstWhere('status', PurchaseOrder::PENDING);
                $ordered = $orders->where('status', PurchaseOrder::SENT)->flatMap->lines->groupBy('site_product_id')->map->sum('quantity');

                // Un bon papier est déjà parti : ses quantités ne sont pas connues, rien n'est proposé
                $paper = $orders->where('status', PurchaseOrder::SENT)->contains('is_paper', true);

                return [
                    'id' => $site->uuid,
                    'name' => $site->name,
                    'requested_before' => $pending?->auto_send_at?->translatedFormat('l j F à H:i'),
                    'products' => SiteProduct::where('site_id', $site->id)
                        ->whereHas('product', fn ($q) => $q->where('is_active', true))
                        ->with('product:id,name,unit,image')
                        ->get()
                        ->map(fn (SiteProduct $s) => [
                            'id' => $s->id,
                            'name' => $s->product?->name,
                            'unit' => $s->product?->unit,
                            'image_url' => $s->product?->image ? asset('storage/'.$s->product->image) : null,
                            'stock' => $s->current_stock,
                            'low' => $s->current_stock <= $s->alert_threshold,
                            'already_ordered' => (int) ($ordered[$s->id] ?? 0),
                            // Déjà commandé, ou stock suffisant : rien n'est proposé
                            'suggested' => $s->current_stock <= $s->alert_threshold && empty($ordered[$s->id]) && ! $paper ? PurchaseOrders::suggest($s) : 0,
                        ])
                        ->sortBy([['low', 'desc'], ['name', 'asc']])
                        ->values(),
                ];
            })->values(),
            'orders' => PurchaseOrder::whereIn('site_id', $sites->pluck('id'))
                ->where('status', '!=', PurchaseOrder::PENDING)
                ->with(['site:id,name', 'lines', 'photos'])
                ->latest('sent_at')
                ->limit(15)
                ->get()
                ->map(fn (PurchaseOrder $o) => [
                    'id' => $o->uuid,
                    'number' => $o->number,
                    'site' => $o->site?->name,
                    'status' => $o->status,
                    'is_automatic' => $o->is_automatic,
                    'is_paper' => $o->is_paper,
                    'photos' => $o->photos->count(),
                    'late' => $o->isLate(),
                    'sent_on' => $o->sent_at?->format('d/m/Y'),
                    'due_on' => $o->due_on?->format('d/m/Y'),
                    'units' => (int) $o->lines->sum('quantity'),
                ]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'site' => ['required', 'uuid'],
            'quantities' => ['required', 'array', 'max:500'],
            'quantities.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        $site = Site::where('uuid', $validated['site'])->whereIn('id', $this->siteIds($request))->firstOrFail();
        $order = PurchaseOrders::submit($request->user(), $site, array_map('intval', $validated['quantities']), $validated['notes'] ?? null);

        if (! $order) {
            return back()->withErrors(['quantities' => 'Indiquez une quantité pour au moins un produit.']);
        }

        return back()->with('success', "Bon de commande {$order->number} envoyé à votre responsable.");
    }

    /** Bon papier photographié : le gérant le reçoit tout de suite. */
    public function storePaper(Request $request): RedirectResponse
    {
        $validated = $request->validate(['site' => ['required', 'uuid'], 'notes' => ['nullable', 'string', 'max:500'], ...PurchaseOrderPhoto::RULES], PurchaseOrderPhoto::MESSAGES);
        $site = Site::where('uuid', $validated['site'])->whereIn('id', $this->siteIds($request))->firstOrFail();
        $order = PurchaseOrders::submitPaper($request->user(), $site, $validated['photos'], $validated['notes'] ?? null);

        return back()->with('success', "Photo envoyée à votre responsable ({$order->number}).");
    }

    /** Photo de la copie papier d'un bon déjà envoyé. */
    public function addPhotos(Request $request, PurchaseOrder $order): RedirectResponse
    {
        abort_unless($order->company_id === $request->user()->company_id && $this->siteIds($request)->contains($order->site_id) && $order->status === PurchaseOrder::SENT, 404);
        PurchaseOrders::addPhotos($order, $request->user(), $request->validate(PurchaseOrderPhoto::RULES, PurchaseOrderPhoto::MESSAGES)['photos']);

        return back()->with('success', 'Photo envoyée à votre responsable.');
    }

    public function pdf(Request $request, PurchaseOrder $order): HttpResponse
    {
        abort_unless($order->company_id === $request->user()->company_id && $this->siteIds($request)->contains($order->site_id) && $order->status !== PurchaseOrder::PENDING, 404);

        return PurchaseOrderPdf::download($order);
    }

    /** @return Collection<int, int> */
    private function siteIds(Request $request): Collection
    {
        return Affectation::current()->where('user_id', $request->user()->id)->distinct()->pluck('site_id');
    }
}
