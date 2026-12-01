<?php

namespace App\Support\Orders;

use App\Models\PurchaseOrder;
use App\Support\Pdf\PdfDocument;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/** Bon de commande en PDF, aux couleurs de l'entreprise. */
final class PurchaseOrderPdf
{
    public static function render(PurchaseOrder $order): string
    {
        $order->loadMissing(['company', 'site:id,name,city,address,contact_name,contact_phone', 'agent:id,name,phone', 'lines', 'photos']);

        return PdfDocument::render('pdf.purchase-order', [
            'title' => 'Bon de commande',
            'subtitle' => $order->site?->name,
            'company' => $order->company,
            'logo' => PdfDocument::logo($order->company),
            'currency' => $order->company->currency === 'XAF' || ! $order->company->currency ? 'FCFA' : $order->company->currency,
            'order' => $order,
            'photos' => $order->photos->map(fn ($p) => PdfDocument::image('local', $p->path))->filter()->values()->all(),
        ]);
    }

    public static function filename(PurchaseOrder $order): string
    {
        return Str::slug("{$order->number} {$order->site?->name}").'.pdf';
    }

    public static function download(PurchaseOrder $order): Response
    {
        return PdfDocument::respond(self::render($order), self::filename($order));
    }
}
