@php
    $money = fn ($v) => \App\Support\Pdf\PdfDocument::money($v, $currency);
    $int = fn ($v) => number_format($v, 0, ',', "\u{00A0}");
    $day = fn ($d) => \App\Support\Reports\PersonalActivity::day($d);
    $share = fn ($v) => $totals['revenue'] > 0 ? number_format($v / $totals['revenue'] * 100, 1, ',', ' ').' %' : '—';
    $variation = $previous['revenue'] > 0 ? ($totals['revenue'] - $previous['revenue']) / $previous['revenue'] * 100 : null;
    $statusLabels = ['pending' => 'en attente', 'sent' => 'envoyés', 'delivered' => 'livrés', 'cancelled' => 'annulés'];
    $section = 0;
@endphp
@extends('pdf.layout')

@section('content')
    <h1>Rapport d’activité</h1>

    <table class="info">
        <tr><td class="label" style="width: 24%">Période</td><td style="width: 76%">{{ ucfirst($period->label()) }}@if ($period->isOpen()) · <em>en cours</em>@endif</td></tr>
        @if ($scope)
            <tr><td class="label">Périmètre</td><td>{{ $scope }}</td></tr>
        @endif
        <tr><td class="label">Équipe</td><td>{{ $team }} hôtesse{{ $team > 1 ? 's' : '' }}, dont {{ $sold }} avec des ventes · {{ $totals['sites_count'] }} point{{ $totals['sites_count'] > 1 ? 's' : '' }} de vente actif{{ $totals['sites_count'] > 1 ? 's' : '' }}</td></tr>
    </table>

    <div class="bloc">
    <h2>{{ ++$section }}. Chiffres clés</h2>
    <table class="grid">
        <thead><tr><th style="width: 28%">Ventes</th><th style="width: 30%">Évolution</th><th class="num" style="width: 14%">Unités</th><th class="num" style="width: 14%">Rapports</th><th class="num" style="width: 14%">Non pointé</th></tr></thead>
        <tbody>
            <tr>
                <td><strong>{{ $money($totals['revenue']) }}</strong></td>
                <td>
                    @if ($variation !== null)
                        {{ $variation >= 0 ? '+' : '' }}{{ number_format($variation, 1, ',', ' ') }} % ({{ $money($previous['revenue']) }} la période précédente)
                    @else
                        Pas de ventes la période précédente
                    @endif
                </td>
                <td class="num">{{ $int($totals['units_sold']) }}</td>
                <td class="num">{{ $totals['reports_count'] }}</td>
                <td class="num">{{ $absent->count() }}</td>
            </tr>
        </tbody>
    </table>
    <p class="small muted">Ventes des rapports envoyés uniquement.@if ($unsent->isNotEmpty()) {{ $unsent->count() }} rapport{{ $unsent->count() > 1 ? 's' : '' }} non envoyé{{ $unsent->count() > 1 ? 's' : '' }} : leurs ventes ne sont pas comptées.@endif</p>
    </div>

    <div class="{{ $hostesses->count() <= 18 ? 'bloc' : '' }}">
    <h2>{{ ++$section }}. Par hôtesse</h2>
    @if ($hostesses->isEmpty())
        <p class="muted">Aucune hôtesse affectée sur la période.</p>
    @else
        <table class="grid compact">
            <thead><tr>
                <th style="width: {{ $withTarget ? 30 : 36 }}%">Hôtesse</th><th style="width: {{ $withTarget ? 26 : 30 }}%">Magasin</th>
                <th class="num" style="width: 10%">Jours</th><th class="num" style="width: {{ $withTarget ? 18 : 24 }}%">Ventes</th>
                @if ($withTarget)<th class="num" style="width: 16%">Objectif</th>@endif
            </tr></thead>
            <tbody>
                @foreach ($hostesses as $h)
                    <tr>
                        <td>{{ $h['name'] }}</td>
                        <td>{{ $h['sites'] ?: '—' }}</td>
                        <td class="num">{{ $h['days'] }}</td>
                        <td class="num">{{ $money($h['revenue']) }}</td>
                        @if ($withTarget)<td class="num">{{ $h['progress'] !== null ? $h['progress'].' %' : '—' }}</td>@endif
                    </tr>
                @endforeach
            </tbody>
            <tfoot><tr>
                <td>Total</td><td></td><td class="num">{{ $hostesses->sum('days') }}</td><td class="num">{{ $money($hostesses->sum('revenue')) }}</td>
                @if ($withTarget)<td></td>@endif
            </tr></tfoot>
        </table>
        <p class="small muted">« Jours » : jours avec un pointage.@if ($withTarget) Objectif : part de l’objectif {{ $period->kind === 'week' ? 'de la semaine' : 'du mois' }} atteinte.@endif @if ($hostesses->sum('revenue') != $totals['revenue']) Le total diffère des chiffres clés : des ventes ont été faites par des comptes hors de l’équipe affichée.@endif</p>
    @endif
    </div>

    @if ($absent->isNotEmpty())
        <div class="bloc">
        <h2>{{ ++$section }}. Celles qui n’ont pas pointé</h2>
        <table class="grid compact">
            <thead><tr><th style="width: 36%">Hôtesse</th><th style="width: 36%">Magasin</th><th style="width: 28%">Dernier pointage</th></tr></thead>
            <tbody>
                @foreach ($absent as $h)
                    <tr><td>{{ $h['name'] }}</td><td>{{ $h['sites'] ?: '—' }}</td><td>{{ $h['last_visit'] ? $h['last_visit']->locale('fr')->isoFormat('dddd D MMMM') : 'jamais' }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    @endif

    @foreach (['Par produit' => ['Produit', $byProduct], 'Par point de vente' => ['Point de vente', $bySite]] as $heading => [$column, $rows])
        <div class="{{ $rows->count() <= 15 ? 'bloc' : '' }}">
        <h2>{{ ++$section }}. {{ $heading }}</h2>
        @if ($rows->isEmpty())
            <p class="muted">Aucune vente sur la période.</p>
        @else
            <table class="grid compact">
                <thead><tr><th style="width: 46%">{{ $column }}</th><th class="num" style="width: 14%">Unités</th><th class="num" style="width: 24%">Ventes</th><th class="num" style="width: 16%">Part</th></tr></thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr><td>{{ $row['label'] }}</td><td class="num">{{ $int($row['units_sold']) }}</td><td class="num">{{ $money($row['revenue']) }}</td><td class="num">{{ $share($row['revenue']) }}</td></tr>
                    @endforeach
                </tbody>
                <tfoot><tr><td>Total</td><td class="num">{{ $int($totals['units_sold']) }}</td><td class="num">{{ $money($totals['revenue']) }}</td><td class="num">100 %</td></tr></tfoot>
            </table>
        @endif
        </div>
    @endforeach

    @if ($commercials->isNotEmpty())
        <div class="bloc">
        <h2>{{ ++$section }}. Commerciaux</h2>
        <table class="grid compact">
            <thead><tr><th style="width: 30%">Commercial</th><th class="num" style="width: 12%">Jours</th><th class="num" style="width: 14%">Passages</th><th class="num" style="width: 14%">Magasins</th><th class="num" style="width: 15%">Inventaires</th><th class="num" style="width: 15%">Bons de cde</th></tr></thead>
            <tbody>
                @foreach ($commercials as $c)
                    <tr><td>{{ $c['name'] }}@if ($c['passages'] === 0)<br><span class="detail">Dernier passage : {{ $c['last_visit'] ? $c['last_visit']->locale('fr')->isoFormat('D MMMM') : 'jamais' }}</span>@endif</td>
                        <td class="num">{{ $c['days'] }}</td><td class="num">{{ $c['passages'] }}</td><td class="num">{{ $c['stores'] }}</td><td class="num">{{ $c['inventories'] }}</td><td class="num">{{ $c['orders'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
        </div>
    @endif

    <h2>{{ ++$section }}. Points à suivre</h2>
    @php
        // Une entrée par personne (ou par magasin), ses cas à la suite : le paragraphe reste lisible
        $byName = fn ($rows, $describe) => $rows->groupBy('name')->map(fn ($items, $name) => $name.' ('.$items->map($describe)->implode(', ').')')->implode(' ; ');
        $plural = fn (int $n, string $word) => $n.' '.$word.($n > 1 ? 's' : '');
        $points = [];
        if ($unsent->isNotEmpty()) {
            $points[] = ['Rapports non envoyés', $byName($unsent, fn ($r) => $day($r['date']).($r['today'] ? ', en cours' : '')).'. Leurs ventes ne sont pas comptées.'];
        }
        if ($shortVisits->isNotEmpty()) {
            $points[] = ['Pointages de moins de '.\App\Support\Reports\ActivityReport::SHORT_VISIT_MINUTES.' minutes', $byName($shortVisits, fn ($v) => $day($v['at']).' à '.$v['at']->format('H\hi')).'. L’hôtesse a pointé pour envoyer son rapport : son heure d’arrivée réelle n’est pas connue.'];
        }
        if ($lateClosures->isNotEmpty()) {
            $points[] = ['Journées non clôturées le jour même', $byName($lateClosures, fn ($v) => $day($v['at']).($v['closed'] ? ' → '.$day($v['closed']) : ', jamais clôturée')).'.'];
        }
        if ($gps['total'] > 0 && $gps['located'] < $gps['total']) {
            $missing = $gps['total'] - $gps['located'];
            $points[] = ['Position non enregistrée', ($gps['located'] === 0 ? 'Aucun des '.$gps['total'].' pointages n’a' : $missing.' pointage'.($missing > 1 ? 's' : '').' sur '.$gps['total'].($missing > 1 ? ' n’ont' : ' n’a')).' de position GPS : on ne peut pas vérifier que l’hôtesse était au magasin. Il faut autoriser la localisation sur les téléphones.'];
        }
        if ($stockGaps->isNotEmpty()) {
            $points[] = ['Écarts de stock déclarés au comptage du soir', $stockGaps->groupBy(fn ($g) => $g->hostess.'|'.$g->site.'|'.$g->report_date)->map(function ($items) use ($day) {
                $g = $items->first();
                $reasons = $items->pluck('gap_reason')->filter()->unique()->map(fn ($r) => '« '.$r.' »')->implode(', ');

                return $g->hostess.', '.$g->site.' ('.$day(\Carbon\CarbonImmutable::parse($g->report_date)).') : '.$items->map(fn ($i) => $i->product_name.' '.($i->stock_gap > 0 ? '+' : '−').abs($i->stock_gap))->implode(', ').($reasons ? ' ; motif '.$reasons : '');
            })->implode(' ; ').'.'];
        }
        if ($restDays->isNotEmpty()) {
            $points[] = ['Jours de repos travaillés', $byName($restDays, fn ($r) => $day($r['date']).', '.$money($r['revenue'])).'. Ces ventes sont comptées.'];
        }
        if ($lowStock->isNotEmpty()) {
            $points[] = ['Stocks bas au '.now($period->timezone)->format('d/m/Y'), $lowStock->groupBy('site')->map(fn ($items, $site) => $site.' : '.$items->map(fn ($s) => $s['product'].' '.$s['stock'])->implode(', '))->implode(' ; ').'.'];
        }
        if ($orders['count'] > 0) {
            $points[] = ['Bons de commande', $plural($orders['count'], 'bon').' créé'.($orders['count'] > 1 ? 's' : '').' sur la période ('.collect($orders['by_status'])->map(fn ($n, $s) => $n.' '.($statusLabels[$s] ?? $s))->implode(', ').').'];
        }
    @endphp
    @if ($points === [])
        <p>Rien à signaler sur la période.</p>
    @else
        <ol>
            @foreach ($points as [$heading, $text])
                <li style="margin-bottom: 2mm; text-align: justify;"><strong>{{ $heading }}</strong> : {{ $text }}</li>
            @endforeach
        </ol>
    @endif

    <p class="small muted">Chiffres issus des pointages et des rapports enregistrés dans {{ config('app.name') }} le {{ now($period->timezone)->format('d/m/Y à H:i') }}. Un rapport envoyé plus tard peut les faire évoluer.</p>
@endsection
