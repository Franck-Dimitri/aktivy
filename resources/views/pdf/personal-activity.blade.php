@php
    $money = fn ($v) => \App\Support\Pdf\PdfDocument::money($v, $currency);
    $int = fn ($v) => number_format($v, 0, ',', "\u{00A0}");
    $day = fn ($d) => \App\Support\Reports\PersonalActivity::day($d);
    $duration = fn ($m) => \App\Support\Reports\PersonalActivity::duration($m);
    $statusLabels = ['pending' => 'En attente', 'sent' => 'Envoyé', 'delivered' => 'Livré', 'cancelled' => 'Annulé'];
    $section = 0;
@endphp
@extends('pdf.layout')

@section('content')
    <h1>Rapport d’activité</h1>

    <table class="info">
        <tr><td class="label" style="width: 24%">{{ $kind === 'commercial' ? 'Commercial' : 'Hôtesse' }}</td><td style="width: 76%">{{ $user->name }}</td></tr>
        <tr><td class="label">Période</td><td>{{ ucfirst($period->label()) }}@if ($period->isOpen()) · <em>en cours</em>@endif</td></tr>
    </table>

    @if ($kind === 'hostess')
        @php $variation = $previous['revenue'] > 0 ? ($totals['revenue'] - $previous['revenue']) / $previous['revenue'] * 100 : null; @endphp
        <div class="bloc">
        <h2>{{ ++$section }}. En bref</h2>
        <table class="grid">
            <thead><tr><th style="width: 26%">Ventes</th><th class="num" style="width: 14%">Unités</th><th class="num" style="width: 16%">Jours pointés</th><th class="num" style="width: 20%">Temps de travail</th><th class="num" style="width: 24%">Objectif</th></tr></thead>
            <tbody><tr>
                <td><strong>{{ $money($totals['revenue']) }}</strong></td>
                <td class="num">{{ $int($totals['units_sold']) }}</td>
                <td class="num">{{ $daysWorked }}</td>
                <td class="num">{{ $duration($minutes) }}</td>
                <td class="num">{{ $target ? $progress.' % de '.$money($target) : '—' }}</td>
            </tr></tbody>
        </table>
        <p class="small muted">
            Temps de travail : journées clôturées le jour même.
            @if ($variation !== null)
                {{ $variation >= 0 ? '+' : '' }}{{ number_format($variation, 1, ',', ' ') }} % par rapport à la période précédente ({{ $money($previous['revenue']) }}).
            @endif
            Ventes des rapports envoyés uniquement.@if ($unsent > 0) {{ $unsent }} rapport{{ $unsent > 1 ? 's' : '' }} non envoyé{{ $unsent > 1 ? 's' : '' }}.@endif
        </p>
        </div>

        <div class="{{ $days->count() <= 16 ? 'bloc' : '' }}">
        <h2>{{ ++$section }}. Jour par jour</h2>
        @if ($days->isEmpty())
            <p class="muted">Aucun pointage sur la période.</p>
        @else
            <table class="grid compact">
                <thead><tr><th style="width: 15%">Jour</th><th style="width: 25%">Magasin</th><th style="width: 11%">Arrivée</th><th style="width: 11%">Départ</th><th class="num" style="width: 12%">Durée</th><th style="width: 12%">Rapport</th><th class="num" style="width: 14%">Ventes</th></tr></thead>
                <tbody>
                    @foreach ($days as $d)
                        <tr>
                            <td>{{ $day($d['date']) }}@if ($d['rest_day'])<br><span class="detail">repos</span>@endif</td>
                            <td>{{ $d['site'] ?? '—' }}</td>
                            <td>{{ $d['in']->format('H\hi') }}</td>
                            <td>{{ $d['out'] ? $d['out']->format('H\hi') : '—' }}@if ($d['late'])<br><span class="detail">le {{ $d['out']->format('d/m') }}</span>@endif</td>
                            <td class="num">{{ $duration($d['minutes']) }}</td>
                            <td>{{ $d['report'] }}</td>
                            <td class="num">{{ $d['revenue'] !== null ? $money($d['revenue']) : '—' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        </div>

        <div class="bloc">
        <h2>{{ ++$section }}. Par produit</h2>
        @if ($byProduct->isEmpty())
            <p class="muted">Aucune vente sur la période.</p>
        @else
            <table class="grid compact">
                <thead><tr><th style="width: 55%">Produit</th><th class="num" style="width: 20%">Unités</th><th class="num" style="width: 25%">Ventes</th></tr></thead>
                <tbody>
                    @foreach ($byProduct as $row)
                        <tr><td>{{ $row['label'] }}</td><td class="num">{{ $int($row['units_sold']) }}</td><td class="num">{{ $money($row['revenue']) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td>Total</td><td class="num">{{ $int($totals['units_sold']) }}</td><td class="num">{{ $money($totals['revenue']) }}</td></tr></tfoot>
            </table>
        @endif
        </div>
    @else
        <div class="bloc">
        <h2>{{ ++$section }}. En bref</h2>
        <table class="grid">
            <thead><tr><th class="num">Jours</th><th class="num">Passages</th><th class="num">Magasins visités</th><th class="num">Temps en magasin</th><th class="num">Inventaires</th><th class="num">Bons de commande</th></tr></thead>
            <tbody><tr>
                <td class="num">{{ $daysWorked }}</td>
                <td class="num">{{ $passages->count() }}</td>
                <td class="num">{{ $stores }} / {{ $portfolio }}</td>
                <td class="num">{{ $duration($minutes) }}</td>
                <td class="num">{{ $inventories }}</td>
                <td class="num">{{ $orders->count() }}</td>
            </tr></tbody>
        </table>
        @if ($notVisited->isNotEmpty())
            <p class="small muted">Magasins du portefeuille sans passage sur la période : {{ $notVisited->implode(', ') }}.</p>
        @endif
        </div>

        <div class="{{ $passages->count() <= 18 ? 'bloc' : '' }}">
        <h2>{{ ++$section }}. Passages en magasin</h2>
        @if ($passages->isEmpty())
            <p class="muted">Aucun passage sur la période.</p>
        @else
            <table class="grid compact">
                <thead><tr><th style="width: 18%">Jour</th><th style="width: 40%">Magasin</th><th style="width: 14%">Arrivée</th><th style="width: 14%">Départ</th><th class="num" style="width: 14%">Durée</th></tr></thead>
                <tbody>
                    @foreach ($passages as $p)
                        <tr><td>{{ $day($p['in']) }}</td><td>{{ $p['site'] ?? '—' }}</td><td>{{ $p['in']->format('H\hi') }}</td><td>{{ $p['out'] ? $p['out']->format('H\hi') : '—' }}</td><td class="num">{{ $duration($p['minutes']) }}</td></tr>
                    @endforeach
                </tbody>
            </table>
        @endif
        </div>

        @if ($orders->isNotEmpty())
            <div class="bloc">
            <h2>{{ ++$section }}. Bons de commande</h2>
            <table class="grid compact">
                <thead><tr><th style="width: 18%">Jour</th><th style="width: 42%">Magasin</th><th style="width: 22%">Numéro</th><th style="width: 18%">Statut</th></tr></thead>
                <tbody>
                    @foreach ($orders as $o)
                        <tr><td>{{ $day($o['date']) }}</td><td>{{ $o['site'] ?? '—' }}</td><td>{{ $o['number'] ?? '—' }}</td><td>{{ $statusLabels[$o['status']] ?? $o['status'] }}</td></tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endif
    @endif

    <p class="small muted">Document établi le {{ now($period->timezone)->format('d/m/Y à H:i') }} d’après les pointages et rapports enregistrés dans {{ config('app.name') }}.</p>
@endsection
