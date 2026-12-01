@php
    $money = fn ($v) => \App\Support\Pdf\PdfDocument::money($v, $currency);
    $lines = $order->lines->sortBy('product_name');
    $total = $lines->sum(fn ($l) => $l->quantity * (float) $l->unit_price);
    $delivered = $order->status === \App\Models\PurchaseOrder::DELIVERED;
    $status = match ($order->status) {
        'sent' => $order->isLate() ? 'En retard' : 'À livrer',
        'delivered' => 'Livré le '.$order->closed_at?->format('d/m/Y'),
        'cancelled' => 'Annulé',
        default => 'En préparation',
    };
@endphp
@extends('pdf.layout')

@section('content')
    <h1>Bon de commande {{ $order->number }}</h1>

    <table class="info">
        <tr>
            <td class="label" style="width: 24%">Point de vente</td>
            <td style="width: 76%">{{ $order->site?->name ?? 'Site supprimé' }}@if ($order->site?->city), {{ $order->site->city }}@endif</td>
        </tr>
        <tr>
            <td class="label">Demandé par</td>
            <td>{{ $order->is_automatic ? 'Bon automatique (sans réponse de l’hôtesse)' : ($order->agent?->name ?? 'Hôtesse') }}</td>
        </tr>
        <tr><td class="label">Date du bon</td><td>{{ $order->sent_at?->format('d/m/Y à H:i') }}</td></tr>
        <tr><td class="label">À livrer avant le</td><td><strong>{{ $order->due_on?->format('d/m/Y') }}</strong> ({{ \App\Models\PurchaseOrder::DELIVERY_DAYS }} jours)</td></tr>
        <tr><td class="label">État</td><td>{{ $status }}</td></tr>
    </table>

    @if ($order->is_paper)
        <div class="encadre"><div class="titre">Bon papier</div>Les quantités commandées sont sur la photo jointe.</div>
    @endif

    @if (! $order->is_paper || $delivered)
    <h2>Produits commandés</h2>
    <table class="grid">
        <thead>
            <tr>
                <th style="width: 34%">Produit</th>
                <th class="num" style="width: 13%">Stock restant</th>
                <th class="num" style="width: 16%">Quantité</th>
                @if ($delivered)<th class="num" style="width: 13%">Livré</th>@endif
                <th class="num" style="width: {{ $delivered ? 12 : 17 }}%">Prix unitaire</th>
                <th class="num" style="width: {{ $delivered ? 12 : 20 }}%">Montant</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($lines as $line)
                <tr>
                    <td>{{ $line->product_name }}</td>
                    <td class="num">{{ $line->stock }}</td>
                    <td class="num"><strong>{{ $line->quantity }}</strong> {{ $line->unit }}</td>
                    @if ($delivered)<td class="num">{{ $line->delivered ?? 0 }}</td>@endif
                    <td class="num">{{ (float) $line->unit_price > 0 ? $money($line->unit_price) : '—' }}</td>
                    <td class="num">{{ (float) $line->unit_price > 0 ? $money($line->quantity * (float) $line->unit_price) : '—' }}</td>
                </tr>
            @endforeach
        </tbody>
        <tfoot>
            <tr>
                <td colspan="2">Total</td>
                <td class="num">{{ $lines->sum('quantity') }}</td>
                @if ($delivered)<td class="num">{{ $lines->sum('delivered') }}</td>@endif
                <td></td>
                <td class="num">{{ $money($total) }}</td>
            </tr>
        </tfoot>
    </table>
    <p class="small muted">Montants au prix de vente public du catalogue.</p>
    @endif

    @if ($order->notes)
        <div class="encadre"><div class="titre">Note</div>{{ $order->notes }}</div>
    @endif

    <div class="bloc" style="margin-top: 14mm">
        <table>
            <tr>
                <td style="width: 45%; border-top: 0.5pt solid #8c8c8c; padding-top: 2mm; font-size: 10pt">Préparé par (nom, date, signature)</td>
                <td style="width: 10%"></td>
                <td style="width: 45%; border-top: 0.5pt solid #8c8c8c; padding-top: 2mm; font-size: 10pt">Reçu par (nom, date, signature)</td>
            </tr>
        </table>
    </div>

    @foreach ($photos as $src)
        <div style="page-break-before: always; text-align: center">
            <h2 style="text-align: left">Photo du bon papier {{ count($photos) > 1 ? $loop->iteration : '' }}</h2>
            <img src="{{ $src }}" style="max-width: 155mm; max-height: 205mm" alt="">
        </div>
    @endforeach
@endsection
