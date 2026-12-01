<?php

namespace App\Http\Controllers\Company;

use App\Http\Controllers\Controller;
use App\Models\PurchaseOrder;
use App\Models\PurchaseOrderLine;
use App\Models\PurchaseOrderPhoto;
use App\Support\Orders\PurchaseOrderPdf;
use App\Support\Orders\PurchaseOrders;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Bons de commande reçus par le gérant et le superviseur (limité à ses sites).
 */
class PurchaseOrderController extends Controller
{
    public function index(Request $request): Response
    {
        $siteIds = $request->user()->managedSiteIds();

        $orders = PurchaseOrder::where('company_id', $request->user()->company_id)
            ->when($siteIds !== null, fn ($q) => $q->whereIn('site_id', $siteIds))
            ->with(['site:id,name,city', 'agent:id,name,deleted_at', 'lines', 'photos'])
            ->latest('id')
            ->limit(200)
            ->get();

        return Inertia::render('purchase-orders/index', [
            'orders' => $orders->map(fn (PurchaseOrder $o) => [
                'id' => $o->uuid,
                'number' => $o->number,
                'site' => $o->site->name ?? 'Site supprimé',
                'agent' => $o->agent?->name,
                'status' => $o->status,
                'is_automatic' => $o->is_automatic,
                'is_paper' => $o->is_paper,
                'photos' => $o->photos->map(fn (PurchaseOrderPhoto $p) => route('purchase-order-photos.show', $p)),
                'late' => $o->isLate(),
                'auto_send_at' => $o->auto_send_at?->format('d/m/Y à H:i'),
                'sent_at' => $o->sent_at?->format('d/m/Y à H:i'),
                'due_on' => $o->due_on?->format('d/m/Y'),
                'notes' => $o->notes,
                'lines' => $o->lines->map(fn (PurchaseOrderLine $l) => [
                    'id' => $l->id,
                    'name' => $l->product_name,
                    'unit' => $l->unit,
                    'stock' => $l->stock,
                    'suggested' => $l->suggested,
                    'quantity' => $l->quantity,
                    'delivered' => $l->delivered,
                ]),
            ]),
        ]);
    }

    public function pdf(Request $request, PurchaseOrder $order): HttpResponse
    {
        $this->authorizeOrder($request, $order);
        abort_if($order->status === PurchaseOrder::PENDING, 404);

        return PurchaseOrderPdf::download($order);
    }

    public function deliver(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);
        $validated = $request->validate([
            'delivered' => ['required', 'array'],
            'delivered.*' => ['nullable', 'integer', 'min:0', 'max:100000'],
        ]);

        if (! PurchaseOrders::deliver($order, $request->user(), array_map('intval', $validated['delivered']))) {
            return back()->with('error', 'Ce bon n’est plus à livrer.');
        }

        return back()->with('success', 'Livraison enregistrée : le stock est à jour.');
    }

    public function cancel(Request $request, PurchaseOrder $order): RedirectResponse
    {
        $this->authorizeOrder($request, $order);

        $cancelled = PurchaseOrder::whereKey($order->id)->open()->update([
            'status' => PurchaseOrder::CANCELLED,
            'closed_at' => now(),
            'closed_by' => $request->user()->id,
        ]);

        return $cancelled ? back()->with('success', 'Bon annulé.') : back()->with('error', 'Ce bon est déjà clôturé.');
    }

    private function authorizeOrder(Request $request, PurchaseOrder $order): void
    {
        abort_unless($order->company_id === $request->user()->company_id && $request->user()->managesSite($order->site_id), 404);
    }
}
